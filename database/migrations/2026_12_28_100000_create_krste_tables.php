<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Врска со ЕРП-от „Управник КРСТЕ“: што има таму, што е преземено.
 | `erp_records` е копија од она што ЕРП-от го нуди — бројот „ново“ се чита од тука,
 | па почетната не чека на другиот сервер.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $t) {
            $t->string('full_name', 500)->nullable();
        });

        Schema::create('items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('code', 60);
            $t->string('name');
            $t->string('unit', 20)->nullable();
            $t->decimal('vat_rate', 5, 2)->default(18);
            $t->string('kind', 10)->default('goods');       // goods | product | service
            $t->string('category')->nullable();
            $t->string('barcode', 60)->nullable();
            $t->unsignedBigInteger('erp_item_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['firm_id', 'code']);
            $t->unique(['firm_id', 'erp_item_id']);
            $t->index(['firm_id', 'name']);
        });

        Schema::create('erp_connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->unique()->constrained();
            $t->string('url');
            $t->text('token');                              // шифриран (cast во моделот)
            $t->timestamp('first_sync_at')->nullable();
            $t->timestamp('last_sync_at')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('erp_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('kind', 20);                         // customer | item
            $t->unsignedBigInteger('external_id');
            $t->string('label');                            // за пребарување и подредување
            $t->json('data');
            $t->char('hash', 64);
            // Се нуди како „ново“: го има во документ, или е додаден по првото преземање.
            $t->boolean('offered')->default(false);
            $t->boolean('gone')->default(false);            // избришан во ЕРП-от
            // Повеќе записи од ЕРП-от смеат да водат кон еден наш (ист ЕДБ двапати внесен таму).
            $t->unsignedBigInteger('local_id')->nullable();
            $t->char('imported_hash', 64)->nullable();
            $t->json('imported_data')->nullable();
            $t->timestamp('imported_at')->nullable();
            $t->timestamp('skipped_at')->nullable();
            $t->timestamps();
            $t->unique(['firm_id', 'kind', 'external_id']);
            $t->index(['firm_id', 'kind', 'local_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_records');
        Schema::dropIfExists('erp_connections');
        Schema::dropIfExists('items');
        Schema::table('partners', fn (Blueprint $t) => $t->dropColumn('full_name'));
    }
};
