<?php

use App\Support\Transliterator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Пребарување без разлика на писмо (како во ЕРП-от) — и за веќе внесените записи. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['partners', 'items', 'erp_records'] as $tabela) {
            if (! Schema::hasColumn($tabela, 'search')) {
                Schema::table($tabela, fn (Blueprint $t) => $t->string('search', 600)->default(''));
            }
        }
        $this->popolni('partners', fn ($r) => Transliterator::kolona($r->name, $r->tax_id, $r->phone));
        $this->popolni('items', fn ($r) => Transliterator::kolona($r->name, $r->code, $r->barcode));
        $this->popolni('erp_records', function ($r) {
            $d = json_decode($r->data, true) ?: [];

            return Transliterator::kolona($r->label, $d['code'] ?? null, $d['tax_id'] ?? null, $d['barcode'] ?? null, $d['phone'] ?? null);
        });
    }

    private function popolni(string $tabela, Closure $tekst): void
    {
        DB::table($tabela)->orderBy('id')->chunkById(500, function ($redovi) use ($tabela, $tekst) {
            foreach ($redovi as $r) {
                DB::table($tabela)->where('id', $r->id)->update(['search' => $tekst($r)]);
            }
        });
    }

    public function down(): void
    {
        foreach (['partners', 'items', 'erp_records'] as $tabela) {
            Schema::table($tabela, fn (Blueprint $t) => $t->dropColumn('search'));
        }
    }
};
