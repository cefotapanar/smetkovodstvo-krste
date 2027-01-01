<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankStatementFile;
use App\Models\ErpConnection;
use App\Models\ErpRecord;
use App\Models\Partner;
use App\Moduli\Krste;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Изводите од Крсте: износите од оригиналот на банката, од таму само чија е ставката. */
class KrsteIzvodTest extends TestCase
{
    use RefreshDatabase;

    private const MT = "{1:F01NLB}{2:O940}{4:\r\n:20:1\r\n:25:210064531010119\r\n:28C:005\r\n:60F:C260504MKD10000,00\r\n"
        .":61:2605040504C3000,00NMSC210000000000111//R1\r\n:86:/ORDP/210000000000111/BNAME/Купувач ДОО/PRPD/Уплата по фактури/CODE/220\r\n"
        .":61:2605040504C980,00NMSC210000000000999//R2\r\n:86:/ORDP/210000000000999/BNAME/НЛБ Банка/PRPD/Промет на ПОС терминали/CODE/220\r\n"
        .":61:2605040504D120,00NMSC210000000000999//R3\r\n:86:/BENM/210000000000999/BNAME/НЛБ Банка/PRPD/Провизија/CODE/666\r\n"
        .":61:2605040504D500,00NMSC210000000000555//R4\r\n:86:/BENM/210000000000555/BNAME/Непознат/PRPD/нешто/CODE/220\r\n"
        .":62F:C260504MKD13360,00\r\n-}\r\n";

    private $f;

    private $u;

    private array $linii = [];

    private string $fajl = self::MT;

    private ?string $sha = null;

    private bool $nemaFajl = false;

    /** Состојбата во Крсте кога изводот оди со „Книжи“: null = ЕРП-от уште нема ланец, '' = не е означен. */
    private ?string $lanec = null;

    private bool $proben = true;

    private array $povici = [];

    protected function setUp(): void
    {
        parent::setUp();
        [$this->f, $this->u] = $this->ledgerFirm();
        BankAccount::create(['firm_id' => $this->f->id, 'name' => 'НЛБ', 'number' => '210064531010119', 'currency' => 'MKD', 'account_id' => $this->acc($this->f, '100')]);
        ErpConnection::create(['firm_id' => $this->f->id, 'url' => 'https://erp.proba', 'token' => 'sk_tocen']);
        $kupuvac = ['id' => 71, 'name' => 'Купувач ДОО', 'tax_id' => '4030000000071', 'country' => 'MK'];
        $this->linii = [
            ['n' => 0, 'in' => 3000, 'out' => 0, 'partner' => $kupuvac, 'purpose' => null, 'documents' => [['kind' => 'sales_invoice', 'id' => 1, 'number' => 'ИФ-1', 'amount' => 1180], ['kind' => 'sales_invoice', 'id' => 2, 'number' => 'ИФ-2', 'amount' => 1000]]],
            ['n' => 1, 'in' => 980, 'out' => 0, 'partner' => null, 'purpose' => 'card_payout', 'fee' => 20, 'days' => [['date' => '2026-05-03', 'amount' => 1000]], 'documents' => []],
            ['n' => 2, 'in' => 0, 'out' => 120, 'partner' => null, 'purpose' => 'bank_fee', 'documents' => []],
            ['n' => null, 'in' => 0, 'out' => 500, 'partner' => null, 'purpose' => null, 'documents' => []],
        ];
        Http::fake(function (Request $r) use ($kupuvac) {
            $pat = parse_url($r->url(), PHP_URL_PATH);

            if ($this->lanec !== null && preg_match('~/bank-statements/(take|book)$~', $pat, $m)) {
                return $this->naLanec($m[1], $r);
            }
            if ($this->lanec === '' && str_ends_with($pat, '/bank-statements')) {
                return Http::response(['data' => [], 'next' => null, 'trial' => $this->proben]);
            }

            return match (true) {
                str_ends_with($pat, '/bank-statements/9/file') => $this->nemaFajl ? Http::response('', 404) : Http::response($this->fajl),
                str_ends_with($pat, '/bank-statements') => Http::response(($this->lanec !== null ? ['trial' => $this->proben] : []) + ['next' => null, 'data' => [($this->lanec !== null ? ['state' => $this->kajKrste(), 'hash' => $this->otisok()] : []) + ['id' => 9, 'number' => '5', 'date' => '2026-05-04', 'account' => '210064531010119', 'currency' => 'MKD', 'opening' => 1, 'closing' => 2,
                    'file' => $this->nemaFajl ? null : ['name' => 'DpsStatement.txt', 'sha256' => $this->sha ?? hash('sha256', $this->fajl), 'size' => 1], 'lines' => $this->linii]]]),
                str_ends_with($pat, '/customers') => Http::response(['next' => null, 'data' => [$kupuvac + ['used' => true, 'city' => 'Скопје']]]),
                str_ends_with($pat, '/items') => Http::response(['data' => [], 'next' => null]),
                default => Http::response(['message' => 'нема'], 404),
            };
        });
    }

