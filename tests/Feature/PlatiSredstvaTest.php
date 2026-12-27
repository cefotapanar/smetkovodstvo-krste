<?php

namespace Tests\Feature;

use App\Moduli\Params;
use App\Moduli\Plati;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatiSredstvaTest extends TestCase
{
    use RefreshDatabase;

    private $f;

    private $u;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->f, $this->u] = $this->ledgerFirm();
    }

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    private function vraboten(float $bruto, array $d = []): int
    {
        static $n = 0;

        return $this->api('POST', 'r/employees', $d + ['name' => 'Работник '.(++$n), 'embg' => str_pad((string) $n, 13, '0', STR_PAD_LEFT), 'hired_at' => '2026-01-01', 'gross' => $bruto, 'allowance' => true, 'seniority' => false, 'is_active' => true])->assertCreated()->json('data.id');
    }

    public function test_plata_po_zakon(): void
    {
        $a = $this->vraboten(38507);
        $b = $this->vraboten(50000);
        $id = $this->api('POST', 'r/payrolls', ['year' => 2026, 'month' => 8])->assertCreated()->json('data.id');
        $p = $this->api('GET', "r/payrolls/$id")->json('data');
        $r = collect($p['rows'])->keyBy('employee_id');
        // Минимална плата јул–дек 2026: ПИО 19,9 %, здравство 7,5 %, 0,5 %, невработеност 0,1 %.
        $this->assertEquals([7663, 2888, 193, 39, 1679, 26045], [$r[$a]['pio'], $r[$a]['health'], $r[$a]['health_extra'], $r[$a]['unemployment'], $r[$a]['tax'], $r[$a]['net']]);
        $this->assertEquals([14000, 2507, 33493], [$r[$b]['pio'] + $r[$b]['health'] + $r[$b]['health_extra'] + $r[$b]['unemployment'], $r[$b]['tax'], $r[$b]['net']]);

        $this->api('POST', "r/payrolls/$id/preview")->assertOk()->assertJsonPath('balanced', true)->assertJsonPath('total_debit', 88507);
        $this->api('POST', "r/payrolls/$id/post")->assertOk();
        $tb = collect($this->api('GET', 'reports/trial-balance?from=2026-01-01&to=2026-12-31')->json('rows'))->keyBy('code');
        $this->assertEquals(88507, $tb['421']['balance_debit']);
        $this->assertEquals(59538, $tb['240']['balance_credit']);
        $this->assertEquals(1679 + 2507, $tb['2344']['balance_credit']);
        $x = $this->api('POST', "r/payrolls/$id/preview-mpin")->assertOk()->json('content');
        $this->assertNotFalse(simplexml_load_string($x));
        // Ист месец двапати не може; прокнижена не се брише.
        $this->api('POST', 'r/payrolls', ['year' => 2026, 'month' => 8])->assertStatus(422);
        $this->api('DELETE', "r/payrolls/$id")->assertStatus(409);
        $this->api('POST', 'r/payment-orders/-/from-payroll', ['payroll_id' => $id, 'date' => '2026-09-05'])->assertOk();
    }

    public function test_plata_so_casovi(): void
    {
        $a = $this->vraboten(50000);
        $d = ['year' => 2026, 'month' => 8, 'hours' => 160, 'rows' => [['employee_id' => $a, 'hours_work' => 120, 'hours_sick' => 40, 'sick_percent' => 70, 'hours_overtime' => 8]]];
        $id = $this->api('POST', 'r/payrolls', $d)->assertCreated()->json('data.id');
        $r = $this->api('GET', "r/payrolls/$id")->json('data.rows.0');
        // 312,5/ч: 120 → 37.500; боледување 40 × 70 % → 8.750; прекувремено 8 × 1,35 → 3.375.
        $this->assertEquals(49625, $r['gross']);
        $this->assertSame(round($r['gross'] - $r['pio'] - $r['health'] - $r['health_extra'] - $r['unemployment'] - $r['tax'], 2), (float) $r['net']);
    }

    private function sredstvo(array $d = []): int
    {
        return $this->api('POST', 'r/fixed-assets', $d + ['inv_no' => '0001', 'name' => 'Компјутер', 'account_id' => $this->acc($this->f, '012'), 'acquired_at' => '2026-01-10', 'in_use_from' => '2026-01-15', 'cost' => 100000, 'rate' => 25])->assertCreated()->json('data.id');
    }

    public function test_amortizacija_i_otugjuvanje(): void
    {
        $a = $this->sredstvo();
        $id = $this->api('POST', 'r/depreciation-runs', ['date_from' => '2026-01-01', 'date_to' => '2026-12-31'])->assertCreated()->json('data.id');
        $r = $this->api('GET', "r/depreciation-runs/$id")->json('data');
        $this->assertCount(1, $r['rows']);
        // Од денот на употреба (Уредба 277/2019): 15.01–31.12 = 351 ден од 25.000 годишно.
        $this->assertEqualsWithDelta(25000 * 351 / 365, $r['total'], 0.01, 'Амортизација '.json_encode($r['rows']));
        $this->api('POST', "r/depreciation-runs/$id/post")->assertOk();
        $nbv = $this->api('GET', "r/fixed-assets/$a")->json('data.book_value');
        $this->assertEqualsWithDelta(100000 - $r['total'], $nbv, 0.01);
        // Набавната повеќе не се менува.
        $this->api('PUT', "r/fixed-assets/$a", ['inv_no' => '0001', 'name' => 'Компјутер', 'account_id' => $this->acc($this->f, '012'), 'acquired_at' => '2026-01-10', 'in_use_from' => '2026-01-15', 'cost' => 1, 'rate' => 25])->assertStatus(409);
        $this->api('POST', "r/fixed-assets/$a/dispose", ['date' => '2026-12-31', 'kind' => 'scrap'])->assertOk()->assertJsonPath('data.status', 'disposed');
        $tb = collect($this->api('GET', 'reports/trial-balance?from=2026-01-01&to=2026-12-31')->json('rows'))->keyBy('code');
        $this->assertEqualsWithDelta($nbv, $tb['460']['balance_debit'], 0.01);
        $this->assertEquals(-100000, $tb['012']['balance_debit'] - $tb['012']['balance_credit']);
    }

    public function test_parametri_po_datum(): void
    {
        $this->assertEquals(18.8, Params::num('plata.pio', '2026-06-30'));
        $this->assertEquals(19.9, Params::num('plata.pio', '2026-07-01'));
        $this->api('POST', 'r/parameters', ['key' => 'plata.minat_trud', 'value' => 1, 'valid_from' => '2026-02-01', 'confirmed' => true])->assertCreated()->assertJsonPath('data.own', true);
        $this->assertEquals(1, Params::num('plata.minat_trud', '2026-03-01', $this->f));
        $z = \App\Models\Parameter::whereNull('firm_id')->value('id');
        $this->api('DELETE', "r/parameters/$z")->assertStatus(409);
        $this->assertSame(168, Plati::fond(2026, 8));
    }

    public function test_shema_za_kontiranje(): void
    {
        $k = $this->partner($this->f, 'К');
        $this->api('POST', 'r/posting-accounts/-/set', ['kind' => 'prodazba', 'slot' => 'prihod_uslugi', 'account_code' => '749'])->assertOk();
        $this->api('POST', 'r/posting-accounts/-/set', ['kind' => 'prodazba', 'slot' => 'prihod_uslugi', 'account_code' => '999999'])->assertStatus(422);
        $l = $this->api('POST', 'r/invoices-out/-/preview', ['kind' => 'sales_invoice', 'number' => '1', 'date' => '2026-05-01', 'partner_id' => $k, 'rows' => [['code' => 'service', 'base' => 100]]])->json('lines');
        $this->assertSame(['120', '749'], array_column($l, 'account'));
        $x = collect($this->api('POST', 'r/posting-accounts/-/preview-list')->json('data'))->firstWhere('slot', 'prihod_uslugi');
        $this->assertTrue($x['own'] && $x['confirmed']);
    }
}
