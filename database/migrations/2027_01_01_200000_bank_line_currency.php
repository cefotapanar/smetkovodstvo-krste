<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Фактура во валута платена од ДЕНАРСКА сметка (картичка на фирмата): колку од валутата затвора ставката.
 * Банката тоа не го пишува — го дава Крсте. Без него долгот во евра останува отворен.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('bank_statement_lines', 'fc_amount')) {
            Schema::table('bank_statement_lines', function (Blueprint $t) {
                $t->char('currency', 3)->nullable();
                $t->decimal('fc_amount', 15, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('bank_statement_lines', fn (Blueprint $t) => $t->dropColumn(['currency', 'fc_amount']));
    }
};
