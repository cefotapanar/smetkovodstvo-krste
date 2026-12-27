<?php

namespace Tests\Feature;

use App\Izvestai\Katalog;
use App\Models\CashDesk;
use App\Models\TaxCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Цела 2026 од почетна состојба до отворена 2027 — низ API-то, како што ќе работи
 * сметководителот. Потоа секој извештај во сите три облици.
 *
 *   приход 1.000.000 · набавна 600.000 · плата 50.000 · амортизација · провизија 1.000
 */
class GodinaTest extends TestCase
{
    use RefreshDatabase;

    private $f;

    private $u;

    private array $id = [];

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    private function tc(string $k): int
    {
        return TaxCode::where('code', $k)->value('id');
    }

    private function godina(): void
    {
        [$this->f, $this->u] = $this->ledgerFirm();
        $f = $this->f;
        $a = fn (string $k) => $this->acc($f, $k);
        $k = $this->id['partner'] = $this->partner($f, 'Купувач');
        $s = $this->id['dobavuvac'] = $this->partner($f, 'Добавувач');
        $this->entry($f, $this->u, [['100', 500000, 0], ['900', 0, 500000]], 'ПС', '2026-01-01')->assertCreated();
        $knizi = fn (string $r, array $d) => $this->api('POST', "r/$r/".($this->id["$r-{$d['kind']}"] = $this->api('POST', "r/$r", $d)->assertCreated()->json('data.id')).'/post')->assertOk();

        $knizi('invoices-in', ['kind' => 'purchase_invoice', 'number' => 'В-1', 'date' => '2026-02-01', 'due_date' => '2026-03-01', 'partner_id' => $s, 'rows' => [['code' => 'goods', 'base' => 800000, 'tax_code_id' => $this->tc('В18')]]]);
        $knizi('stock-docs', ['kind' => 'receipt', 'number' => 'П-1', 'date' => '2026-02-01', 'rows' => [['code' => 'goods', 'cost' => 800000]]]);
        $this->entry($f, $this->u, [['659', 800000, 0], ['650', 0, 800000]], 'РН', '2026-02-01')->assertCreated();
        $knizi('invoices-out', ['kind' => 'sales_invoice', 'number' => 'Ф-1', 'date' => '2026-03-01', 'due_date' => '2026-03-31', 'partner_id' => $k, 'rows' => [['code' => 'goods', 'base' => 1000000, 'tax_code_id' => $this->tc('И18'), 'cost' => 600000]]]);

        $lid = $this->api('GET', "lookup/open-items?partner_id=$k")->json('data.0.line_id');
        $b = $this->api('POST', 'r/bank-accounts', ['name' => 'НЛБ', 'number' => '210064531010119', 'account_id' => $a('100'), 'currency' => 'MKD'])->json('data.id');
        $this->id['izvod'] = $this->api('POST', 'r/bank-statements', ['bank_account_id' => $b, 'number' => '1', 'date' => '2026-06-15', 'opening' => 500000, 'closing' => 1499000, 'rows' => [
            ['direction' => 'in', 'amount' => 1000000, 'partner_id' => $k, 'account_id' => $a('120'), 'match_line_id' => $lid, 'purpose' => 'Ф-1'],
            ['direction' => 'out', 'amount' => 1000, 'account_id' => $a('446'), 'purpose' => 'Провизија']]])->assertCreated()->json('data.id');
        $this->api('POST', "r/bank-statements/{$this->id['izvod']}/post")->assertOk();

        $d = $this->id['blagajna'] = CashDesk::where('firm_id', $f->id)->value('id');
        $this->id['uplatnica'] = $this->api('POST', 'r/cash-vouchers', ['cash_desk_id' => $d, 'direction' => 'in', 'date' => '2026-07-01', 'account_id' => $a('100'), 'amount' => 5000, 'description' => 'Подигнато од банка'])->assertCreated()->json('data.id');
        $this->api('POST', 'r/cash-vouchers/-/post-day', ['cash_desk_id' => $d, 'date' => '2026-07-01'])->assertOk();

        $this->api('POST', 'r/employees', ['name' => 'Ана', 'embg' => '0101990450001', 'hired_at' => '2026-01-01', 'gross' => 50000, 'allowance' => true, 'is_active' => true])->assertCreated();
        $this->id['plata'] = $this->api('POST', 'r/payrolls', ['year' => 2026, 'month' => 8])->assertCreated()->json('data.id');
        $this->api('POST', "r/payrolls/{$this->id['plata']}/post")->assertOk();

        $this->entry($f, $this->u, [['012', 100000, 0], ['100', 0, 100000]], 'РН', '2026-01-10')->assertCreated();
        $this->id['sredstvo'] = $this->api('POST', 'r/fixed-assets', ['inv_no' => '0001', 'name' => 'Опрема', 'account_id' => $a('012'), 'acquired_at' => '2026-01-10', 'in_use_from' => '2026-01-10', 'cost' => 100000, 'rate' => 20])->assertCreated()->json('data.id');
        $this->id['amortizacija'] = $this->api('POST', 'r/depreciation-runs', ['date_from' => '2026-01-01', 'date_to' => '2026-12-31'])->assertCreated()->json('data.id');
        $this->api('POST', "r/depreciation-runs/{$this->id['amortizacija']}/post")->assertOk();
        $this->api('POST', 'r/small-inventory', ['inv_no' => 'СИ-0001', 'name' => 'Стол', 'account_id' => $a('351'), 'acquired_at' => '2026-04-01', 'cost' => 3000])->assertCreated();
    }

