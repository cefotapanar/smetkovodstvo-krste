<?php

namespace Tests\Feature;

use App\Resursi\Registar;
use App\Support\Paketi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SistemModuliTest extends TestCase
{
    use RefreshDatabase;

    public function test_sekoj_resurs_ima_dozvola_i_spisok(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $gleda = $this->makeUser();
        $this->grant($gleda, $f, array_values(array_filter(\App\Models\Role::allKeys(), fn ($k) => ! str_ends_with($k, '.write'))));
        $nisto = $this->makeUser();
        $this->grant($nisto, $f, ['cards']);
        foreach (array_keys(Registar::SITE) as $k) {
            $r = $this->as($u, $f)->getJson("/api/v1/r/$k");
            $this->assertSame(200, $r->status(), "$k ".mb_substr($r->getContent(), 0, 300));
            $this->as($nisto, $f)->getJson("/api/v1/r/$k")->assertForbidden();
            $this->as($gleda, $f)->getJson("/api/v1/r/$k")->assertOk();
            $this->as($gleda, $f)->postJson("/api/v1/r/$k", [])->assertForbidden();
            $this->as($gleda, $f)->deleteJson("/api/v1/r/$k/1")->assertForbidden();
        }
        // Преглед (preview…) е POST, но не запишува.
        $this->as($gleda, $f)->postJson('/api/v1/r/posting-accounts/-/preview-list')->assertOk();
        $this->as($gleda, $f)->postJson('/api/v1/r/posting-accounts/-/set', [])->assertForbidden();
        $this->as($u, $f)->postJson('/api/v1/r/posting-accounts/-/izmisleno', [])->assertNotFound();
        foreach (['bs', 'ddv04'] as $o) {
            $this->as($nisto, $f)->getJson("/api/v1/forms/$o?year=2026&period=2026-01")->assertForbidden();
            $this->as($gleda, $f)->putJson("/api/v1/forms/$o", ['year' => 2026, 'period' => '2026-01', 'field' => '01', 'value' => 1])->assertForbidden();
        }
        $this->as($nisto, $f)->getJson('/api/v1/izvestai/bruto')->assertForbidden();
        $this->as($nisto, $f)->getJson('/api/v1/izvestai/starosna')->assertOk();
    }

    public function test_pochetna_i_za_potvrda(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $h = $this->as($u, $f)->getJson('/api/v1/home')->assertOk();
        $this->assertNotEmpty($h->json('deadlines'));
        $samo = $this->makeUser();
        $this->grant($samo, $f, ['partners']);
        $this->as($samo, $f)->getJson('/api/v1/home')->assertOk()->assertJsonPath('cards', [])->assertJsonPath('todo', []);
        $p = $this->as($u, $f)->getJson('/api/v1/confirmations')->assertOk();
        $this->assertNotEmpty($p->json('parameters'));
        $this->assertNotEmpty($p->json('accounts'));
        $id = $p->json('parameters.0.id');
        $this->as($u, $f)->postJson("/api/v1/r/parameters/$id/confirm")->assertOk();
        $this->assertCount(count($p->json('parameters')) - 1, $this->as($u, $f)->getJson('/api/v1/confirmations')->json('parameters'));
    }

    public function test_prilozi(): void
    {
        Storage::fake('local');
        [$f, $u] = $this->ledgerFirm();
        $e = $this->entry($f, $u, [['100', 1, 0], ['900', 0, 1]], date: '2026-05-01', post: false)->json('entry.id');
        $prati = fn (string $ime, string $telo) => $this->as($u, $f)->call('POST', "/api/v1/attachments?owner_type=journal&owner_id=$e&name=".rawurlencode($ime), [], [], [], $this->transformHeadersToServerVars($this->defaultHeaders + ['Accept' => 'application/json', 'Content-Type' => 'application/octet-stream']), $telo);
        $prati('вирус.exe', 'x')->assertStatus(422);
        $prati('празно.pdf', '')->assertStatus(422);
        $id = $prati('../../договор.pdf', '%PDF-1')->assertCreated()->json('data.id');
        $this->assertStringNotContainsString('/', $this->as($u, $f)->getJson("/api/v1/attachments?owner_type=journal&owner_id=$e")->json('data.0.name'));
        $this->assertSame('%PDF-1', $this->as($u, $f)->get("/api/v1/attachments/$id")->assertOk()->streamedContent());
        [$g, $v] = $this->ledgerFirm();
        $this->as($v, $g)->get("/api/v1/attachments/$id")->assertNotFound();
        $this->as($v, $g)->getJson("/api/v1/attachments?owner_type=journal&owner_id=$e")->assertNotFound();
        // На прокнижен налог прилогот останува.
        $this->as($u, $f)->postJson("/api/v1/journal/$e/post")->assertOk();
        $this->as($u, $f)->deleteJson("/api/v1/attachments/$id")->assertStatus(409);
    }

    public function test_paketi_i_azuriranje(): void
    {
        $dir = storage_path('framework/testing/paketi-'.uniqid());
        config(['paketi.koren' => $dir, 'paketi.kluc_sha256' => hash('sha256', 'proba'), 'version.local_app' => '1.0.0']);
        $h = ['X-Paketi-Kluc' => 'proba'];
        $telo = "PK\x03\x04".str_repeat('a', 100);
        $kachi = function (string $v) use ($h, $telo) {
            $m = ['verzija' => $v, 'sha256' => hash('sha256', $telo), 'promeni' => ['Прва'], 'datum' => '2026-12-27'];
            $this->postJson('/api/v1/paketi/smetkovodstvo/pochni', ['verzija' => $v, 'sha256' => $m['sha256'], 'golemina' => strlen($telo), 'manifest' => $m], $h)->assertSuccessful();
            $this->call('POST', "/api/v1/paketi/smetkovodstvo/del?verzija=$v&od=0", [], [], [], $this->transformHeadersToServerVars($h + ['Accept' => 'application/json', 'Content-Type' => 'application/octet-stream']), $telo)->assertSuccessful();

            return $this->postJson('/api/v1/paketi/smetkovodstvo/zavrshi', ['verzija' => $v], $h)->assertSuccessful();
        };
        try {
            $this->getJson('/api/v1/paketi/smetkovodstvo')->assertForbidden();
            $this->getJson('/api/v1/paketi/smetkovodstvo', ['X-Paketi-Kluc' => 'pogresen'])->assertForbidden();
            [$f, $u] = $this->ledgerFirm();
            $kachi('99.0.0');
            // Понов од најавениот — уште не се нуди. (99: резервата е вистинскиот локален пакет, не смее да се поклопи.)
            $ima = (bool) $this->as($u)->getJson('/api/v1/app/update')->assertOk()->json('available');
            $this->assertFalse($ima && $this->as($u)->getJson('/api/v1/app/update')->json('version') === '99.0.0');
            $kachi('1.0.0');
            $this->as($u)->getJson('/api/v1/app/update')->assertJsonPath('version', '1.0.0')->assertJsonPath('notes.0', 'Прва');
            $this->assertSame($telo, file_get_contents($this->as($u)->get('/api/v1/app/package')->assertOk()->baseResponse->getFile()->getPathname()));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_verzijata_na_programata_e_ista(): void
    {
        $f = base_path('lokalna-app/smetkovodstvo/version.py');
        if (! is_file($f)) {
            $this->markTestSkipped('Програмата уште не е во репото.');
        }
        preg_match('/^VERSION\s*=\s*"([^"]+)"/m', file_get_contents($f), $m);
        $this->assertSame($m[1], config('version.local_app'), 'Најавена верзија без пакет = програма што бескрајно нуди ажурирање.');
        $this->assertTrue(version_compare(config('version.local_app_min'), config('version.local_app'), '<='));
    }

    public function test_postoechka_uloga_gi_dobiva_novite_moduli(): void
    {
        $r = \App\Models\Role::create(['name' => 'Стара', 'permissions' => ['journal', 'journal.write']]);
        $g = \App\Models\Role::create(['name' => 'Гледач', 'permissions' => ['journal']]);
        (require database_path('migrations/2026_12_27_100300_seed_module_defaults.php'))->up();
        $this->assertContains('bank.write', $r->fresh()->permissions);
        $this->assertNotContains('audit.write', $r->fresh()->permissions);
        $this->assertSame(['journal'], $g->fresh()->permissions);
    }

    public function test_dnevnik_na_dejstva(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $k = $this->partner($f, 'К');
        $id = $this->as($u, $f)->postJson('/api/v1/r/invoices-out', ['kind' => 'sales_invoice', 'number' => '1', 'date' => '2026-05-01', 'partner_id' => $k, 'rows' => [['code' => 'goods', 'base' => 5]]])->json('data.id');
        $this->as($u, $f)->deleteJson("/api/v1/r/invoices-out/$id")->assertOk();
        $this->assertGreaterThanOrEqual(2, $this->as($u, $f)->getJson('/api/v1/r/audit')->assertOk()->json('meta.total'));
        $this->as($u, $f)->postJson('/api/v1/r/audit', [])->assertStatus(403);
    }
}
