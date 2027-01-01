<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\ErpConnection;
use App\Models\ErpRecord;
use App\Models\Item;
use App\Models\Partner;
use App\Models\PartnerAccount;
use App\Moduli\Krste;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Преземање клиенти и артикли од „Управник КРСТЕ“. */
class KrsteTest extends TestCase
{
    use RefreshDatabase;

    private array $klienti = [];

    private array $artikli = [];

    private string $edb = '';

    /** @var array<int, array> документите што „Крсте“ ги држи означени (KONEKTOR.md) */
    private array $dok = [];

    private bool $imaDokumenti = true;

    private bool $smeeVrati = true;

    private bool $padnat = false;

    private array $povici = [];

    private ?\Closure $priBook = null;

    private ?string $videno = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            if ($this->padnat) {
                throw new ConnectionException('нема врска');
            }
            if (($r->header(Krste::ZAGLAVIE)[0] ?? '') !== 'sk_tocen') {
                return Http::response(['message' => 'не'], 401);
            }
            $pat = parse_url($r->url(), PHP_URL_PATH);
            if (str_ends_with($pat, '/smetkovodstvo')) {
                return Http::response(['firm' => ['name' => 'Фирма', 'tax_id' => $this->edb], 'version' => '1']);
            }
            if (str_ends_with($pat, '/bank-statements')) {
                return Http::response(['message' => 'нема'], 404);
            }
            if (str_contains($pat, '/documents/')) {
                return $this->imaDokumenti && str_contains($pat, '/sales_invoice') ? $this->erpDokumenti($pat, $r) : Http::response(['message' => 'нема'], 404);
            }
            // По два во страна — за да се помине низ `next`.
            $site = array_values(array_filter(str_ends_with($pat, '/items') ? $this->artikli : $this->klienti, fn ($x) => $x['id'] > (int) $r['after']));