    private function bb(int $g): \Illuminate\Support\Collection
    {
        return collect($this->api('GET', "reports/trial-balance?from=$g-01-01&to=$g-12-31")->assertJsonPath('balanced', true)->json('rows'))->keyBy('code')
            ->map(fn ($r) => round($r['balance_debit'] - $r['balance_credit'], 2));
    }

    public function test_ddv_prijava(): void
    {
        $this->godina();
        // Март: само излезна (18 % = 180.000). Февруари: само влезна 144.000.
        $p = collect($this->api('GET', 'vat/periods?year=2026')->assertOk()->json('data'))->keyBy('period');
        $this->assertEquals([180000, 0, 180000], [$p['2026-03']['output'], $p['2026-03']['input'], $p['2026-03']['balance']]);
        $this->assertEquals([0, 144000], [$p['2026-02']['output'], $p['2026-02']['input']]);
        $this->assertSame('2026-04-25', $p['2026-03']['due']);

        $this->api('POST', 'vat/submit', ['period' => '2026-02'])->assertCreated();
        $id = $this->api('POST', 'vat/submit', ['period' => '2026-03'])->assertCreated()->json('id');
        $this->api('POST', 'vat/submit', ['period' => '2026-03'])->assertStatus(409);
        $b = $this->bb(2026);
        $this->assertEquals([0, 0, -180000, 144000], [$b['2300'], $b['1300'], $b['2309'], $b['1309']]);
        // Поднесен период е затворен за ДДВ, не и за документ со друг датум на ДДВ.
        $telo = ['kind' => 'sales_invoice', 'number' => 'Ф-9', 'date' => '2026-03-20', 'partner_id' => $this->id['partner'], 'rows' => [['code' => 'goods', 'base' => 100, 'tax_code_id' => $this->tc('И18')]]];
        $d = $this->api('POST', 'r/invoices-out', $telo)->json('data.id');
        $this->api('POST', "r/invoices-out/$d/post")->assertStatus(422)->assertJsonStructure(['errors' => ['tax_date']]);
        $this->api('PUT', "r/invoices-out/$d", $telo + ['tax_date' => '2026-04-02'])->assertOk();
        $this->api('POST', "r/invoices-out/$d/post")->assertOk();
        // Сторно на налогот на пријавата ја отвора пак.
        $this->api('POST', 'journal/'.\App\Models\Filing::find($id)->journal_entry_id.'/storno')->assertCreated();
        $this->assertFalse(collect($this->api('GET', 'vat/periods?year=2026')->json('data'))->firstWhere('period', '2026-03')['filed']);
        $this->api('POST', 'vat/submit', ['period' => '2026-03'])->assertCreated();
        $this->assertSame(2, (int) \App\Models\Filing::latest('id')->value('version'));
        $this->api('POST', 'r/payment-orders/-/from-vat', ['filing_id' => \App\Models\Filing::latest('id')->value('id'), 'date' => '2026-04-20'])->assertOk();
        $this->assertEquals(180000, $this->api('GET', 'r/payment-orders')->json('data.0.amount'));
        $this->api('POST', 'vat/submit', ['period' => '2030-01'])->assertStatus(422);
    }