    /** Како `hash` во договорот: чија е ставката, без врските со фактури. */
    private function otisok(): string
    {
        return md5(json_encode(array_map(fn ($l) => [$l['n'], $l['partner']['id'] ?? null, $l['purpose'], $l['fee'] ?? null], $this->linii)));
    }

    /** Крсте кај себе ја има само ознаката (`lanec`); до каде е, чита од погледот. */
    private function kajKrste(): string
    {
        $s = \DB::table('krste_sostojbi')->where(['firm_tax_id' => $this->f->tax_id, 'kind' => 'bank_statement', 'external_id' => 9])->value('state');

        return match ($s) {
            null       => $this->lanec,
            'reversed' => $this->proben ? 'taken' : 'booked',
            default    => $s,
        };
    }

    private function naLanec(string $sto, Request $r)
    {
        $this->povici[] = $sto;
        $ok = $this->lanec !== '' && $r['documents'][0]['hash'] === $this->otisok();

        return Http::response(['data' => [['id' => 9, 'ok' => $ok, 'message' => $ok ? null : 'Крсте одби.']]]);
    }

    private function api(string $m, string $p, array $d = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->u, $this->f)->json($m, "/api/v1/$p", $d);
    }

    private function uvezi(string $st = 'new'): \Illuminate\Testing\TestResponse
    {
        $this->api('POST', 'krste/refresh')->assertOk();

        return $this->api('POST', 'krste/bank_statement/import', ['status' => $st])->assertOk();
    }

    private function konta(BankStatement $s): array
    {
        return $s->rows()->with('account')->get()->map(fn ($r) => [$r->account?->code, $r->direction, (float) $r->amount, $r->doc_number, $r->netted])->all();
    }

    public function test_prezema_rasporeduva_i_knizi(): void
    {
        $o = $this->uvezi()->assertJsonPath('imported', 1)->assertJsonPath('errors', [])->assertJsonPath('remaining', 0);
        $s = BankStatement::firstOrFail();
        $this->assertSame([
            ['120', 'in', 1180.0, 'ИФ-1', false], ['120', 'in', 1000.0, 'ИФ-2', false], ['120', 'in', 820.0, null, false],
            ['108', 'in', 980.0, null, false], ['108', 'in', 20.0, null, true], ['446', 'out', 20.0, null, true],
            ['446', 'out', 120.0, null, false], [null, 'out', 500.0, null, false],
        ], $this->konta($s));
        $this->assertSame(['erp', 10000.0, 13360.0], [$s->source, (float) $s->opening, (float) $s->closing]);     // од банката, не од Крсте
        $this->assertSame('Скопје', Partner::where('erp_customer_id', 71)->value('city'));                           // со сите податоци
        $this->assertSame(self::MT, $s->original->bajti());
        $z = $this->api('GET', "r/bank-statements/{$s->id}")->assertJsonPath('data.original.name', 'DpsStatement.txt')->json('data');
        $this->assertEquals([3980, 620, 0, 1], [$z['in'], $z['out'], $z['difference'], $z['unassigned']]);
        $this->assertSame(self::MT, $this->as($this->u, $this->f)->get("/api/v1/bank-statements/{$s->id}/original")->assertOk()->getContent());

        // Фактурата се книжи ДУРИ СЕГА — врската се наоѓа по бројот при книжењето на изводот.
        $p = Partner::where('erp_customer_id', 71)->value('id');
        $this->api('POST', 'journal', ['journal_type_id' => $this->type($this->f, 'РН'), 'date' => '2026-05-01', 'post' => true, 'lines' => [
            ['account_id' => $this->acc($this->f, '120'), 'partner_id' => $p, 'debit' => 1180, 'credit' => 0, 'doc_number' => 'ИФ-1'],
            ['account_id' => $this->acc($this->f, '741'), 'debit' => 0, 'credit' => 1180]]])->assertSuccessful();
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertStatus(422);            // една ставка уште нема конто
        $s->rows()->whereNull('account_id')->update(['account_id' => $this->acc($this->f, '449')]);
        $this->api('POST', 'r/bank-statements/-/post', ['ids' => [$s->id]])->assertOk()->assertJsonPath('posted', 1);
        $e = $s->fresh()->entry->load('lines.account');
        $zbir = fn (string $k) => [(float) $e->lines->where('account.code', $k)->sum('debit'), (float) $e->lines->where('account.code', $k)->sum('credit')];
        $this->assertSame([3980.0, 620.0], $zbir('100'));         // прометот како кај банката, без задржаната провизија
        $this->assertSame([0.0, 1000.0], $zbir('108'));           // побарувањето од картички затворено цело
        $this->assertSame([140.0, 0.0], $zbir('446'));
        $ost = collect($this->api('GET', "lookup/open-items?partner_id=$p&account_id=".$this->acc($this->f, '120'))->json('data'));
        $this->assertNull($ost->firstWhere('remaining', 1180));  // ИФ-1 е затворена

        // Печатот: редовите се како кај банката.
        $this->as($this->u, $this->f)->get("/api/v1/izvestai/izvodi?ids={$s->id}&format=html")->assertOk()->assertSee('Претходна состојба: 10.000,00')->assertSee('108, 446')->assertSee('3.000,00')->assertDontSee('1.180,00');
        $this->assertCount(4, $this->api('GET', "izvestai/izvod?id={$s->id}")->json('data.sections.0.rows') ?? $this->api('GET', "izvestai/izvod?id={$s->id}")->json('sections.0.rows') ?? []);
    }

    public function test_podocnezhna_izmena_vo_krste_ne_gazi(): void
    {
        $this->uvezi();
        $s = BankStatement::firstOrFail();
        $s->rows()->where('doc_number', 'ИФ-1')->update(['account_id' => $this->acc($this->f, '449'), 'purpose' => 'мое']);

        // Нераспределената ставка таму доби клиент → се нуди, и се дополнува само таа.
        $this->linii[3] = ['n' => 3, 'in' => 0, 'out' => 500, 'partner' => ['id' => 71, 'name' => 'Купувач ДОО'], 'purpose' => null, 'documents' => [['kind' => 'purchase_invoice', 'id' => 5, 'number' => '88/26', 'amount' => 500]]];
        $this->uvezi('changed')->assertJsonPath('imported', 1);
        $k = $this->konta($s->fresh());
        $this->assertCount(8, $k);
        $this->assertSame(['449', 'in', 1180.0, 'ИФ-1', false], $k[0]);
        $this->assertSame(['220', 'out', 500.0, '88/26', false], $k[7]);

        // Сè е распределено: натамошни измени таму не се ни нудат.
        $this->linii[0]['documents'] = [];
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->assertSame(0, ErpRecord::ofFirm($this->f)->where('kind', 'bank_statement')->voSostojba('changed')->count());
        $this->assertSame(1, BankStatement::count());
    }

    public function test_vekje_vnesen_se_dopolnuva_a_ne_se_udvojuva(): void
    {
        $this->api('POST', 'r/bank-statements/-/import', ['content' => base64_encode(self::MT), 'name' => 'moj.txt'])->assertOk()->assertJsonCount(1, 'created');
        $s = BankStatement::firstOrFail();
        $this->assertSame([self::MT, 'moj.txt'], [$s->original->bajti(), $s->original->name]);
        $this->assertSame(['108', 'in', 980.0, null, false], $this->konta($s)[1]);        // веќе распределена → останува
        $this->uvezi()->assertJsonPath('imported', 1);
        $this->assertSame([1, 1], [BankStatement::count(), BankStatementFile::count()]);
        $this->assertSame('ИФ-1', $this->konta($s)[0][3]);
        $this->assertSame($s->id, ErpRecord::where('kind', 'bank_statement')->value('local_id'));

        // Избришан кај нас → пак се нуди, и по освежување, и се презема одново.
        $this->api('DELETE', "r/bank-statements/{$s->id}")->assertOk();
        $broj = fn ($st) => ErpRecord::ofFirm($this->f)->voSostojba($st)->where('kind', 'bank_statement')->count();
        $this->assertSame([0, 1, 0], [BankStatementFile::count(), $broj('new'), $broj('skipped')]);
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->assertSame([1, 0], [$broj('new'), $broj('skipped')]);
        $this->uvezi()->assertJsonPath('imported', 1);
        $this->assertSame([1, 1, 0], [BankStatement::count(), BankStatementFile::count(), $broj('new')]);

        // Извод не се прескокнува; прескокнат од порано пак се нуди.
        $this->api('DELETE', 'r/bank-statements/'.BankStatement::value('id'))->assertOk();
        $this->api('POST', 'krste/bank_statement/skip', ['ids' => [ErpRecord::where('kind', 'bank_statement')->value('id')], 'skip' => true])->assertStatus(422);
        ErpRecord::where('kind', 'bank_statement')->update(['skipped_at' => now()]);
        $this->assertSame([1, 0], [$broj('new'), $broj('skipped')]);
        $this->uvezi()->assertJsonPath('imported', 1);
        $this->assertNull(ErpRecord::where('kind', 'bank_statement')->value('skipped_at'));
    }

    public function test_lanec_kako_kaj_fakturite(): void
    {
        $this->linii[3] = ['n' => 3, 'in' => 0, 'out' => 500, 'partner' => ['id' => 71, 'name' => 'Купувач ДОО'], 'purpose' => null, 'documents' => []];
        $this->lanec = '';
        $this->uvezi()->assertJsonPath('imported', 0);          // без „Книжи“ таму не се нуди
        $this->lanec = 'ready';
        $this->uvezi()->assertJsonPath('imported', 1);
        $this->assertSame('taken', $this->kajKrste());
        $s = BankStatement::sole();

        // Врзана уплата со фактура по преземањето: се нуди, ја менува само таа ставка, а книжењето не чека на неа.
        $this->linii[3]['documents'] = [['kind' => 'purchase_invoice', 'id' => 5, 'number' => '88/26', 'amount' => 500]];
        $s->rows()->where('doc_number', 'ИФ-1')->update(['account_id' => $this->acc($this->f, '449')]);
        $this->uvezi('changed')->assertJsonPath('imported', 1);
        $k = $this->konta($s->fresh());
        $this->assertSame([['449', 'in', 1180.0, 'ИФ-1', false], ['220', 'out', 500.0, '88/26', false], 8], [$k[0], $k[7], count($k)]);

        // Сменета содржина таму, а тука уште старата → Крсте одбива и ништо не се книжи.
        $this->linii[2]['purpose'] = null;
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertStatus(409);
        $this->assertSame('new', $s->fresh()->status);
        $this->linii[2]['purpose'] = 'bank_fee';

        $this->api('POST', 'r/bank-statements/-/post', ['ids' => [$s->id]])->assertJsonPath('posted', 1);
        $this->assertSame('booked', $this->kajKrste());

        // Прокнижен: нова врска таму не го прави „сменет“, а пробното „Раскнижи“ го отклучува.
        $this->linii[0]['documents'] = [];
        $this->api('POST', 'krste/refresh', ['documents' => true])->assertOk();
        $this->assertSame(0, ErpRecord::ofFirm($this->f)->where('kind', 'bank_statement')->voSostojba('changed')->count());
        $this->api('POST', "journal/{$s->fresh()->journal_entry_id}/storno", ['description' => 'x'])->assertSuccessful();
        $this->assertSame(['taken', 'new'], [$this->kajKrste(), $s->fresh()->status]);

        // Назад во Крсте: и прокнижен, во еден чекор; тука го нема, а пак се нуди.
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertOk();
        $this->api('POST', "r/bank-statements/{$s->id}/return")->assertOk();
        $this->assertSame(['ready', 0], [$this->kajKrste(), BankStatement::count()]);
        $this->uvezi()->assertJsonPath('imported', 1);

        // Во живо: прокнижениот не се враќа.
        $s = BankStatement::sole();
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertOk();
        $this->proben = false;
        $this->api('POST', "r/bank-statements/{$s->id}/return")->assertStatus(409);
        $this->assertSame(['booked', 'posted'], [$this->kajKrste(), $s->fresh()->status]);
    }

    public function test_nesredeniot_ne_odi_ni_do_krste(): void
    {
        $this->lanec = 'ready';
        $this->uvezi()->assertJsonPath('imported', 1);
        $s = BankStatement::sole();
        $this->povici = [];
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertStatus(422);
        $this->assertSame([], $this->povici);
        // Откликнат во Крсте → не се книжи, иако тука е средосан.
        $s->rows()->whereNull('account_id')->update(['account_id' => $this->acc($this->f, '449')]);
        $this->lanec = '';
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertStatus(409);
        $this->assertSame('new', $s->fresh()->status);
    }

    /** ЕРП-от ја добива состојбата подоцна: веќе преземените не се удвојуваат и се книжат по „Книжи“ таму. */
    public function test_premin_od_bez_lanec(): void
    {
        $this->linii[3]['partner'] = ['id' => 71, 'name' => 'Купувач ДОО'];
        $this->linii[3]['n'] = 3;
        $this->uvezi()->assertJsonPath('imported', 1);
        $s = BankStatement::sole();
        $this->lanec = '';
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertStatus(409);
        $this->lanec = 'ready';
        $this->api('POST', 'krste/refresh', ['documents' => true])->assertOk();
        $this->api('POST', "r/bank-statements/{$s->id}/post")->assertOk();
        $this->assertSame(['booked', 1], [$this->kajKrste(), BankStatement::count()]);
    }

    public function test_nepoznata_denarska_smetka_se_dodava_sama(): void
    {
        BankAccount::query()->delete();
        $this->api('POST', 'krste/refresh')->assertOk();
        $this->assertStringContainsString('ќе се додаде сама', $this->api('GET', 'krste/bank_statement')->json('data.0.note'));
        $this->uvezi()->assertJsonPath('imported', 1)->assertJsonPath('errors', []);
        $ba = BankAccount::with('account')->sole();
        $this->assertSame(['210064531010119', 'MKD', '100', 'НЛБ Банка — денарска', $this->f->id], [$ba->number, $ba->currency, $ba->account->code, $ba->name, $ba->firm_id]);
        $this->assertSame($ba->id, BankStatement::sole()->bank_account_id);
    }

    public function test_nelogichna_provizija_od_kartichki_cheka_proverka(): void
    {
        $this->linii[1]['fee'] = 878;       // исплатата е врзана за погрешен ден
        $this->uvezi();
        $s = BankStatement::firstOrFail();
        $this->assertSame([null, 'in', 980.0, null, false], $this->konta($s)[3]);
        $this->assertCount(6, $this->konta($s));

        $this->linii[1]['fee'] = 20;        // поправено во Крсте → само се дополнува
        $this->uvezi('changed')->assertJsonPath('imported', 1);
        $this->assertSame([['108', 'in', 980.0, null, false], ['108', 'in', 20.0, null, true], ['446', 'out', 20.0, null, true]], array_slice($this->konta($s->fresh()), 3, 3));
    }

    public function test_bez_original_ili_skrshen_ne_vleguva(): void
    {
        $this->sha = str_repeat('0', 64);
        $this->assertStringContainsString('не стигна цела', $this->uvezi()->json('errors.0.message'));
        $this->sha = null;
        $this->nemaFajl = true;
        $this->assertStringContainsString('прикачи го', $this->uvezi()->json('errors.0.message'));
        $this->assertStringContainsString('оригиналот', $this->api('GET', 'krste/bank_statement')->json('data.0.note'));
        $this->assertSame(0, BankStatement::count());
    }

    public function test_dozvola_i_spareni_stavki(): void
    {
        $samo = $this->makeUser();
        $this->grant($samo, $this->f, ['partners', 'inbox']);
        $this->as($samo, $this->f)->getJson('/api/v1/krste/bank_statement')->assertForbidden();
        $this->as($samo, $this->f)->getJson('/api/v1/bank-statements/1/original')->assertForbidden();

        $kod = fn (string $ime, string $sh) => \App\Models\Account::find(\App\Moduli\Banka::predlog($this->f, ['direction' => 'out', 'amount' => 5, 'cp_name' => $ime, 'code' => $sh])['account_id'])?->code;
        $this->assertSame(['240', '2340', '2341', '2342', '2343', null], [$kod('ИВАН', '101'), $kod('Penziski', '843'), $kod('Zdravstvo', 'SALA'), $kod('0.5% dodatno', '843'), $kod('Vrabotuvanje', '843'), $kod('Danok', '840')]);

        $k = fn (string $n, float $c, bool $netted = false) => ['direction' => $n, 'amount' => $c, 'account_id' => $this->acc($this->f, '108'), 'netted' => $netted];
        $telo = ['bank_account_id' => BankAccount::value('id'), 'number' => '6', 'date' => '2026-05-05', 'opening' => 0, 'closing' => 100];
        $this->api('POST', 'r/bank-statements', $telo + ['rows' => [$k('in', 100), $k('in', 5, true)]])->assertStatus(422);
        $this->api('POST', 'r/bank-statements', $telo + ['rows' => [$k('in', 100), $k('in', 5, true), $k('out', 5, true)]])->assertSuccessful();
        // Windows-1251 од банката: се чита, а се чува непроменето.
        $cp = iconv('UTF-8', 'CP1251', self::MT);
        $this->api('POST', 'r/bank-statements/-/import', ['content' => base64_encode($cp)])->assertJsonCount(1, 'created');
        $s = BankStatement::where('number', '5')->first();
        $this->assertSame([$cp, 'Купувач ДОО'], [$s->original->bajti(), $s->rows->first()->cp_name]);
    }
}
