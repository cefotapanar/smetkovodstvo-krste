<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Оригиналот на изводот (MT940), бајт по бајт како од банката.
 *
 * ⚠ Во базата, а не на диск: ~2 KB по извод, и така секој бекап го носи со себе. `content` е base64 —
 * банката знае да прати и Windows-1251, а бекапот е utf8mb4 текст.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_statement_files')) {
            Schema::create('bank_statement_files', function (Blueprint $t) {
                $t->id();
                $t->foreignId('bank_statement_id')->unique()->constrained()->cascadeOnDelete();
                $t->string('name')->nullable();
                $t->char('sha256', 64);
                $t->mediumText('content');
                $t->timestamps();
            });
        }
        if (! Schema::hasColumn('bank_statement_lines', 'netted')) {
            // Провизијата што банката ја задржала од исплатата: ја нема во прометот на сметката, а мора во книгите.
            Schema::table('bank_statement_lines', fn (Blueprint $t) => $t->boolean('netted')->default(false));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_files');
        Schema::table('bank_statement_lines', fn (Blueprint $t) => $t->dropColumn('netted'));
    }
};