    public function test_zatvoranje_na_godina(): void
    {
        $this->godina();
        $am = (float) \App\Models\DepreciationRun::value('total');
        $dobivka = 1000000 - 600000 - 50000 - 1000 - $am;

        $bs = $this->api('GET', 'forms/bs?year=2026')->assertOk()->json('data');
        foreach ($bs['checks'] as $c) {
            $this->assertTrue($c['ok'], $c['label'].' '.$c['note']);
        }
        $bu = $this->api('GET', 'forms/bu?year=2026')->json('data');
        foreach ($bu['checks'] as $c) {
            $this->assertTrue($c['ok'], $c['label'].' '.$c['note']);
        }
        $db = collect($this->api('GET', 'forms/db?year=2026')->json('data.fields'))->keyBy('field');
        $danok = (float) $db['56']['value'];
        $this->assertEqualsWithDelta($dobivka * 0.1, $danok, 2);

        $this->api('POST', 'closing/year/opening', ['year' => 2026])->assertStatus(422);
        $this->api('POST', 'closing/year/closing_tax', ['year' => 2026, 'preview' => true])->assertOk()->assertJsonPath('balanced', true);
        $this->api('POST', 'closing/year/closing_tax', ['year' => 2026])->assertCreated();
        $this->api('POST', 'closing/year/closing', ['year' => 2026])->assertCreated();
        $this->api('POST', 'closing/year/closing', ['year' => 2026])->assertStatus(409);

        $b = $this->bb(2026);
        foreach ($b as $kod => $s) {
            if (in_array(((string) $kod)[0], ['4', '7', '8'], true)) {
                $this->assertEquals(0, $s, "Конто $kod не е затворено");
            }
        }
        $this->assertEqualsWithDelta(-($dobivka - $danok), $b['951'], 0.01);
        $this->assertEquals(-$danok, $b['233']);
        // Билансите се исти и по затворањето.
        $po = $this->api('GET', 'forms/bu?year=2026')->json('data');
        $this->assertSame($bu['fields'] ? collect($bu['fields'])->firstWhere('field', '201')['value'] : null, collect($po['fields'])->firstWhere('field', '201')['value']);
        $bs2 = $this->api('GET', 'forms/bs?year=2026')->json('data');
        $this->assertTrue(collect($bs2['checks'])->every(fn ($c) => $c['ok']), json_encode($bs2['checks'], JSON_UNESCAPED_UNICODE));

        $this->api('POST', 'closing/year/opening', ['year' => 2026])->assertCreated();
        $this->api('POST', 'closing/year/transfer', ['year' => 2026])->assertCreated();
        $n = $this->bb(2027);
        foreach ($b as $kod => $s) {
            if ($s != 0 && ! str_starts_with((string) $kod, '95')) {
                $this->assertEquals($s, $n[$kod] ?? null, "Конто $kod не е пренесено");
            }
        }
        $this->assertEqualsWithDelta($b['951'], $n['950'], 0.01);
        // Отворената фактура се пренесе со својот број — и само таа (180.000 остаток).
        $o = $this->api('GET', "lookup/open-items?partner_id={$this->id['partner']}")->json('data');
        $this->assertCount(1, $o);
        $this->assertEquals([180000, 'Ф-1'], [$o[0]['remaining'], $o[0]['doc_number']]);
        $this->assertSame('2026-03-31', $o[0]['due_date']);
        $g = $this->api('GET', 'closing/year?year=2026')->assertOk()->json('data');
        $this->assertTrue(collect($g['steps'])->every(fn ($s) => $s['done']));
        $this->api('GET', 'reports/integrity')->assertJsonPath('chain_ok', true);
    }

