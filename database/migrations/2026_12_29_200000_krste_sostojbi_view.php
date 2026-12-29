<?php

use App\Models\ErpRecord;
use App\Support\KrstePogled;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Состојбата на документите од Крсте стои само тука; Крсте ја чита низ погледите (`App\Support\KrstePogled`). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('erp_records', 'booking_at')) {
            Schema::table('erp_records', function (Blueprint $t) {
                $t->timestamp('booking_at')->nullable();        // „се книжи“: запишано пред да се праша Крсте
                $t->boolean('reversed')->default(false);        // налогот е сторниран; дали тоа отклучува, одлучува Крсте
                // Од `imported_data`, како колони: погледот не смее да чита JSON за секој ред од нивниот список.
                $t->string('taken_hash', 64)->nullable();
                $t->string('taken_number', 60)->nullable();
            });
        }
        ErpRecord::whereNotNull('imported_data')->whereNotIn('kind', ['customer', 'item'])->each(fn (ErpRecord $e) => $e->save());
        KrstePogled::postavi();
    }

    public function down(): void
    {
        KrstePogled::trgni();
        Schema::table('erp_records', fn (Blueprint $t) => $t->dropColumn(['booking_at', 'reversed', 'taken_hash', 'taken_number']));
    }
};
