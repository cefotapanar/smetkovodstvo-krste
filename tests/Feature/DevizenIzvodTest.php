<?php

namespace Tests\Feature;

use App\Models\ExchangeRate;
use App\Models\Partner;
use App\Models\TaxCode;
use App\Moduli\Naplata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Текот на Стефан: фактура во евра → откуп од денарската → девизите влегуваат → добавувачот се плаќа. */
class DevizenIzvodTest extends TestCase
{
    use RefreshDatabase;

    private const KURSEVI = ['2026-05-01' => 61.5, '2026-05-10' => 61.6, '2026-05-20' => 61.7, '2026-05-31' => 61.8, '2026-06-10' => 61.4];

    private $f;

    private $u;

    private int $den;

    private int $dev;

    private int $p;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->f, $this->u] = $this->ledgerFirm();
        foreach (self::KURSEVI as $d => $k) {
            ExchangeRate::create(['date' => $d, 'currency' => 'EUR', 'rate' => $k, 'source' => 'nbrm']);
        }
        $this->den = $this->api('POST', 'r/bank-accounts', ['name' => 'Денарска', 'number' => '210064531010119', 'account_id' => $this->acc($this->f, '100'), 'currency' => 'MKD'])->json('data.id');
        $this->dev = $this->api('POST', 'r/bank-accounts', ['name' => 'Девизна', 'number' => '210064531010220', 'account_id' => $this->acc($this->f, '103'), 'currency' => 'EUR'])->json('data.id');
        $this->p = Partner::create(['firm_id' => $this->f->id, 'name' => 'ZAMEL Sp. z o.o.', 'country' => 'PL'])->id;
    }

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    private function faktura(string $broj, float $iznos, string $den = '2026-05-01'): void
    {
        $id = $this->api('POST', 'r/invoices-in', ['kind' => 'purchase_invoice', 'number' => $broj, 'date' => $den, 'partner_id' => $this->p, 'currency' => 'EUR',
            'rows' => [['code' => 'goods', 'base' => $iznos, 'tax_code_id' => TaxCode::where('code', 'В00')->value('id')]]])->assertCreated()->json('data.id');
        $this->api('POST', "r/invoices-in/$id/post")->assertOk();
    }

    /** Увоз на MT940 → книжење, без рака на човек. */
    private function uvezi(string $smetka, string $val, string $den, array $stavki): array
    {
        $d6 = str_replace('-', '', substr($den, 2));
        $kraj = 1000000;
        $t = "{1:F01NLB}{2:O940}{4:\n:20:1\n:25:$smetka\n:28C:".substr($d6, 2)."\n:60F:C{$d6}{$val}1000000,00\n";
        foreach ($stavki as [$dc, $iznos, $ime, $opis, $kod]) {
            $kraj += $dc === 'C' ? $iznos : -$iznos;
            $t .= ":61:{$d6}".substr($d6, 2).$dc.number_format($iznos, 2, ',', '')."NMSC//R\n:86:/ORDP/1/BNAME/$ime/PRPD/$opis/CODE/$kod\n";
        }
        $t .= ":62F:C{$d6}{$val}".number_format($kraj, 2, ',', '')."\n-}";
        $r = $this->api('POST', 'r/bank-statements/-/import', ['raw' => $t])->assertOk();
        $this->assertCount(1, $r->json('created'), json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $id = $r->json('created.0');
        $this->api('POST', "r/bank-statements/$id/preview")->assertOk()->assertJsonPath('balanced', true);
        $this->api('POST', "r/bank-statements/$id/post")->assertOk();

        return $this->api('GET', "r/bank-statements/$id")->json('data');
    }

    private function otvoreno(): array
    {
        return $this->api('GET', "lookup/open-items?partner_id={$this->p}")->json('data');
    }

    private function saldo(string $konto): float
    {
        $r = collect($this->api('GET', 'reports/trial-balance?from=2026-01-01&to=2026-12-31')->json('rows'))->firstWhere('code', $konto);

        return round((float) ($r['balance_debit'] ?? 0) - (float) ($r['balance_credit'] ?? 0), 2);
    }

    public function test_celiot_tek(): void
    {
        $this->faktura('ZK1', 280);
        $this->uvezi('210064531010119', 'MKD', '2026-05-10', [['D', 17304, 'НЛБ Банка', 'Купопродажба на девизи, зад.бр.: 1', 'FREX']]);
        $this->assertEquals(17304, $this->saldo('101'));
        $s = $this->uvezi('210064531010220', 'EUR', '2026-05-10', [['C', 280, 'НЛБ Банка', 'Купопродажба на девизи', 'FREX'], ['D', 280, 'ZAMEL SP. Z O.O.', 'INV ZK1', '']]);
        $this->assertSame(['101', '221'], array_column(array_column($s['rows'], 'account'), 'code'));
        $this->assertSame([], $this->otvoreno());
        $this->assertEquals([0, 0, 0], [$this->saldo('101'), $this->saldo('221'), $this->saldo('103')]);
        // 280 × (61,60 − 61,50) = 28 по плаќањето; 17.304 − 280 × 61,60 = 56 по откупот.
        $this->assertEquals(84, $this->saldo('475'));
        $this->assertSame([], Naplata::kursniRazliki($this->f, '2026-05-31'));
    }

    public function test_devizniot_izvod_prv(): void
    {
        $this->uvezi('210064531010220', 'EUR', '2026-05-10', [['C', 280, 'НЛБ Банка', 'Купопродажба на девизи', 'FREX']]);
        $this->assertEquals(-17248, $this->saldo('101'));
        $this->uvezi('210064531010119', 'MKD', '2026-05-10', [['D', 17304, 'НЛБ Банка', 'Купопродажба на девизи', '479']]);
        $this->assertEquals([0, 56], [$this->saldo('101'), $this->saldo('475')]);
        // Следниот откуп не се врзува со веќе затворениот.
        $this->uvezi('210064531010220', 'EUR', '2026-05-20', [['C', 280, 'НЛБ Банка', 'Купопродажба на девизи', 'FREX']]);
        $this->assertEquals([-17276, 56], [$this->saldo('101'), $this->saldo('475')]);
    }

    public function test_na_delovi_i_po_kursni_razliki(): void
    {
        $this->faktura('ZK1', 1000);
        $this->api('POST', 'exchange-differences', ['date' => '2026-05-31'])->assertCreated();
        $l = collect($this->otvoreno())->firstWhere('doc_number', 'ZK1');
        $plati = function (string $den, float $iznos) use ($l) {
            $id = $this->api('POST', 'r/bank-statements', ['bank_account_id' => $this->dev, 'number' => $den, 'date' => $den, 'opening' => 1000, 'closing' => 1000 - $iznos, 'rows' => [
                ['direction' => 'out', 'amount' => $iznos, 'account_id' => $l['account']['id'], 'partner_id' => $this->p, 'doc_number' => 'ZK1', 'match_line_id' => $l['line_id']]]])->assertCreated()->json('data.id');
            $this->api('POST', "r/bank-statements/$id/post")->assertOk();
        };
        $plati('2026-05-31', 400);
        $this->assertEquals([-600, 0], [collect($this->otvoreno())->firstWhere('doc_number', 'ZK1')['fc_remaining'], $this->saldo('775')]);
        $plati('2026-06-10', 600);
        $this->assertSame([], $this->otvoreno());
        $this->assertEquals([0, 300, -240], [$this->saldo('221'), $this->saldo('475'), $this->saldo('775')]);
    }

    public function test_plateno_pred_fakturata(): void
    {
        $this->uvezi('210064531010220', 'EUR', '2026-05-10', [['D', 280, 'ZAMEL Sp. z o.o.', 'Proforma 7', '']]);
        $this->faktura('ZK9', 280, '2026-05-20');
        $o = $this->otvoreno();
        $this->assertCount(2, $o);
        $r = $this->api('POST', 'open-items/match', ['line_id' => $o[0]['line_id'], 'other_line_id' => $o[1]['line_id']])->assertCreated();
        $this->assertNotNull($r->json('entry.label'));
        $this->assertSame([], $this->otvoreno());
        // Платени 17.248, обврската е 17.276 — приход од курсна разлика.
        $this->assertEquals([0, -28], [$this->saldo('221'), $this->saldo('775')]);
    }

    public function test_storno_gi_vrakja_i_provizija_ne_se_preceniuva(): void
    {
        $this->uvezi('210064531010119', 'MKD', '2026-05-10', [['D', 17304, 'НЛБ', 'Купопродажба на девизи', 'FREX']]);
        $s = $this->uvezi('210064531010220', 'EUR', '2026-05-10', [['C', 280, 'НЛБ', 'Купопродажба на девизи', 'FREX'], ['D', 10, 'НЛБ', 'Провизија', '666']]);
        $this->assertEquals([0, 616], [$this->saldo('101'), $this->saldo('446')]);
        $this->assertSame(['103'], array_column(Naplata::kursniRazliki($this->f, '2026-05-31'), 'code'));
        $this->api('POST', "journal/{$s['entry']['id']}/storno", ['date' => '2026-05-20'])->assertSuccessful();
        $this->assertEquals([17304, 0], [$this->saldo('101'), $this->saldo('475')]);
        // Поправениот извод пак ја наоѓа истата страна.
        $this->uvezi('210064531010220', 'EUR', '2026-05-20', [['C', 280, 'НЛБ', 'Купопродажба на девизи', 'FREX']]);
        $this->assertEquals([0, 28], [$this->saldo('101'), $this->saldo('475')]);
    }

    public function test_pogreshna_valuta_na_smetkata(): void
    {
        $r = $this->api('POST', 'r/bank-statements/-/import', ['raw' => "{1:F}{2:O}{4:\n:25:210064531010119\n:28C:1\n:60F:C260510EUR0,00\n:62F:C260510EUR0,00\n-}"])->assertOk();
        $this->assertStringContainsString('EUR', $r->json('skipped.0'));
    }
}
