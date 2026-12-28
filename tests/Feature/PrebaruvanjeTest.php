<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\ErpRecord;
use App\Models\Item;
use App\Models\Partner;
use App\Support\Transliterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Исто се наоѓа со кирилица и со латиница, како во Управник КРСТЕ. */
class PrebaruvanjeTest extends TestCase
{
    use RefreshDatabase;

    private function najdeni($u, $f, string $pat, string $q): array
    {
        return array_column($this->as($u, $f)->getJson('/api/v1/'.$pat.(str_contains($pat, '?') ? '&' : '?').'q='.rawurlencode($q))->assertOk()->json('data'), 'name');
    }

    public function test_klienti_i_artikli_vo_dvete_nasoki(): void
    {
        [$f, $u] = $this->ledgerFirm();
        foreach (['Алкалоид АД Скопје', 'Шијаковски Џез ДОО', 'Bambu Lab', 'Жито Лукс'] as $i => $n) {
            Partner::create(['firm_id' => $f->id, 'name' => $n, 'tax_id' => '403000000000'.$i, 'phone' => '070 11'.$i, 'country' => 'MK']);
        }
        Item::create(['firm_id' => $f->id, 'code' => 'PLA-01', 'name' => 'Филамент црн', 'barcode' => '5310001']);
        Item::create(['firm_id' => $f->id, 'code' => '00002', 'name' => 'Filament PETG Black']);
        foreach (['partners', 'lookup/partners'] as $pat) {
            foreach (['alkaloid' => 'Алкалоид АД Скопје', 'АЛКАЛ' => 'Алкалоид АД Скопје', 'Shijakovski dzhez' => 'Шијаковски Џез ДОО', 'šijak' => 'Шијаковски Џез ДОО', 'бамбу лаб' => 'Bambu Lab', 'zhito' => 'Жито Лукс',
                '0000001' => 'Шијаковски Џез ДОО', '070 112' => 'Bambu Lab'] as $q => $ime) {
                $this->assertSame([$ime], $this->najdeni($u, $f, $pat, (string) $q), "$pat: $q");
            }
        }
        foreach (['filament', 'филамент'] as $q) {
            $this->assertCount(2, $this->najdeni($u, $f, 'r/items', $q));
        }
        foreach (['pla-01', 'crn', '5310001'] as $q) {
            $this->assertSame(['Филамент црн'], $this->najdeni($u, $f, 'r/items', $q), $q);
        }
        // Преименуван — се наоѓа по новото, не по старото.
        Partner::where('name', 'Жито Лукс')->sole()->update(['name' => 'Млин Кочани']);
        $this->assertSame([], $this->najdeni($u, $f, 'partners', 'zhito'));
        $this->assertSame(['Млин Кочани'], $this->najdeni($u, $f, 'partners', 'mlin kochani'));
        $this->assertArrayNotHasKey('search', $this->as($u, $f)->getJson('/api/v1/r/items')->json('data.0'));
        // Туѓа фирма не се гледа.
        [$f2, $u2] = $this->ledgerFirm();
        $this->assertSame([], $this->najdeni($u2, $f2, 'partners', 'alkaloid'));
    }

    public function test_po_100_na_strana_i_kolku_shto_se_bara(): void
    {
        [$f, $u] = $this->ledgerFirm();
        for ($i = 0; $i < 103; $i++) {
            Partner::create(['firm_id' => $f->id, 'name' => sprintf('Клиент %03d', $i), 'country' => 'MK']);
        }
        $r = $this->as($u, $f)->getJson('/api/v1/partners')->assertOk()->assertJsonCount(100, 'data');
        $this->assertSame(2, $r->json('meta.last_page'));
        $this->as($u, $f)->getJson('/api/v1/partners?page=2&per_page=100')->assertJsonCount(3, 'data');
        $this->as($u, $f)->getJson('/api/v1/partners?per_page=10')->assertJsonCount(10, 'data');
        $this->as($u, $f)->getJson('/api/v1/partners?per_page=-5')->assertJsonCount(1, 'data');
    }

    public function test_konto_vraboten_i_opis_so_latinica(): void
    {
        [$f, $u] = $this->ledgerFirm();
        $this->assertNotEmpty($this->najdeni($u, $f, 'accounts', 'kupuvachi'));
        $this->assertSame($this->najdeni($u, $f, 'accounts', 'купувачи'), $this->najdeni($u, $f, 'accounts', 'kupuvachi'));
        $w = Employee::query()->where(fn ($b) => Transliterator::bara($b, 'Petar', ['name']));
        $this->assertSame(['%Petar%', '%петар%'], $w->getBindings());
    }

    public function test_migracijata_gi_popolnuva_postoechkite(): void
    {
        [$f] = $this->ledgerFirm();
        Partner::create(['firm_id' => $f->id, 'name' => 'Стар Клиент', 'country' => 'MK']);
        ErpRecord::insert(['firm_id' => $f->id, 'kind' => 'item', 'external_id' => 1, 'label' => 'Млазница', 'data' => json_encode(['code' => 'MK8']), 'hash' => 'x']);
        DB::table('partners')->update(['search' => '']);
        (require database_path('migrations/2026_12_28_110000_add_search_to_catalogs.php'))->up();
        $this->assertSame(1, Partner::ofFirm($f)->baraj('star klient')->count());
        $this->assertSame([1, 1], [ErpRecord::ofFirm($f)->baraj('mlaznica')->count(), ErpRecord::ofFirm($f)->baraj('mk8')->count()]);
    }
}
