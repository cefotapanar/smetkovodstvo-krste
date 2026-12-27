<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Partner;
use App\Models\TaxCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Секој вид документ → точните ставки. Очекуваното е пресметано рачно по шемата во планот. */
class DokumentiTest extends TestCase
{
    use RefreshDatabase;

    private $f;

    private $u;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->f, $this->u] = $this->ledgerFirm();
    }

    private function tc(string $kod): int
    {
        return TaxCode::where('code', $kod)->value('id');
    }

    private function dok(string $r, array $d): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->postJson("/api/v1/r/$r", $d + ['number' => 'Д-1', 'date' => '2026-05-10']);
    }

    /** Книжи и ги враќа ставките како „конто Д/П износ“. */
    private function knizi(string $r, array $d): array
    {
        $res = $this->dok($r, $d)->assertCreated();
        $id = $res->json('data.id');
        $pregled = $this->as($this->u, $this->f)->postJson("/api/v1/r/$r/$id/preview")->assertOk()->assertJsonPath('balanced', true);
        $e = $this->as($this->u, $this->f)->postJson("/api/v1/r/$r/$id/post")->assertOk()->assertJsonPath('data.status', 'posted')->json('data.entry.id');
        $l = $this->as($this->u, $this->f)->getJson("/api/v1/journal/$e")->assertOk()->json('entry.lines');
        $out = array_map(fn ($x) => $x['account']['code'].' '.($x['debit'] != 0 ? 'Д '.$x['debit'] : 'П '.$x['credit']), $l);
        $this->assertSame($out, array_map(fn ($x) => $x['account'].' '.($x['debit'] != 0 ? 'Д '.$x['debit'] : 'П '.$x['credit']), $pregled->json('lines')), 'Прегледот не е ист како книженото.');

        return $out;
    }

    private function stranec(): int
    {
        return Partner::create(['firm_id' => $this->f->id, 'name' => 'Shenzhen Co', 'country' => 'CN'])->id;
    }

    public function test_izlezna_faktura_so_nabavna(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $this->assertSame(['120 Д 11800', '741 П 8000', '2300 П 1800', '701 Д 5000', '660 П 5000', '740 П 2000'], $this->knizi('invoices-out', ['kind' => 'sales_invoice', 'partner_id' => $k, 'due_date' => '2026-06-10', 'rows' => [
            ['code' => 'goods', 'base' => 8000, 'tax_code_id' => $this->tc('И18'), 'cost' => 5000],
            ['code' => 'service', 'base' => 2000, 'tax_code_id' => $this->tc('И18')],
        ]]));
        // Рокот стигнува на ставката — од него е старосната структура.
        $o = $this->as($this->u, $this->f)->getJson("/api/v1/lookup/open-items?partner_id=$k")->assertOk()->json('data');
        $this->assertCount(1, $o);
        $this->assertSame('2026-06-10', $o[0]['due_date']);
        $this->assertEquals(11800, $o[0]['remaining']);
    }

    public function test_knizno_odobrenie_e_crveno(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $this->assertSame(['120 Д -1180', '741 П -1000', '2300 П -180'], $this->knizi('invoices-out', ['kind' => 'sales_credit', 'partner_id' => $k, 'rows' => [
            ['code' => 'goods', 'base' => 1000, 'tax_code_id' => $this->tc('И18')]]]));
    }

    public function test_avans_i_konecna_faktura(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $this->assertSame(['222 Д 180', '2300 П 180'], $this->knizi('invoices-out', ['kind' => 'sales_advance', 'number' => 'А-1', 'partner_id' => $k, 'rows' => [['code' => 'advance', 'base' => 1000, 'tax_code_id' => $this->tc('И18')]]]));
        // 5.000 + 900 минус аванс 1.000 + 180: купувачот должи 4.720.
        $l = $this->knizi('invoices-out', ['kind' => 'sales_invoice', 'number' => 'Ф-2', 'partner_id' => $k, 'rows' => [
            ['code' => 'goods', 'base' => 5000, 'tax_code_id' => $this->tc('И18')], ['code' => 'advance', 'base' => -1000, 'tax_code_id' => $this->tc('И18')]]]);
        $this->assertSame(['120 Д 4720', '741 П 5000', '2300 П 720', '222 Д 1000'], $l);
    }

    public function test_vlezna_faktura_trosok_i_bez_odbivka(): void
    {
        $s = $this->partner($this->f, 'Добавувач');
        $this->assertSame(['220 П 23600', '650 Д 10000', '1300 Д 1800', '419 Д 11800'], $this->knizi('invoices-in', ['kind' => 'purchase_invoice', 'partner_id' => $s, 'rows' => [
            ['code' => 'goods', 'base' => 10000, 'tax_code_id' => $this->tc('В18')],
            ['code' => 'service', 'base' => 10000, 'tax_code_id' => $this->tc('ВБО')],
        ]]));
    }

    public function test_obratno_odanocuvanje_i_uvoz(): void
    {
        $s = $this->stranec();
        $this->assertSame(['221 П 61500', '419 Д 61500', '1302 Д 11070', '2302 П 11070'], $this->knizi('invoices-in', ['kind' => 'purchase_invoice', 'partner_id' => $s, 'currency' => 'EUR', 'rate' => 61.5, 'rows' => [
            ['code' => 'service', 'base' => 1000, 'tax_code_id' => $this->tc('С18')]]]));
        $this->assertDatabaseHas('journal_lines', ['currency' => 'EUR', 'fc_amount' => -1000]);

        $c = $this->partner($this->f, 'Царинска управа');
        $this->assertSame(['232 П 14230', '652 Д 2500', '1301 Д 11730'], $this->knizi('invoices-in', ['kind' => 'customs', 'number' => 'ЕЦД 1', 'partner_id' => $c, 'rows' => [
            ['code' => 'duty', 'base' => 2500], ['code' => 'vat_import', 'base' => 65166.67, 'vat' => 11730, 'tax_code_id' => $this->tc('У18')]]]));
    }

    public function test_materijalno(): void
    {
        $this->assertSame(['660 Д 10000', '659 П 10000'], $this->knizi('stock-docs', ['kind' => 'receipt', 'rows' => [['code' => 'goods', 'cost' => 10000]]]));
        // Во продавница: рафт 1.770 (ДДВ 270), набавна 1.000 → разлика 500.
        $this->assertSame(['663 Д 1770', '664 П 270', '669 П 500', '660 П 1000'], $this->knizi('stock-docs', ['kind' => 'transfer', 'rows' => [['code' => 'to_retail', 'cost' => 1000, 'shelf' => 1770, 'shelf_vat' => 270]]]));
        $this->assertSame(['663 Д 118', '664 П 18', '669 П 100'], $this->knizi('stock-docs', ['kind' => 'price_change', 'rows' => [['code' => 'change', 'shelf' => 118, 'shelf_vat' => 18]]]));
        $this->assertSame(['400 Д 500', '660 П 500', '630 Д 500', '490 П 500'], $this->knizi('stock-docs', ['kind' => 'work_order', 'rows' => [['code' => 'consumed', 'cost' => 500], ['code' => 'produced', 'cost' => 500]]]));
        $this->assertSame(['764 П 50', '660 Д 50', '464 Д 116', '660 П 80', '2300 П 36'], $l = $this->sobrano($this->knizi('stock-docs', ['kind' => 'stock_count', 'rows' => [
            ['code' => 'surplus', 'cost' => 50], ['code' => 'shortage', 'cost' => 80], ['code' => 'shortage_vat', 'base' => 200, 'tax_code_id' => $this->tc('И18')]]])));
    }

    /** Исто конто и страна во еден збир (описите ги делат ставките). */
    private function sobrano(array $l): array
    {
        $o = [];
        foreach ($l as $x) {
            [$k, $s, $i] = explode(' ', $x);
            $o["$k $s"] = ($o["$k $s"] ?? 0) + $i;
        }

        return array_map(fn ($k, $v) => "$k $v", array_keys($o), $o);
    }

    public function test_dneven_pazar_so_karticki(): void
    {
        $this->assertSame(['102 Д 800', '108 Д 970', '741 П 1500', '2300 П 270', '701 Д 1000', '664 Д 270', '669 Д 500', '663 П 1770'], $this->sort102($this->knizi('stock-docs', ['kind' => 'retail_day', 'data' => ['card' => 970], 'rows' => [
            ['code' => 'sale', 'base' => 1500, 'vat' => 270, 'tax_code_id' => $this->tc('И18'), 'cost' => 1000, 'shelf' => 1770, 'shelf_vat' => 270]]])));
    }

    private function sort102(array $l): array
    {
        usort($l, fn ($a, $b) => (int) str_starts_with($b, '102') <=> (int) str_starts_with($a, '102'));

        return $l;
    }

    public function test_kompenzacija_zatvora_otvoreni_stavki(): void
    {
        $p = $this->partner($this->f, 'Двоен');
        $this->knizi('invoices-out', ['kind' => 'sales_invoice', 'number' => 'И-1', 'partner_id' => $p, 'rows' => [['code' => 'goods', 'base' => 1000, 'tax_code_id' => $this->tc('И18')]]]);
        $this->knizi('invoices-in', ['kind' => 'purchase_invoice', 'number' => 'В-1', 'partner_id' => $p, 'rows' => [['code' => 'goods', 'base' => 500, 'tax_code_id' => $this->tc('В18')]]]);
        $o = collect($this->as($this->u, $this->f)->getJson("/api/v1/lookup/open-items?partner_id=$p")->json('data'))->keyBy('doc_number');
        $this->knizi('settlements', ['kind' => 'compensation', 'number' => 'К-1', 'partner_id' => $p, 'rows' => [
            ['code' => 'free', 'side' => 'D', 'account_id' => $this->acc($this->f, '220'), 'base' => 590, 'match_line_id' => $o['В-1']['line_id']],
            ['code' => 'free', 'side' => 'P', 'account_id' => $this->acc($this->f, '120'), 'base' => 590, 'match_line_id' => $o['И-1']['line_id']]]]);
        $o = $this->as($this->u, $this->f)->getJson("/api/v1/lookup/open-items?partner_id=$p")->json('data');
        $this->assertCount(1, $o);
        $this->assertEquals(590, $o[0]['remaining']);
    }

    public function test_dvoen_broj_zakluchen_i_storno(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $telo = ['kind' => 'sales_invoice', 'partner_id' => $k, 'rows' => [['code' => 'goods', 'base' => 100, 'tax_code_id' => $this->tc('И18')]]];
        $id = $this->dok('invoices-out', $telo)->json('data.id');
        $this->dok('invoices-out', $telo)->assertStatus(422)->assertJsonStructure(['errors' => ['number']]);
        $a = $this->as($this->u, $this->f);
        $e = $a->postJson("/api/v1/r/invoices-out/$id/post")->json('data.entry.id');
        $a->postJson("/api/v1/r/invoices-out/$id/post")->assertStatus(409);
        $a->putJson("/api/v1/r/invoices-out/$id", $telo + ['number' => 'Д-1', 'date' => '2026-05-10'])->assertStatus(409);
        $a->deleteJson("/api/v1/r/invoices-out/$id")->assertStatus(409);
        // Сторно на налогот го ослободува документот за исправка.
        $a->postJson("/api/v1/journal/$e/storno")->assertCreated();
        $a->getJson("/api/v1/r/invoices-out/$id")->assertJsonPath('data.status', 'new')->assertJsonPath('data.entry', null);
        $a->postJson("/api/v1/r/invoices-out/$id/post")->assertOk();
        $this->assertSame(3, \App\Models\JournalEntry::where('firm_id', $this->f->id)->count());
    }

    public function test_pregled_pred_zachuvuvanje_nishto_ne_zapishuva(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $this->as($this->u, $this->f)->postJson('/api/v1/r/invoices-out/-/preview', ['kind' => 'sales_invoice', 'number' => 'X', 'date' => '2026-05-01', 'partner_id' => $k,
            'rows' => [['code' => 'goods', 'base' => 100, 'tax_code_id' => $this->tc('И18')]]])->assertOk()->assertJsonPath('total_debit', 118);
        $this->assertSame(0, Document::count());
    }

    public function test_stale_i_tugja_firma(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $telo = ['kind' => 'sales_invoice', 'number' => 'С-1', 'date' => '2026-05-10', 'partner_id' => $k, 'rows' => [['code' => 'goods', 'base' => 100]]];
        $id = $this->dok('invoices-out', $telo)->json('data.id');
        $this->as($this->u, $this->f)->putJson("/api/v1/r/invoices-out/$id", $telo + ['updated_at' => '2020-01-01T00:00:00+00:00'])->assertStatus(409)->assertJsonPath('error', 'stale');

        [$g, $v] = $this->ledgerFirm();
        $this->as($v, $g)->getJson("/api/v1/r/invoices-out/$id")->assertNotFound();
        $this->as($v, $g)->postJson('/api/v1/r/invoices-out', $telo)->assertStatus(422)->assertJsonStructure(['errors' => ['partner_id']]);
    }

    public function test_priem_od_erp(): void
    {
        $d = ['kind' => 'sales_invoice', 'external_id' => '77', 'number' => 'ИФ-1', 'date' => '2026-05-10', 'partner' => ['id' => 5, 'name' => 'Нов купувач', 'tax_id' => '4030000000001'],
            'rows' => [['code' => 'goods', 'base' => 1000, 'vat' => 180, 'tax_code' => 'И18', 'cost' => 600]]];
        $a = $this->as($this->u, $this->f);
        $prati = fn ($x) => $a->postJson('/api/v1/connector/documents', ['documents' => [$x]])->assertOk();
        $prati($d)->assertJsonPath('data.0.ok', true)->assertJsonPath('data.0.status', 'new');
        $prati($d);
        $this->assertSame(1, Document::count());
        $this->assertSame(1, (int) Document::first()->version);
        $d['rows'][0]['base'] = 2000;
        $d['rows'][0]['vat'] = 360;
        $prati($d);
        $this->assertSame(2, (int) Document::first()->version);
        $this->assertEquals(2360, Document::first()->total);
        $id = Document::value('id');
        $a->deleteJson("/api/v1/r/inbox/$id")->assertStatus(409);
        $a->postJson("/api/v1/r/inbox/$id/post")->assertOk();
        $d['rows'][0]['base'] = 3000;
        $prati($d)->assertJsonPath('data.0.ok', false)->assertJsonPath('data.0.error', 'locked');
        $a->postJson('/api/v1/connector/withdraw', ['kind' => 'sales_invoice', 'external_id' => '77'])->assertStatus(409);
        $a->getJson('/api/v1/connector/status')->assertJsonPath('data.0.status', 'posted');
        $prati(['kind' => 'nesto'] + $d)->assertJsonPath('data.0.ok', false);
    }

    public function test_povekje_odednash(): void
    {
        $k = $this->partner($this->f, 'Купувач');
        $ids = [];
        foreach (['1', '2'] as $n) {
            $ids[] = $this->dok('invoices-out', ['kind' => 'sales_invoice', 'number' => $n, 'partner_id' => $k, 'rows' => [['code' => 'goods', 'base' => $n === '1' ? 100 : 0]]])->json('data.id');
        }
        $this->as($this->u, $this->f)->postJson('/api/v1/r/invoices-out/-/post', ['ids' => $ids])->assertOk()->assertJsonPath('posted', 1)->assertJsonCount(1, 'errors');
    }
}