    public function test_mesec_i_rachno_pole(): void
    {
        $this->godina();
        $c = collect($this->api('GET', 'closing/month?year=2026&month=8')->assertOk()->json('data'))->keyBy('step');
        $this->assertTrue($c['documents']['ok'] && $c['payroll']['ok']);
        $this->assertFalse($c['vat']['ok']);
        $this->assertNull($c['review']['ok']);
        $c = collect($this->api('POST', 'closing/month/step', ['year' => 2026, 'month' => 8, 'step' => 'review', 'done' => true])->assertOk()->json('data'))->keyBy('step');
        $this->assertTrue($c['review']['ok']);

        $d = collect($this->api('PUT', 'forms/db', ['year' => 2026, 'field' => '03', 'value' => 1234, 'note' => 'проба'])->assertOk()->json('data.fields'))->keyBy('field');
        $this->assertSame([1234, 'manual', 'проба'], [$d['03']['value'], $d['03']['source'], $d['03']['note']]);
        $this->api('PUT', 'forms/db', ['year' => 2026, 'field' => 'xx', 'value' => 1])->assertStatus(422);
        $this->api('POST', 'forms/bs/file', ['year' => 2026])->assertCreated();
        $this->assertSame(1, $this->api('GET', 'r/filings')->json('meta.total'));
    }

    public function test_sekoj_izvestaj_vo_site_oblici(): void
    {
        $this->godina();
        $ent = \App\Models\JournalEntry::where('source_type', 'document')->value('id');
        $ids = ['nalog' => $ent, 'dokument' => $this->id['invoices-out-sales_invoice'], 'uplatnica' => $this->id['uplatnica'], 'izvod' => $this->id['izvod'], 'amortizacija' => $this->id['amortizacija'],
            'sredstvo' => $this->id['sredstvo'], 'plata' => $this->id['plata'], 'listici' => $this->id['plata'], 'plata-isplata' => $this->id['plata']];
        $par = ['from' => '2026-01-01', 'to' => '2026-12-31', 'date' => '2026-12-31', 'year' => 2026, 'period' => '2026-03', 'level' => 'analytic', 'side' => 'receivable', 'days' => 8,
            'account_id' => $this->acc($this->f, '120'), 'partner_id' => $this->id['partner'], 'cash_desk_id' => $this->id['blagajna']];
        $this->assertCount(count(array_filter(Katalog::SITE, fn ($x) => $x[0] !== '')), collect($this->api('GET', 'izvestai')->assertOk()->json('data')));
        foreach (Katalog::SITE as $k => $x) {
            $q = [];
            foreach ($x[3] as $p) {
                $p = rtrim($p, '?');
                $v = $p === 'id' ? $ids[$k] : ($par[$p] ?? null);
                $v !== null && $q[$p] = $v;
            }
            $q = http_build_query($q);
            $j = $this->api('GET', "izvestai/$k?$q");
            $this->assertSame(200, $j->status(), "$k json: ".mb_substr($j->getContent(), 0, 400));
            $h = $this->as($this->u, $this->f)->get("/api/v1/izvestai/$k?format=html&$q");
            $this->assertSame(200, $h->status(), "$k html: ".mb_substr($h->getContent(), 0, 400));
            $this->assertStringContainsString('</html>', $h->getContent(), $k);
            $z = $this->as($this->u, $this->f)->get("/api/v1/izvestai/$k?format=xlsx&$q");
            $this->assertSame(200, $z->status(), "$k xlsx");
            $telo = $z->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $z->streamedContent() : ($z->getContent() ?: file_get_contents($z->baseResponse->getFile()->getPathname()));
            $this->assertStringStartsWith('PK', $telo, "$k xlsx");
        }
    }

    public function test_starosna_i_kamata(): void
    {
        $this->godina();
        $s = $this->api('GET', 'izvestai/starosna?side=receivable&date=2026-12-31')->assertOk()->getContent();
        $this->assertStringContainsString('180000', $s);
        // 1.000.000 платени 15.06 (рок 31.03: 76 дена × 14 %), 180.000 до 30.06 (91 ден × 14 %).
        $r = \App\Moduli\Naplata::kamata($this->f, $this->id['partner'], '2026-01-01', '2026-06-30');
        $this->assertEqualsWithDelta((1000000 * 76 + 180000 * 91) * 0.14 / 365 * 100, $r['total'], 5);
    }
}
