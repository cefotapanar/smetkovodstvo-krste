<?php

namespace Tests\Feature;

use App\Support\SchemaState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ProgramaWebTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        SchemaState::flushMemo();
        parent::tearDown();
    }

    public function test_migriraj_go_gleda_samo_glavniot(): void
    {
        $a = $this->makeSuper();
        $u = $this->makeUser();
        $this->actingAs($a)->get('/')->assertOk()->assertDontSee('Мигрирај');
        // Оваа е повторлива (само додава податоци), па пробата навистина ја пушта.
        DB::table('migrations')->where('migration', '2026_12_27_100300_seed_module_defaults')->delete();
        SchemaState::flushMemo();

        $this->actingAs($u)->get('/')->assertOk()->assertSee('Базата чека 1 измена')->assertDontSee('Мигрирај');
        $this->actingAs($u)->post('/projekt/migriraj')->assertForbidden();
        $this->actingAs($a)->get('/')->assertSee('Мигрирај');
        $this->actingAs($a)->from('/')->post('/projekt/migriraj')->assertRedirect('/')->assertSessionHas('ok');
        SchemaState::flushMemo();
        $this->assertTrue(SchemaState::isCurrent());
    }

    public function test_prezemanje_so_najava(): void
    {
        $dir = storage_path('framework/testing/paketi-'.uniqid());
        config(['paketi.koren' => $dir, 'version.local_app' => '1.0.0']);
        try {
            File::ensureDirectoryExists($dir.'/smetkovodstvo/1.0.0');
            File::put($dir.'/smetkovodstvo/1.0.0/SmetkovodstvoKrste.zip', 'PK');
            File::put($dir.'/smetkovodstvo/1.0.0/verzija.json', json_encode(['verzija' => '1.0.0', 'sha256' => hash('sha256', 'PK')]));
            $this->get('/programa')->assertRedirect('/login');
            $u = $this->makeUser();
            $this->actingAs($u)->get('/')->assertSee('Програма за Windows 1.0.0');
            $this->actingAs($u)->get('/programa')->assertOk()->assertDownload('SmetkovodstvoKrste.zip');
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