            return Http::response(['data' => array_slice($site, 0, 2), 'next' => count($site) > 2 ? $site[1]['id'] : null]);
        });
    }

    /** Крсте состојбата не ја памети: ја чита од погледот, и сторнираниот го отклучува само во пробниот период. @return array<int, string> */
    private function kajKrste(): array
    {
        $nashi = DB::table('krste_sostojbi')->where(['firm_tax_id' => $this->edb, 'kind' => 'sales_invoice'])->pluck('state', 'external_id');

        return array_map(fn ($d) => match ($nashi[$d['id']] ?? null) {
            null       => 'ready',
            'reversed' => $this->smeeVrati ? 'taken' : 'booked',
            'booking'  => 'taken',
            default    => $nashi[$d['id']],
        }, $this->dok);
    }

    /** ЕРП-от според договорот: одговара само дали содржината е иста. */
    private function erpDokumenti(string $pat, Request $r)
    {
        $this->povici[] = basename($pat);
        if (str_ends_with($pat, '/take') || str_ends_with($pat, '/book')) {
            str_ends_with($pat, '/book') && $this->priBook && ($this->priBook)();

            return Http::response(['data' => array_map(function ($x) {
                $ok = isset($this->dok[$x['id']]) && $this->dok[$x['id']]['hash'] === $x['hash'];

                return ['id' => $x['id'], 'ok' => $ok, 'message' => $ok ? null : 'Фактурата е сменета во Крсте.'];
            }, $r['documents'])]);
        }
        $site = array_values(array_filter(array_map(fn ($d, $s) => $d + ['state' => $s], $this->dok, $this->kajKrste()), fn ($x) => $x['id'] > (int) $r['after']));

        return Http::response(['data' => array_slice($site, 0, 2), 'next' => count($site) > 2 ? $site[1]['id'] : null, 'trial' => $this->smeeVrati]);
    }

    private function f(int $id, array $x = []): void
    {
        $d = $x + ['id' => $id, 'kind' => 'sales_invoice', 'number' => "ИФ-2027-000$id", 'date' => '2027-01-14', 'tax_date' => '2027-01-14', 'due_date' => '2027-02-13',
            'partner' => ['id' => 1, 'name' => 'Клиент 1', 'tax_id' => null, 'country' => 'MK', 'is_foreign' => false], 'currency' => 'MKD', 'rate' => 1, 'total' => 1180,
            'rows' => [['code' => 'goods', 'base' => 1000, 'vat' => 180, 'tax_code' => 'И18']]];
        $this->dok[$id] = $d + ['hash' => md5(json_encode($d))];
    }

    private function k(int $id, array $x = []): array
    {
        return $x + ['id' => $id, 'code' => (string) $id, 'name' => "Клиент $id", 'full_name' => null, 'tax_id' => null, 'address' => null, 'city' => 'Скопје', 'country' => 'MK', 'is_foreign' => false,
            'is_person' => false, 'phone' => null, 'email' => null, 'contact' => null, 'account_no' => null, 'used' => true];
    }

    private function a(int $id, array $x = []): array
    {
        return $x + ['id' => $id, 'code' => sprintf('%05d', $id), 'name' => "Артикл $id", 'unit' => 'КОМ', 'vat_rate' => 18, 'kind' => 'goods', 'category' => null, 'barcode' => null, 'is_active' => true, 'used' => true];
    }

    private function povrzana(): array
    {
        [$f, $u] = $this->ledgerFirm();
        $this->edb = $f->tax_id;
        Krste::povrzi($f, 'https://unimer.krste.mk/', 'sk_tocen');

        return [$f, $u];
    }

    /** „Почни од почеток“: книгите празни, подесувањата тука, а во Крсте ништо не останува заклучено. */
    public function test_pochni_od_pochetok(): void
    {
        [$f, $u] = $this->povrzana();
        [$drugaF, $drugU] = $this->ledgerFirm();
        $this->entry($drugaF, $drugU, [['100', 5, 0], ['900', 0, 5]])->assertCreated();
        $this->klienti = [$this->k(1)];
        $this->f(1);
        $this->f(2);
        $api = fn ($m, $p, $d = []) => $this->as($u, $f)->json($m, "/api/v1/$p", $d);
        $api('POST', 'krste/refresh')->assertOk();
        $api('POST', 'krste/sales_invoice/import', ['status' => 'new'])->assertJsonPath('imported', 2);
        $d = \App\Models\Document::ofFirm($f)->orderBy('id')->get();
        $api('POST', "r/inbox/{$d[0]->id}/post")->assertOk();
        $this->assertSame(['booked', 'taken'], array_values($this->kajKrste()));
        $konta = \DB::table('accounts')->where('firm_id', $f->id)->count();

        $broj = fn ($t) => \DB::table($t)->where('firm_id', $f->id)->count();
        $api('POST', 'start-over', ['word' => 'ИЗБРИШИ'])->assertForbidden();        // само главен администратор
        $u->forceFill(['is_super' => true])->save();
        $drugU->forceFill(['is_super' => true])->save();
        $api('POST', 'start-over', ['word' => 'да'])->assertStatus(422);
        $this->padnat = true;
        $api('POST', 'start-over', ['word' => 'ИЗБРИШИ'])->assertStatus(422);
        $this->padnat = false;
        $this->smeeVrati = false;       // пробниот период заврши во меѓувреме
        $api('POST', 'start-over', ['word' => 'ИЗБРИШИ'])->assertStatus(409);
        $this->assertSame([2, 1], [$broj('documents'), $broj('journal_entries')]);
        $this->assertTrue(\App\Support\LedgerGuard::isInstalled());

        $this->smeeVrati = true;
        $api('GET', 'start-over')->assertOk()->assertJsonFragment(['label' => 'фактури и документи', 'count' => 2]);
        $api('POST', 'start-over', ['word' => 'ИЗБРИШИ'])->assertOk()->assertJsonPath('guard', true);
        foreach (['documents', 'journal_entries', 'partners', 'items', 'erp_records', 'journal_counters'] as $t) {
            $this->assertSame(0, $broj($t), $t);
        }
        $this->assertSame(['ready', 'ready'], array_values($this->kajKrste()));
        $this->assertSame($konta, \DB::table('accounts')->where('firm_id', $f->id)->count());
        $this->assertSame(1, \DB::table('journal_entries')->where('firm_id', $drugaF->id)->count());

        // Од почеток: пак се нуди, се презема и се книжи со број 1.
        $api('POST', 'krste/refresh')->assertOk();
        $api('POST', 'krste/sales_invoice/import', ['status' => 'new'])->assertJsonPath('imported', 2);
        $api('POST', 'r/inbox/'.\App\Models\Document::ofFirm($f)->min('id').'/post')->assertOk();
        $this->assertSame([1, 1], [$broj('journal_entries'), (int) \DB::table('journal_entries')->where('firm_id', $f->id)->value('chain_seq')]);
        $this->smeeVrati = true;
        $this->as($drugU, $drugaF)->postJson('/api/v1/start-over', ['word' => 'ИЗБРИШИ'])->assertStatus(409);     // без врска со Крсте
    }

    private function broevi(array $o): array
    {
        return array_map(fn ($k) => array_intersect_key($k, ErpRecord::SOSTOJBI), array_column($o['kinds'], null, 'key'));
    }

    public function test_storno_faktura_se_knizi_so_minus_i_se_zatvora_so_originalot(): void
    {
        foreach ([[1, 2], [2, 1]] as $i => $red) {
            [$f, $u] = $this->povrzana();
            $this->f(1);
            $minus = ['total' => -1180, 'date' => '2027-02-03', 'tax_date' => '2027-02-03', 'due_date' => '2027-02-03', 'description' => 'Сторно на ИФ-2027-0001',
                'rows' => [['code' => 'goods', 'base' => -1000, 'vat' => -180, 'tax_code' => 'И18']]];
            $this->f(2, $minus);
            Krste::osvezi($f, true);
            Krste::uvezi($f, 'sales_invoice', 'new', null, $u);
            $dok = fn (int $id) => Document::where('firm_id', $f->id)->where('external_id', (string) $id)->first();
            foreach ($red as $id) {
                \App\Moduli\Dokumenti::post($dok($id), $u);
            }
            $s = $dok(2)->entry->load('lines.account', 'vat');
            $this->assertStringStartsWith('Сторно на излезна фактура ИФ-2027-0002', $s->description);
            $kupuvac = $s->lines->first(fn ($l) => $l->partner_id !== null);
            $this->assertStringStartsWith('120', $kupuvac->account->code);
            $this->assertEquals([-1180, 0], [(float) $kupuvac->debit, (float) $kupuvac->credit]);
            $this->assertEquals([-1000, -180, '2027-02-03'], [(float) $s->vat[0]->base, (float) $s->vat[0]->vat, substr((string) $s->vat[0]->tax_date, 0, 10)]);
            $this->assertCount(0, \App\Moduli\Naplata::otvoreni($f, 'receivable'), "редослед $i");
            $this->assertSame([], \App\Moduli\Naplata::kamata($f, $dok(1)->partner_id, '2027-01-01', '2027-12-31')['rows']);
            // Раскнижено сторно: фактурата е пак отворена.
            app(\App\Actions\Journal\StornoEntry::class)->run($dok(2)->entry, $u);
            $this->assertSame([118000], array_column(\App\Moduli\Naplata::otvoreni($f, 'receivable'), 'ostatok'));
            $this->dok = [];
        }
    }

    public function test_povrzuvanjeto_samo_administrator_so_tocen_kluc_i_ista_firma(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $s = $this->makeSuper();
        $this->edb = $f->tax_id;
        $telo = ['url' => 'https://unimer.krste.mk', 'token' => 'sk_tocen'];
        $this->as($u, $f)->putJson('/api/v1/krste/connection', $telo)->assertStatus(403);
        $this->as($s, $f)->putJson('/api/v1/krste/connection', ['token' => 'sk_pogreshen'] + $telo)->assertStatus(422);
        foreach (['http://unimer.krste.mk', 'https://a:b@unimer.krste.mk', 'https://unimer.krste.mk/api?x=1', 'file:///etc/passwd', 'unimer.krste.mk'] as $losha) {
            $this->as($s, $f)->putJson('/api/v1/krste/connection', ['url' => $losha] + $telo)->assertStatus(422);
        }
        $this->edb = '4000000000000';
        $this->as($s, $f)->putJson('/api/v1/krste/connection', $telo)->assertStatus(422);
        $this->assertSame(0, ErpConnection::count());

        $this->edb = $f->tax_id;
        $r = $this->as($s, $f)->putJson('/api/v1/krste/connection', $telo)->assertOk()->assertJsonPath('connected', true);
        $this->assertStringNotContainsString('sk_tocen', $r->getContent());
        $this->assertStringNotContainsString('sk_tocen', (string) DB::table('erp_connections')->value('token'));
        // Празен клуч го остава стариот — но само за истата адреса.
        $this->as($s, $f)->putJson('/api/v1/krste/connection', ['url' => 'https://unimer.krste.mk'])->assertOk();
        $this->as($s, $f)->putJson('/api/v1/krste/connection', ['url' => 'https://drug.example'])->assertStatus(422);
        $this->as($s, $f)->deleteJson('/api/v1/krste/connection')->assertOk()->assertJsonPath('connected', false);
    }

    public function test_novi_se_prezemaat_ednash_a_podocna_samo_noviot(): void
    {
        [$f, $u] = $this->povrzana();
        $this->klienti = [$this->k(1, ['tax_id' => 'MK4017012518751', 'full_name' => 'Друштво 1', 'account_no' => 'MK07 2100 6933 8400 173']), $this->k(2, ['is_person' => true]), $this->k(3), $this->k(4, ['used' => false]), $this->k(5, ['country' => null, 'is_foreign' => true])];
        $this->artikli = [$this->a(1), $this->a(2, ['kind' => 'service', 'vat_rate' => 5]), $this->a(3, ['used' => false])];

        $b = $this->broevi($this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertOk()->json());
        $this->assertSame(['new' => 4, 'changed' => 0, 'rest' => 1, 'skipped' => 0, 'imported' => 0], $b['customer']);
        $this->assertSame(2, $b['item']['new']);
        $this->assertSame(0, Partner::count(), 'освежувањето само нуди');
        $this->assertSame(4, $this->as($u, $f)->getJson('/api/v1/home')->assertOk()->json('krste.kinds.0.new'));

        $this->as($u, $f)->postJson('/api/v1/krste/customer/import', ['status' => 'new'])->assertOk()->assertJsonPath('imported', 4);
        $this->as($u, $f)->postJson('/api/v1/krste/customer/import', ['status' => 'new'])->assertOk()->assertJsonPath('imported', 0);
        $this->as($u, $f)->postJson('/api/v1/krste/item/import', ['status' => 'new'])->assertOk()->assertJsonPath('imported', 2);
        $p = Partner::where('erp_customer_id', 1)->sole();
        $this->assertSame(['4017012518751', 'Друштво 1', 'MK'], [$p->tax_id, $p->full_name, $p->country]);
        $this->assertSame('210069338400173', PartnerAccount::where('partner_id', $p->id)->value('number'));
        $this->assertTrue(Partner::where('erp_customer_id', 2)->sole()->is_person);
        $this->assertSame('XX', Partner::where('erp_customer_id', 5)->sole()->country, 'странски без земја не смее да е домашен');
        $this->assertSame(['service', 5.0], [Item::where('erp_item_id', 2)->value('kind'), (float) Item::where('erp_item_id', 2)->value('vat_rate')]);

        // Нов во Крсте, уште без документ → се нуди; стариот без документ не.
        $this->klienti[] = $this->k(6, ['used' => false]);
        $b = $this->broevi($this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertOk()->json());
        $this->assertSame(['new' => 1, 'changed' => 0, 'rest' => 1, 'skipped' => 0, 'imported' => 4], $b['customer']);
        // Стариот доби прва фактура → нов, но преземените не станале „сменети“.
        $this->klienti[3]['used'] = true;
        $b = $this->broevi($this->as($u, $f)->postJson('/api/v1/krste/refresh')->json());
        $this->assertSame([2, 0, 0], [$b['customer']['new'], $b['customer']['rest'], $b['customer']['changed']]);
    }

    public function test_izmena_go_menuva_samo_toa_shto_se_smenilo_vo_krste(): void
    {
        [$f, $u] = $this->povrzana();
        $this->klienti = [$this->k(1, ['address' => 'Стара 1', 'tax_id' => '4017012518751'])];
        Krste::osvezi($f);
        Krste::uvezi($f, 'customer', 'new', null);
        Partner::first()->update(['city' => 'Битола', 'payment_days' => 30]);     // поправено кај нас

        $this->klienti[0]['address'] = 'Нова 2';
        Krste::osvezi($f);
        $r = $this->as($u, $f)->getJson('/api/v1/krste/customer?status=changed')->assertOk()->json('data');
        $this->assertSame(['сменето: адреса'], array_column($r, 'note'));
        $this->as($u, $f)->postJson('/api/v1/krste/customer/import', ['status' => 'changed'])->assertJsonPath('imported', 1);
        $p = Partner::sole();
        $this->assertSame(['Нова 2', 'Битола', 30], [$p->address, $p->city, (int) $p->payment_days]);
        $this->assertSame(0, ErpRecord::voSostojba('changed')->count());
    }

    public function test_izmenet_artikl_se_javuva_i_nishto_ne_se_menuva_samo(): void
    {
        [$f, $u] = $this->povrzana();
        $this->artikli = [$this->a(1), $this->a(2)];
        Krste::osvezi($f);
        Krste::uvezi($f, 'item', 'new', null);
        Krste::osvezi($f);
        $this->assertSame(0, ErpRecord::voSostojba('changed')->count());

        $this->artikli[0] = $this->a(1, ['name' => 'Преименуван', 'vat_rate' => 5]);
        $broj = fn () => collect($this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertOk()->json('kinds'))->firstWhere('key', 'item')['changed'];
        $this->assertSame(1, $broj());
        $this->assertSame('Артикл 1', Item::where('erp_item_id', 1)->value('name'));      // само се нуди
        $this->assertSame(['сменето: назив, ДДВ'], array_column($this->as($u, $f)->getJson('/api/v1/krste/item?status=changed')->assertOk()->json('data'), 'note'));
        $this->as($u, $f)->postJson('/api/v1/krste/item/import', ['status' => 'changed'])->assertJsonPath('imported', 1);
        $this->assertSame('Преименуван', Item::where('erp_item_id', 1)->value('name'));
        $this->assertSame(0, $broj());
    }

    public function test_ist_edb_ne_pravi_vtor_klient(): void
    {
        [$f, $u] = $this->povrzana();
        $nas = Partner::create(['firm_id' => $f->id, 'name' => 'Внесен рачно', 'tax_id' => '4023992101100', 'country' => 'MK']);
        $this->klienti = [$this->k(1, ['tax_id' => '4023992101100', 'address' => 'Радовиш']), $this->k(2, ['tax_id' => '4023992101100', 'phone' => '070'])];
        Krste::osvezi($f);
        $this->assertStringContainsString('Внесен рачно', $this->as($u, $f)->getJson('/api/v1/krste/customer')->json('data.0.note'));
        $this->assertSame(2, Krste::uvezi($f, 'customer', 'new', null)['imported']);
        $p = Partner::sole();
        $this->assertSame(['Внесен рачно', 'Радовиш', '070', 1], [$p->name, $p->address, $p->phone, $p->erp_customer_id]);
        // Документ на вториот од Крсте оди кај истиот наш клиент.
        $this->assertSame($nas->id, Krste::partner($f, 2)->id);
    }

    public function test_zafatena_shifra_se_kazuva_a_drugite_vleguvaat(): void
    {
        [$f, $u] = $this->povrzana();
        Item::create(['firm_id' => $f->id, 'code' => '00001', 'name' => 'Врзан', 'erp_item_id' => 99]);
        Item::create(['firm_id' => $f->id, 'code' => '00002', 'name' => 'Рачен', 'kind' => 'goods']);
        $this->artikli = [$this->a(1), $this->a(2, ['unit' => 'Kg']), $this->a(3)];
        Krste::osvezi($f);
        $o = $this->as($u, $f)->postJson('/api/v1/krste/item/import', ['status' => 'new'])->assertOk()->json();
        $this->assertSame([2, 'Артикл 1'], [$o['imported'], $o['errors'][0]['label']]);
        $this->assertSame(['Рачен', 'Kg', 2], array_values(Item::where('code', '00002')->sole()->only(['name', 'unit', 'erp_item_id'])));
        $this->assertSame(1, ErpRecord::voSostojba('new')->count());
    }

    public function test_preskoknat_i_izbrishan_ne_se_nudat_pak(): void
    {
        [$f, $u] = $this->povrzana();
        $this->klienti = [$this->k(1), $this->k(2)];
        Krste::osvezi($f);
        $id = ErpRecord::where('external_id', 1)->value('id');
        $this->as($u, $f)->postJson('/api/v1/krste/customer/skip', ['ids' => [$id], 'skip' => true])->assertOk();
        Krste::uvezi($f, 'customer', 'new', null);
        $this->assertSame([2], Partner::pluck('erp_customer_id')->all());
        $this->as($u, $f)->deleteJson('/api/v1/partners/'.Partner::value('id'))->assertOk();
        Krste::osvezi($f);
        $this->assertSame([0, 2], [ErpRecord::voSostojba('new')->count(), ErpRecord::voSostojba('skipped')->count()]);
        $this->as($u, $f)->postJson('/api/v1/krste/customer/import', ['status' => 'skipped', 'ids' => [$id]])->assertJsonPath('imported', 1);
    }

    public function test_padnato_krste_nishto_ne_brishe_i_kazuva_zoshto(): void
    {
        [$f, $u] = $this->povrzana();
        $this->klienti = [$this->k(1), $this->k(2), $this->k(3)];
        Krste::osvezi($f);
        $this->padnat = true;
        $this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertStatus(422);
        $this->as($u, $f)->getJson('/api/v1/krste')->assertOk()->assertJsonPath('kinds.0.new', 3)->assertJsonPath('last_error', 'Крсте не одговара. Пробај повторно подоцна.');
        $this->padnat = false;
        array_shift($this->klienti);      // избришан таму
        $this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertOk()->assertJsonPath('kinds.0.new', 2)->assertJsonPath('last_error', null);
    }

    public function test_dozvoli_i_druga_firma(): void
    {
        [$f] = $this->povrzana();
        $this->klienti = [$this->k(1)];
        Krste::osvezi($f);
        $g = $this->makeUser();
        $this->grant($g, $f, ['partners']);
        $this->as($g, $f)->getJson('/api/v1/krste/customer')->assertOk()->assertJsonCount(1, 'data');
        foreach (['refresh', 'customer/import', 'customer/skip'] as $x) {
            $this->as($g, $f)->postJson("/api/v1/krste/$x", ['status' => 'new'])->assertStatus(403);
        }
        $bez = $this->makeUser();
        $this->grant($bez, $f, ['journal']);
        $this->as($bez, $f)->getJson('/api/v1/krste')->assertStatus(403);
        $this->assertArrayNotHasKey('krste', $this->as($bez, $f)->getJson('/api/v1/home')->assertOk()->json());
        [$f2, $u2] = $this->ledgerFirm();
        $this->as($u2, $f2)->getJson('/api/v1/krste/customer')->assertOk()->assertJsonCount(0, 'data');
        $this->as($u2, $f2)->postJson('/api/v1/krste/customer/import', ['status' => 'new', 'ids' => [ErpRecord::value('id')]])->assertJsonPath('imported', 0);
    }

    public function test_faktura_se_prezema_zakluchuva_knizi_i_se_vraka(): void
    {
        [$f, $u] = $this->povrzana();
        $this->klienti = [$this->k(1, ['tax_id' => '4017012518751', 'phone' => '070'])];
        $this->f(1);
        $this->f(2, ['total' => 11999, 'rows' => [['code' => 'goods', 'base' => 10169, 'vat' => 1830.42, 'tax_code' => 'И18'], ['code' => 'rounding', 'base' => -0.42, 'vat' => 0]]]);
        $this->f(3, ['total' => -1180, 'rows' => [['code' => 'service', 'base' => -1000, 'vat' => -180, 'tax_code' => 'И18']]]);
        $b = $this->broevi($this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertOk()->json());
        $this->assertSame(3, $b['sales_invoice']['new']);
        $this->assertSame(['ready', 0], [$this->kajKrste()[1], Document::count()], 'проверката не заклучува');
        $this->assertSame([3, 2, 1], array_column($this->as($u, $f)->getJson('/api/v1/krste/sales_invoice')->assertOk()->json('data'), 'external_id'));

        $this->as($u, $f)->postJson('/api/v1/krste/sales_invoice/import', ['status' => 'new'])->assertOk()->assertJsonPath('imported', 3)->assertJsonPath('errors', []);
        $this->assertSame(['taken', 'taken', 'taken'], array_values($this->kajKrste()));
        $this->as($u, $f)->postJson('/api/v1/krste/refresh', ['documents' => true])->assertOk()->assertJsonPath('kinds.2.changed', 0)->assertJsonPath('kinds.2.imported', 3);
        $this->assertSame('070', Partner::sole()->phone, 'клиентот влезе цел, не само од фактурата');
        $this->assertSame(11999.0, (float) Document::where('external_id', '2')->value('total'));

        $ids = Document::orderBy('id')->pluck('id')->all();
        $this->as($u, $f)->postJson('/api/v1/r/invoices-out/-/post', ['ids' => $ids])->assertOk()->assertJsonPath('posted', 3);
        $this->assertSame(['booked', 'booked', 'booked'], array_values($this->kajKrste()));
        $this->assertSame(1, array_count_values($this->povici)['book'], 'сите во едно барање');
        $saldo = fn () => (float) DB::table('journal_lines')->join('journal_entries as e', 'e.id', '=', 'journal_entry_id')->where('e.status', 'posted')->whereNotNull('partner_id')->sum(DB::raw('debit - credit'));
        $this->assertSame(11999.0, $saldo());

        // Пробниот период заврши → ништо не се менува; па успешно враќање, и пак преземање.
        $this->smeeVrati = false;
        $this->as($u, $f)->postJson("/api/v1/r/inbox/{$ids[1]}/return")->assertStatus(409);
        $this->assertSame(['posted', 11999.0], [Document::find($ids[1])->status, $saldo()]);
        $this->smeeVrati = true;
        $this->as($u, $f)->postJson("/api/v1/r/inbox/{$ids[1]}/return")->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->assertSame(['ready', 0.0], [$this->kajKrste()[2], $saldo()]);
        $this->as($u, $f)->postJson("/api/v1/r/inbox/{$ids[1]}/return")->assertStatus(409);
        $this->f(2, ['total' => 118, 'rows' => [['code' => 'goods', 'base' => 100, 'vat' => 18, 'tax_code' => 'И18']]]);
        $this->as($u, $f)->postJson('/api/v1/krste/refresh', ['documents' => true])->assertJsonPath('kinds.2.new', 1);
        $this->as($u, $f)->postJson('/api/v1/krste/sales_invoice/import', ['status' => 'new'])->assertJsonPath('imported', 1);
        $this->assertSame([3, 'new', 118.0], [Document::count(), Document::find($ids[1])->status, (float) Document::find($ids[1])->total]);
    }

    public function test_smenetata_po_prezemanje_ne_se_knizi(): void
    {
        [$f, $u] = $this->povrzana();
        foreach ([1, 2, 3, 4] as $i) {
            $this->f($i);
        }
        Krste::osvezi($f, true);
        Krste::uvezi($f, 'sales_invoice', 'new', null, $u);
        $d = fn (int $i) => Document::where('external_id', (string) $i)->first();
        $knizi = fn (int $i) => $this->as($u, $f)->postJson("/api/v1/r/inbox/{$d($i)->id}/post");

        // Сменета и тргната: уште пред да се освежи, Крсте одбива.
        $this->f(1, ['total' => 118, 'rows' => [['code' => 'goods', 'base' => 100, 'vat' => 18, 'tax_code' => 'И18']]]);
        unset($this->dok[2]);
        $this->assertStringContainsString('сменета', $knizi(1)->assertStatus(409)->json('message'));
        $knizi(2)->assertStatus(409);
        $this->as($u, $f)->postJson('/api/v1/r/inbox/-/post', ['ids' => Document::pluck('id')->all()])->assertOk()->assertJsonPath('posted', 2)->assertJsonCount(2, 'errors');
        $this->assertSame(['taken', 'booked', 'booked'], array_values($this->kajKrste()));

        Krste::osvezi($f, true);
        $beleshki = array_column($this->as($u, $f)->getJson('/api/v1/r/inbox')->assertOk()->json('data'), 'erp_note', 'external_id');
        $this->assertEquals([1 => 'сменет во Крсте', 2 => 'тргнат во Крсте', 3 => null, 4 => null], $beleshki);
        Krste::uvezi($f, 'sales_invoice', 'changed', null, $u);
        $knizi(1)->assertOk();
        $this->assertSame(['booked', 118.0], [$this->kajKrste()[1], (float) $d(1)->total]);

        // Крсте не одговара → не се книжи; а сторното не го чека.
        $this->f(5);
        Krste::osvezi($f, true);
        Krste::uvezi($f, 'sales_invoice', 'new', null, $u);
        $this->padnat = true;
        $knizi(5)->assertStatus(409);
        $this->as($u, $f)->postJson("/api/v1/journal/{$d(3)->journal_entry_id}/storno")->assertCreated();
        $this->assertSame(['new', 'new', 'taken'], [$d(5)->status, $d(3)->status, $this->kajKrste()[3]], 'отклучена таму веднаш, без повик');
    }

    /** Крсте состојбата ја чита од погледот: секој чекор, раскнижувањето и избришаната база се гледаат без повик. */
    public function test_pogledot_ja_kazuva_sostojbata_vo_sekoj_mig(): void
    {
        [$f, $u] = $this->povrzana();
        $this->f(1);
        $this->f(2);
        $red = fn (int $i = 1) => DB::table('krste_sostojbi')->where(['firm_tax_id' => $f->tax_id, 'kind' => 'sales_invoice', 'external_id' => $i])->first();
        $d = fn (int $i = 1) => Document::where('external_id', (string) $i)->first();
        $knizi = fn (int $i = 1) => $this->as($u, $f)->postJson("/api/v1/r/inbox/{$d($i)->id}/post");
        $storno = fn () => $this->as($u, $f)->postJson("/api/v1/journal/{$d()->journal_entry_id}/storno")->assertCreated();

        Krste::osvezi($f, true);
        $this->assertNull($red(), 'понуден, а непреземен');
        Krste::uvezi($f, 'sales_invoice', 'new', null, $u);
        $this->assertSame(['taken', $this->dok[1]['hash'], null], [$red()->state, $red()->hash, $red()->entry_number]);
        $this->assertSame(['ИФ-2027-0001', 1], [$red()->number, DB::table('krste_vrska')->where('firm_tax_id', $f->tax_id)->count()]);

        // Веќе „прокнижена“ во мигот кога Крсте е прашан — и пак слободна ако одбие.
        $koj = 1;
        $this->priBook = function () use ($red, &$koj) {
            $this->videno = $red($koj)->state;
        };
        $knizi()->assertOk();
        $this->assertSame(['booking', 'booked', $d()->entry->label()], [$this->videno, $red()->state, $red()->entry_number]);
        $this->dok[2]['hash'] = 'drug';
        $koj = 2;
        $knizi(2)->assertStatus(409);
        $this->assertSame(['booking', 'taken'], [$this->videno, $red(2)->state]);
        $this->priBook = null;

        // Програма паднала среде книжење: ознаката истекува сама.
        DB::table('erp_records')->where('external_id', 2)->update(['booking_at' => DB::raw('CURRENT_TIMESTAMP')]);
        $this->assertSame('booking', $red(2)->state);
        DB::table('erp_records')->where('external_id', 2)->update(['booking_at' => '2020-01-01 00:00:00']);
        $this->assertSame('taken', $red(2)->state);

        $storno();
        $this->assertSame('reversed', $red()->state);
        $this->as($u, $f)->postJson("/api/v1/r/inbox/{$d(2)->id}/return")->assertOk();
        $this->assertNull($red(2), 'вратена во Крсте');

        // По пробниот период сторното тука не ја отклучува таму, и не може да се врати.
        $this->smeeVrati = false;
        Krste::osvezi($f, true);
        $knizi()->assertOk();
        $storno();
        $this->assertSame(['new', 'reversed'], [$d()->status, $red()->state]);
        $this->as($u, $f)->postJson("/api/v1/r/inbox/{$d()->id}/return")->assertStatus(409);
        $this->assertSame('reversed', $red()->state);

        // Согласноста истекла пред налогот → не се книжи (таму веќе смеело да се смени).
        $this->priBook = fn () => DB::table('erp_records')->where('external_id', 1)->update(['booking_at' => '2020-01-01 00:00:00']);
        $knizi()->assertStatus(409);
        $this->assertSame(['new', 'reversed'], [$d()->status, $red()->state]);

        $this->smeeVrati = true;
        Krste::osvezi($f, true);
        app(\App\Actions\System\Pocetok::class)->run($f);
        $this->assertSame([0, 1], [DB::table('krste_sostojbi')->count(), DB::table('krste_vrska')->count()], 'врската останува: „нема ред“ значи „за книжење“');
        \App\Models\ErpConnection::query()->delete();
        $this->assertSame(0, DB::table('krste_vrska')->count(), 'неповрзана фирма не се гледа');
    }

    public function test_storno_ja_otkluchuva_vo_probniot_period_a_vo_zivo_ne(): void
    {
        [$f, $u] = $this->povrzana();
        $this->f(1);
        $this->f(2);
        Krste::osvezi($f, true);
        Krste::uvezi($f, 'sales_invoice', 'new', null, $u);
        $d = fn (int $i) => Document::where('external_id', (string) $i)->first();
        $storno = fn (int $i) => $this->as($u, $f)->postJson("/api/v1/journal/{$d($i)->journal_entry_id}/storno")->assertCreated();
        $knizi = fn (int $i) => $this->as($u, $f)->postJson("/api/v1/r/inbox/{$d($i)->id}/post");

        $knizi(1)->assertOk();
        $storno(1);
        $this->assertSame(['taken', 'new'], [$this->kajKrste()[1], $d(1)->status]);
        $knizi(1)->assertOk();

        $this->as($u, $f)->postJson('/api/v1/krste/refresh', ['documents' => true])->assertOk()->assertJsonPath('trial', true);
        $this->assertSame('booked', $this->kajKrste()[1]);

        // Падне ли налогот, фактурата не останува заклучена таму.
        \App\Models\PeriodLock::create(['firm_id' => $f->id, 'year' => 2027, 'month' => 1, 'locked_by' => $u->id]);
        $this->assertGreaterThanOrEqual(400, $knizi(2)->status());
        $this->assertSame('taken', $this->kajKrste()[2]);
        \App\Models\PeriodLock::query()->delete();

        // Сменета адреса на клиентот дава друг отисок, а фактурата е иста: не е „сменета“.
        $adresa = ['id' => 1, 'name' => 'Клиент 1', 'tax_id' => null, 'address' => 'Нова 5', 'country' => 'MK', 'is_foreign' => false];
        foreach ([0, 1] as $i) {
            $this->f(1, ['partner' => ['city' => "Г$i"] + $adresa]);
            $this->as($u, $f)->postJson('/api/v1/krste/refresh', ['documents' => true])->assertJsonPath('kinds.2.changed', 0);
            $this->assertSame('booked', $this->kajKrste()[1]);
        }
        // Друг износ по книжењето (прокнижена пред бравата) мора да се види.
        $sega = $this->dok[1];
        $this->f(1, ['total' => 118, 'rows' => [['code' => 'goods', 'base' => 100, 'vat' => 18, 'tax_code' => 'И18']]]);
        $this->as($u, $f)->postJson('/api/v1/krste/refresh', ['documents' => true])->assertJsonPath('kinds.2.changed', 1);
        $this->assertSame('сменет во Крсте по книжењето', $this->as($u, $f)->getJson('/api/v1/r/inbox?q=ИФ-2027-0001')->json('data.0.erp_note'));
        $this->assertSame('booked', $this->kajKrste()[1]);
        $this->dok[1] = $sega;
        Krste::osvezi($f, true);

        // Во живо: сторното тука оди, таму останува заклучена; повторното книжење пак поминува.
        $this->smeeVrati = false;
        $this->as($u, $f)->postJson('/api/v1/krste/refresh', ['documents' => true])->assertJsonPath('trial', false);
        $storno(1);
        $this->assertSame(['booked', 'new'], [$this->kajKrste()[1], $d(1)->status]);
        $knizi(1)->assertOk();
    }

    public function test_faktura_smeneta_otkliknata_ili_neispravna_ne_vleguva(): void
    {
        [$f, $u] = $this->povrzana();
        $this->f(1);
        $this->f(2, ['total' => 1000, 'rows' => [['code' => 'goods', 'base' => 1000, 'vat' => 0, 'tax_code' => null]]]);
        $this->f(3, ['total' => 1200]);
        $this->f(4);
        $this->f(5);
        Krste::osvezi($f, true);
        $this->dok[1]['hash'] = 'druga';
        unset($this->dok[4]);
        $o = $this->as($u, $f)->postJson('/api/v1/krste/sales_invoice/import', ['status' => 'new'])->assertOk()->json();
        $this->assertSame([1, 4], [$o['imported'], count($o['errors'])]);
        $this->assertSame(['ready', 'ready', 'ready', 'taken'], [$this->kajKrste()[1], $this->kajKrste()[2], $this->kajKrste()[3], $this->kajKrste()[5]]);
        $this->assertSame(['5'], Document::pluck('external_id')->all());
        Krste::osvezi($f, true);
        $this->assertSame(3, ErpRecord::voSostojba('new')->count(), 'откликнатата веќе не се нуди');
        $this->assertNull(ErpConnection::value('last_sync_at'), 'брзата проверка не ги чита клиентите');

        // Падне ли кај нас, таму останува „за книжење“.
        Document::where('external_id', '5')->update(['status' => 'posted']);
        ErpRecord::where('external_id', 5)->update(['local_id' => null]);
        $this->f(5, ['total' => 118, 'rows' => [['code' => 'goods', 'base' => 100, 'vat' => 18, 'tax_code' => 'И18']]]);
        Krste::osvezi($f, true);
        $o = $this->as($u, $f)->postJson('/api/v1/krste/sales_invoice/import', ['status' => 'new', 'ids' => [ErpRecord::where('external_id', 5)->value('id')]])->json();
        $this->assertStringContainsString('прокнижен', $o['errors'][0]['message']);
        $this->assertSame('ready', $this->kajKrste()[5]);
    }

    public function test_izbrishana_baza_pak_gi_nudi_a_star_erp_ne_pagja(): void
    {
        [$f, $u] = $this->povrzana();
        $this->f(1);
        foreach ([1, 2] as $pat) {
            Krste::osvezi($f, true);
            $this->as($u, $f)->postJson('/api/v1/krste/sales_invoice/import', ['status' => 'new'])->assertJsonPath('imported', 1);
            $this->assertSame('taken', $this->kajKrste()[1]);
            if ($pat === 1) {
                ErpRecord::query()->delete();
                Document::query()->delete();
                $this->assertSame('ready', $this->kajKrste()[1]);
            }
        }
        $this->imaDokumenti = false;
        $this->as($u, $f)->postJson('/api/v1/krste/refresh')->assertOk()->assertJsonPath('last_error', null);

        $g = $this->makeUser();
        $this->grant($g, $f, ['partners', 'partners.write']);
        $this->as($g, $f)->getJson('/api/v1/krste/sales_invoice')->assertStatus(403);
        $this->as($g, $f)->postJson('/api/v1/krste/sales_invoice/import', ['status' => 'new'])->assertStatus(403);
        $this->as($g, $f)->getJson('/api/v1/krste/customer')->assertOk();
    }

    public function test_artiklite_kako_shifrarnik(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $t = ['code' => 'A1', 'name' => 'Услуга', 'vat_rate' => 18, 'kind' => 'service'];
        $id = $this->as($u, $f)->postJson('/api/v1/r/items', $t)->assertCreated()->json('data.id');
        $this->as($u, $f)->postJson('/api/v1/r/items', $t)->assertStatus(422);
        $this->as($u, $f)->getJson('/api/v1/r/items?q=A1')->assertOk()->assertJsonCount(1, 'data');
        $this->as($u, $f)->deleteJson("/api/v1/r/items/$id")->assertOk();
    }
}
