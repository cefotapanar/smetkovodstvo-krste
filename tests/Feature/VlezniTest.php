<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\ErpRecord;
use App\Models\ExchangeRate;
use App\Models\Partner;
use App\Models\TaxCode;
use App\Moduli\Krste;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Влезни фактури од Крсте: распоред, девизи, увоз и услуга од странство. */
class VlezniTest extends TestCase
{
    use RefreshDatabase;

    private array $dok = [];

    private string $edb = '';

    private bool $nbrm = true;

    private array $povici = [];

    private $f;

    private $u;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'nbrm')) {
                return $this->nbrm ? Http::response('<?xml version="1.0" encoding="utf-16"?><A><GetExchangeRate><Datum>2027-01-14T00:00:00</Datum><Oznaka>EUR</Oznaka><Nomin>1</Nomin><Sreden>61.5</Sreden></GetExchangeRate>'
                    .'<GetExchangeRate><Datum>2027-01-14T00:00:00</Datum><Oznaka>USD</Oznaka><Nomin>1</Nomin><Sreden>56.7711</Sreden></GetExchangeRate></A>') : Http::response('', 500);
            }
            $pat = parse_url($r->url(), PHP_URL_PATH);
            if (str_ends_with($pat, '/smetkovodstvo')) {
                return Http::response(['firm' => ['name' => 'Фирма', 'tax_id' => $this->edb]]);
            }
            if (! str_contains($pat, '/purchase_invoice')) {
                return Http::response(['data' => [], 'next' => null, 'trial' => true]);
            }
            $sto = basename($pat);
            if ($sto === 'purchase_invoice') {
                return Http::response(['data' => array_values($this->dok), 'next' => null, 'trial' => true]);
            }
            $this->povici[] = $sto;

            return Http::response(['data' => array_map(function ($x) use ($sto) {
                $id = is_array($x) ? $x['id'] : $x;
                $ok = ! is_array($x) || $this->dok[$id]['hash'] === $x['hash'];
                $ok && $this->dok[$id]['state'] = ['take' => 'taken', 'book' => 'booked', 'unbook' => 'taken', 'release' => 'ready'][$sto];

                return ['id' => $id, 'ok' => $ok, 'message' => $ok ? null : 'сменета'];
            }, $r['documents'] ?? $r['ids'])]);
        });
        $this->travelTo('2027-02-10 10:00');
        [$this->f, $this->u] = $this->ledgerFirm();
        $this->edb = $this->f->tax_id;
        Krste::povrzi($this->f, 'https://unimer.krste.mk', 'sk');
    }

    private const SHPEDITER = ['id' => 7, 'name' => 'Шпедитер ДООЕЛ', 'tax_id' => null, 'country' => 'MK', 'is_foreign' => false];

    private const STRANEC = ['id' => 8, 'name' => 'Polymaker B.V.', 'tax_id' => null, 'country' => 'NL', 'is_foreign' => true];

    private function v(int $id, array $rows, array $x = []): void
    {
        $d = $x + ['id' => $id, 'kind' => 'purchase_invoice', 'number' => "$id/27", 'own_number' => "ВФ-2027-000$id", 'date' => '2027-01-14', 'tax_date' => '2027-01-14', 'due_date' => null,
            'partner' => self::SHPEDITER, 'currency' => 'MKD', 'rate' => 1, 'description' => '', 'total' => round(array_sum(array_map(fn ($r) => $r['base'] + $r['vat'], $rows)), 2), 'rows' => $rows];
        $this->dok[$id] = $d + ['hash' => md5(json_encode($d)), 'state' => $this->dok[$id]['state'] ?? 'ready'];
    }

    private static function r(string $opis, float $base, float $vat, string $tc, ?string $code = null): array
    {
        return array_filter(['code' => $code], fn ($x) => $x !== null) + ['description' => $opis, 'base' => $base, 'vat' => $vat, 'tax_code' => $tc];
    }

    private function prezemi(string $st = 'new'): array
    {
        Krste::osvezi($this->f, true);

        return Krste::uvezi($this->f, 'purchase_invoice', $st, null, $this->u);
    }

    private function doc(int $id): Document
    {
        return Document::where('kind', 'purchase_invoice')->where('external_id', (string) $id)->firstOrFail();
    }

    /** @param array<int, array{0: string, 1: string}> $kako по ред: вид ставка, даночна шифра */
    private function rasporedi(int $id, array $kako, array $uste = [])
    {
        $d = $this->doc($id);
        $rows = $d->rows()->get()->filter(fn ($r) => isset($kako[$r->row_no]))->map(fn ($r) => ['id' => $r->id, 'code' => $kako[$r->row_no][0],
            'tax_code_id' => TaxCode::where('code', $kako[$r->row_no][1])->value('id'), 'account_id' => $kako[$r->row_no][2] ?? null])->values()->all();

        return $this->as($this->u, $this->f)->postJson("/api/v1/r/inbox/{$d->id}/arrange", ['rows' => $rows] + $uste);
    }

    private function knizi(int $id): array
    {
        $e = $this->as($this->u, $this->f)->postJson("/api/v1/r/inbox/{$this->doc($id)->id}/post")->assertOk()->json('data.entry.id');
        $n = $this->as($this->u, $this->f)->getJson("/api/v1/journal/$e")->assertOk()->json('entry');
        $this->assertTrue($n['balanced']);
        $o = [];
        foreach ($n['lines'] as $l) {
            $k = $l['account']['code'].($l['debit'] != 0 ? ' Д' : ' П');
            $o[$k] = round(($o[$k] ?? 0) + ($l['debit'] != 0 ? $l['debit'] : $l['credit']), 2);
        }

        return [$o, array_column($n['vat'], null, 'tax_code'), $n];
    }

    private const SHPED = [['Услуга за увозно царинење', 3300, 594, 'В18'], ['Макцис', 70, 0, 'В00'], ['Платена царина по ЕЦД', 21587, 0, 'В00'], ['Увозен ДДВ (пренесен)', 0, 56097, 'У18', 'vat_import']];

    public function test_shpediter_se_rasporeduva_ednash_i_se_pameti(): void
    {
        $this->v(1, array_map(fn ($r) => self::r(...$r), self::SHPED));
        $this->assertSame(['imported' => 1, 'errors' => []], $this->prezemi());
        $d = $this->doc(1);
        $this->assertSame('ВФ-2027-0001', $d->data['own_number']);
        $this->as($this->u, $this->f)->getJson('/api/v1/r/inbox')->assertJsonPath('data.0.unset', 3)->assertJsonPath('data.0.foreign', false);

        // Нераспределена не се книжи и не оди ни до Крсте.
        $this->as($this->u, $this->f)->postJson("/api/v1/r/inbox/{$d->id}/post")->assertStatus(422)->assertJsonFragment(['message' => '3 ставки чекаат „🏷 Распореди“ — кажи што е: стока, зависен трошок, услуга…']);
        $this->as($this->u, $this->f)->postJson("/api/v1/r/inbox/{$d->id}/preview")->assertStatus(422);
        $this->assertSame(['take'], $this->povici);

        $this->rasporedi(1, [1 => ['dependent', 'В18'], 2 => ['dependent', 'В00'], 3 => ['duty', 'В00']])->assertOk()->assertJsonPath('data.unset', 0);
        [$k, $ddv, $n] = $this->knizi(1);
        $this->assertEquals(['220 П' => 81648, '651 Д' => 3370, '652 Д' => 21587, '1300 Д' => 594, '1301 Д' => 56097], $k);
        $this->assertEquals([311650, 56097], [$ddv['У18']['base'], $ddv['У18']['vat']], 'основата е царинската вредност');
        $this->assertSame('1/27', $n['lines'][0]['doc_number']);

        // Следната од истиот: по опис, и со друга бројка во него; новиот опис чека.
        $r = array_map(fn ($r) => self::r(...$r), self::SHPED);
        $r[2]['description'] = 'Платена царина по ЕЦД 77';
        $this->v(2, [...$r, self::r('Складишнина', 1200, 216, 'В18')]);
        $this->assertSame([], $this->prezemi()['errors']);
        $this->assertSame(['dependent', 'dependent', 'duty', 'vat_import', 'dependent'], $this->doc(2)->rows()->pluck('code')->all(), 'со ДДВ досега само зависен трошок → и новиот');
        $r[] = self::r('Копирање', 100, 0, 'В00');
        $this->v(3, $r);
        $this->prezemi();
        $this->assertSame('unset', $this->doc(3)->rows()->get()->last()->code, 'без ДДВ имало и царина и трошок → не се погодува');
    }

    public function test_pameteno_bez_odbivka_i_sopstveno_konto(): void
    {
        $this->v(1, [self::r('Гориво 01/27', 1000, 180, 'В18')]);
        $this->prezemi();
        $konto = $this->acc($this->f, '449');
        $this->rasporedi(1, [1 => ['expense', 'ВБО', $konto]])->assertOk();
        $this->assertEquals(['220 П' => 1180, '449 Д' => 1180], $this->knizi(1)[0]);
        $this->v(2, [self::r('Гориво 02/27', 2000, 360, 'В18')]);
        $this->prezemi();
        $r = $this->doc(2)->rows()->with('taxCode')->first();
        $this->assertEquals(['expense', $konto, 'ВБО', 360], [$r->code, $r->account_id, $r->taxCode->code, (float) $r->vat]);
    }

    public function test_stranska_stoka_vo_valuta_na_221_po_sreden_kurs(): void
    {
        $this->v(1, [self::r('PLA црна', 1000.10, 0, 'В00'), self::r('PLA бела', 868.92, 0, 'В00')], ['partner' => self::STRANEC, 'currency' => 'EUR', 'rate' => 61.8]);
        $this->assertSame([], $this->prezemi()['errors']);
        $d = $this->doc(1);
        $this->assertSame([61.5, 61.8], [(float) $d->rate, (float) $d->data['erp_rate']], 'НБРСМ, не курсот на купување');
        $this->dok[1]['rate'] = 61.9;      // дотеран по плаќањето: не е „сменета“
        $this->assertSame(0, $this->prezemi('changed')['imported']);
        $this->rasporedi(1, [1 => ['goods', 'В00'], 2 => ['goods', 'В00']])->assertOk();
        [$k, $ddv, $n] = $this->knizi(1);
        $this->assertEquals(['221 П' => 114944.73, '650 Д' => 114944.73], $k);
        $this->assertCount(2, $n['lines'], 'артиклите се еден збир');
        $l = \App\Models\JournalLine::where('journal_entry_id', $n['id'])->whereNotNull('partner_id')->first();
        $this->assertEquals(['EUR', -1869.02], [$l->currency, (float) $l->fc_amount]);
        $this->assertEquals(0, $ddv['В00']['vat']);
        $this->as($this->u, $this->f)->getJson('/api/v1/r/invoices-in?origin=foreign&from=2027-01-01&to=2027-12-31')->assertJsonPath('meta.total', 1);
        $this->as($this->u, $this->f)->getJson('/api/v1/r/invoices-in?origin=domestic&from=2027-01-01&to=2027-12-31')->assertJsonPath('meta.total', 0);
    }

    public function test_usluga_od_stranstvo_danokot_go_presmetuvame_nie(): void
    {
        $this->v(1, [self::r('Claude Pro Jan 14', 20, 0, 'В00')], ['partner' => self::STRANEC, 'currency' => 'USD', 'rate' => 56.85]);
        $this->prezemi();
        $o = $this->rasporedi(1, [1 => ['service', 'С18']])->assertOk();
        $this->assertEquals(20, $o->json('data.total'), 'на добавувачот му се должи без данокот');
        $this->assertEquals(3.6, $o->json('data.rows.0.vat'));
        // Предомислување назад го брише данокот, а не „на фактурата има ДДВ“.
        $this->assertEquals(0, $this->rasporedi(1, [1 => ['service', 'В00']])->assertOk()->json('data.rows.0.vat'));
        $this->rasporedi(1, [1 => ['service', 'С18']])->assertOk();
        [$k, $ddv] = $this->knizi(1);
        $this->assertEquals(['221 П' => 1135.42, '419 Д' => 1135.42, '1302 Д' => 204.38, '2302 П' => 204.38], $k);
        $this->assertEquals([1135.42, 204.38], [$ddv['С18']['base'], $ddv['С18']['vat']]);
        // Февруари: памети дека е услуга од странство и сам го пресметува данокот.
        $this->v(2, [self::r('Claude Pro Feb 14', 30, 0, 'В00')], ['partner' => self::STRANEC, 'currency' => 'USD', 'rate' => 57]);
        $this->assertSame([], $this->prezemi()['errors']);
        $r = $this->doc(2)->rows()->with('taxCode')->first();
        $this->assertEquals(['service', 'С18', 5.4, 30], [$r->code, $r->taxCode->code, (float) $r->vat, (float) $this->doc(2)->total]);
    }

    public function test_pogreshna_shifra_i_tugja_faktura_ne_minuvaat(): void
    {
        $this->v(1, [self::r('Услуга', 1000, 180, 'В18'), self::r('Без ДДВ', 50, 0, 'В00'), self::r('Увозен ДДВ', 0, 900, 'У18', 'vat_import'), ['code' => 'rounding', 'base' => -0.4, 'vat' => 0]]);
        $this->prezemi();
        foreach ([[1 => ['service', 'С18']], [1 => ['service', 'В00']], [1 => ['service', 'В10']], [2 => ['service', 'В18']], [1 => ['service', 'У18']], [3 => ['vat_import', 'В18']], [3 => ['vat_import', 'В00']], [1 => ['service', 'И18']], [1 => ['unset', 'В18']], [1 => ['vat_import', 'У18']]] as $losho) {
            $this->rasporedi(1, $losho)->assertStatus(422);
        }
        $this->assertSame(['unset', 'unset', 'vat_import', 'rounding'], $this->doc(1)->rows()->pluck('code')->all(), 'одбиеното ништо не остава');
        $this->rasporedi(1, [1 => ['service', 'В18'], 2 => ['service', 'В00'], 4 => ['goods', 'В00']], ['tax_date' => '2027-02-03'])->assertOk()->assertJsonPath('data.tax_date', '2027-02-03');
        [$k] = $this->knizi(1);
        $this->assertEquals(['220 П' => 2129.6, '419 Д' => 1050, '1300 Д' => 180, '1301 Д' => 900, '479 Д' => -0.4], $k);
        $this->rasporedi(1, [1 => ['goods', 'В18']])->assertStatus(409);
        [$f2, $u2] = $this->ledgerFirm();
        $this->as($u2, $f2)->postJson("/api/v1/r/inbox/{$this->doc(1)->id}/arrange", ['rows' => [['id' => 1, 'code' => 'goods']]])->assertNotFound();
        $gleda = $this->makeUser();
        $this->grant($gleda, $this->f, ['inbox']);
        $this->as($gleda, $this->f)->postJson("/api/v1/r/inbox/{$this->doc(1)->id}/arrange", ['rows' => [['id' => 1, 'code' => 'goods']]])->assertForbidden();
    }

    public function test_shto_ne_smee_da_vleze(): void
    {
        $r = [self::r('Нешто', 100, 18, 'В18')];
        $this->v(1, $r, ['number' => null]);
        $this->v(2, $r, ['partner' => self::SHPEDITER, 'currency' => 'EUR', 'rate' => 61]);
        $this->v(3, $r);
        $this->v(4, $r, ['number' => '3/27']);
        $this->v(5, $r, ['number' => '3/27', 'partner' => ['id' => 9, 'name' => 'Друг', 'country' => 'MK']]);
        $this->nbrm = false;
        $this->v(6, [self::r('Стока', 100, 0, 'В00')], ['partner' => self::STRANEC, 'currency' => 'EUR', 'rate' => 61, 'date' => '2027-01-20', 'tax_date' => '2027-01-20']);
        $o = $this->prezemi();
        $this->assertSame(['нема број од добавувачот — внеси го во Крсте', 'фактурата е во EUR, а добавувачот стои како домашен — во Крсте означи го „Странски“', 'Нема курс за EUR на 20.01.2027 — внеси го во „Курсна листа“.'], array_column($o['errors'], 'message'));
        $this->assertSame(3, $o['imported']);
        $this->assertSame('ready', $this->dok[6]['state'], 'непреземената не останува врзана во Крсте');
        $this->assertStringContainsString('ВФ-2027-0001', ErpRecord::where('external_id', 1)->value('label'));

        // Ист број од ист добавувач се кажува пред кликот; од друг — не.
        $this->v(7, $r, ['number' => '3/27']);
        $this->v(8, $r, ['number' => '3/27', 'partner' => ['id' => 10, 'name' => 'Трет', 'country' => 'MK']]);
        Krste::osvezi($this->f, true);
        $z = array_column($this->as($this->u, $this->f)->getJson('/api/v1/krste/purchase_invoice?status=new')->assertOk()->json('data'), 'note', 'external_id');
        $this->assertSame(['веќе има фактура со ист број од истиот добавувач', ''], [$z[7], $z[8]]);

        ExchangeRate::create(['date' => '2027-01-20', 'currency' => 'EUR', 'rate' => 61.6, 'source' => 'manual']);
        $id = ErpRecord::where('external_id', 6)->value('id');
        $this->assertSame(1, Krste::uvezi($this->f, 'purchase_invoice', 'new', [$id], $this->u)['imported']);
    }

    public function test_kursot_se_zema_so_edno_baranje_i_nikogash_vcherashen(): void
    {
        $nbrm = fn () => count(Http::recorded(fn ($r) => str_contains($r->url(), 'nbrm')));
        $x = ['partner' => self::STRANEC, 'currency' => 'EUR', 'rate' => 61];
        ExchangeRate::create(['date' => '2027-01-12', 'currency' => 'EUR', 'rate' => 60, 'source' => 'manual']);
        foreach (['2027-01-14', '2027-01-13', '2027-01-12', '2027-01-14'] as $i => $den) {
            $this->v($i + 1, [self::r('Стока', 100, 0, 'В00')], ['date' => $den, 'tax_date' => $den] + $x);
        }
        // Листата во пробата ја има само за 14.01: 13.01 не смее тивко да го земе курсот од 12.01.
        $o = $this->prezemi();
        $this->assertSame([3, 'Нема курс за EUR на 13.01.2027 — внеси го во „Курсна листа“.'], [$o['imported'], $o['errors'][0]['message']]);
        $this->assertSame(1, $nbrm());
        $this->assertEquals([61.5, 60], [$this->doc(1)->rate, $this->doc(3)->rate], 'рачно внесениот останува');
    }

    public function test_kurs_so_izvor_i_listata_se_polni_sama(): void
    {
        // Датумот на фактурата, не периодот за ДДВ кога е примена (31.01).
        $this->v(1, [self::r('Стока', 100, 0, 'В00')], ['date' => '2027-01-14', 'tax_date' => '2027-01-31', 'partner' => self::STRANEC, 'currency' => 'EUR', 'rate' => 61.8]);
        $this->assertSame([1, []], array_values($this->prezemi()));
        $d = $this->doc(1);
        $x = $this->as($this->u, $this->f)->getJson("/api/v1/r/invoices-in/{$d->id}")->assertOk()->json('data');
        $this->assertEquals([61.5, 'среден курс на НБРСМ за 14.01.2027', 6150], [$x['rate'], $x['rate_note'], $x['total_mkd']]);

        $k = fn ($v, $den) => $this->as($this->u, $this->f)->getJson("/api/v1/lookup/rate?currency={$v}&date={$den}")->assertOk()->json();
        $this->assertEquals(['rate' => 56.7711, 'note' => 'среден курс на НБРСМ за 14.01.2027'], $k('USD', '2027-01-14'));
        $this->assertSame(['rate' => null, 'note' => 'нема курс за 15.01.2027 — внеси го рачно'], $k('USD', '2027-01-15'));
        ExchangeRate::create(['date' => '2027-01-15', 'currency' => 'USD', 'rate' => 57, 'source' => 'manual']);
        $this->assertSame('од курсната листа за 15.01.2027, рачно внесен', $k('USD', '2027-01-15')['note']);
        $this->assertStringContainsString('рачно внесен на документот (НБРСМ за 14.01.2027: 61,5000)', \App\Moduli\Kursevi::opis('EUR', 60.0, '2027-01-14'));

        ExchangeRate::query()->delete();
        \App\Moduli\Kursevi::dopolni();
        $this->assertSame(2, ExchangeRate::where('source', 'nbrm')->count());
    }

    public function test_smeneta_vo_krste_go_chuva_rasporedot(): void
    {
        $this->v(1, [self::r('Превоз', 1000, 180, 'В18'), self::r('Кафе', 100, 18, 'В18')]);
        $this->prezemi();
        $this->rasporedi(1, [1 => ['dependent', 'В18'], 2 => ['expense', 'ВБО']])->assertOk();
        $this->v(1, [self::r('Превоз', 1500, 270, 'В18'), self::r('Кафе', 100, 18, 'В18'), self::r('Ново', 10, 1.8, 'В18')]);
        $this->assertSame(1, $this->prezemi('changed')['imported']);
        $this->assertSame([['dependent', 'В18'], ['expense', 'ВБО'], ['unset', 'В18']], $this->doc(1)->rows()->with('taxCode')->get()->map(fn ($r) => [$r->code, $r->taxCode->code])->all());
        $this->assertEquals(1899.8, $this->doc(1)->total);
    }

    public function test_kuf_odvoeno_domashni_stranski_i_uvoz(): void
    {
        $this->v(1, array_map(fn ($r) => self::r(...$r), self::SHPED));
        $this->v(2, [self::r('Стока', 100, 0, 'В00', 'goods')], ['partner' => self::STRANEC, 'currency' => 'EUR', 'rate' => 61]);
        $this->v(3, [self::r('Софтвер', 10, 0, 'В00')], ['partner' => ['id' => 11, 'name' => 'Anthropic', 'country' => 'US'], 'currency' => 'USD', 'rate' => 57]);
        $this->prezemi();
        $this->rasporedi(1, [1 => ['dependent', 'В18'], 2 => ['dependent', 'В00'], 3 => ['duty', 'В00']])->assertOk();
        $this->rasporedi(3, [1 => ['service', 'С18']])->assertOk();
        array_map($this->knizi(...), [1, 2, 3]);
        $o = $this->as($this->u, $this->f)->getJson('/api/v1/izvestai/kuf?from=2027-01-01&to=2027-01-31')->assertOk()->json();
        $d = array_column($o['sections'] ?? $o['data']['sections'], null, 'title');
        $this->assertSame(['Набавки во земјата', 'Набавки од странство', 'Увоз — данок платен на Царина', ''], array_keys($d));
        $this->assertEquals([25551, 594], [$d['Набавки во земјата']['totals']['vk'], $d['Набавки во земјата']['totals']['d18']]);
        $this->assertEquals([6150 + 567.71, 2], [$d['Набавки од странство']['totals']['vk'], count($d['Набавки од странство']['rows'])]);
        $this->assertEquals([311650, 56097], [$d['Увоз — данок платен на Царина']['totals']['o18'], $d['Увоз — данок платен на Царина']['totals']['d18']]);
        foreach (['json', 'html', 'xlsx', 'pdf'] as $f) {
            $this->as($this->u, $this->f)->get("/api/v1/izvestai/kuf?from=2027-01-01&to=2027-01-31&format=$f")->assertOk();
        }
    }
}
