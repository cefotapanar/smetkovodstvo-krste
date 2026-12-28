<?php

namespace Tests\Feature;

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

    private bool $padnat = false;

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
            // По два во страна — за да се помине низ `next`.
            $site = array_values(array_filter(str_ends_with($pat, '/items') ? $this->artikli : $this->klienti, fn ($x) => $x['id'] > (int) $r['after']));

            return Http::response(['data' => array_slice($site, 0, 2), 'next' => count($site) > 2 ? $site[1]['id'] : null]);
        });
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

    private function broevi(array $o): array
    {
        return array_map(fn ($k) => array_intersect_key($k, ErpRecord::SOSTOJBI), array_column($o['kinds'], null, 'key'));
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
