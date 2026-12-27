<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Заеднички работи за сите модули: параметри и даночни шифри со ДАТУМ
 | (законот се менува — старите пресметки мора да останат исти), ДДВ записи,
 | конта по вид документ, прилози и дневник на дејства.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parameters', function (Blueprint $t) {
            $t->id();
            // NULL = законски, за сите фирми; со фирма = нејзина сопствена вредност.
            $t->foreignId('firm_id')->nullable()->constrained();
            $t->string('key', 60);
            $t->string('value', 500)->nullable();
            $t->date('valid_from');
            $t->string('note', 500)->nullable();
            // false = претпоставка на програмата, чека потврда (екран „За потврда“).
            $t->boolean('confirmed')->default(false);
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['key', 'valid_from']);
        });

        Schema::create('tax_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 8)->unique();
            $t->string('name');
            $t->string('direction', 3);            // out | in | rev (обврската ја пресметува примателот)
            $t->decimal('rate', 5, 2)->default(0);
            // Полињата во ДДВ-04. Кај „rev“ истиот износ оди и во пресметан и во претходен.
            $t->unsignedTinyInteger('out_base')->nullable();
            $t->unsignedTinyInteger('out_vat')->nullable();
            $t->unsignedTinyInteger('in_base')->nullable();
            $t->unsignedTinyInteger('in_vat')->nullable();
            $t->boolean('deductible')->default(true);
            $t->date('valid_from')->nullable();
            $t->date('valid_to')->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        // ДДВ записите се ДЕЛ од налогот: се книжат, сторнираат и заклучуваат со него.
        Schema::create('vat_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('line_no');
            $t->foreignId('tax_code_id')->constrained();
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->string('doc_number', 50)->nullable();
            $t->date('doc_date')->nullable();
            // Период на ДДВ — датумот на прометот/приемот, не нужно датумот на налогот.
            $t->date('tax_date');
            $t->decimal('base', 15, 2)->default(0);
            $t->decimal('vat', 15, 2)->default(0);
            $t->string('description')->nullable();
            $t->timestamps();
            $t->index(['firm_id', 'tax_date']);
        });

        Schema::table('journal_entries', function (Blueprint $t) {
            // Од каде настанал налогот (документ, извод, плата…). NULL = рачен.
            $t->string('source_type', 30)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->index(['source_type', 'source_id']);
        });

        Schema::table('journal_lines', function (Blueprint $t) {
            // Девизен износ (должи − побарува) за курсни разлики.
            $t->char('currency', 3)->nullable();
            $t->decimal('fc_amount', 15, 2)->nullable();
        });

        Schema::create('posting_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('kind', 30);
            $t->string('slot', 30);
            $t->string('account_code', 8);
            $t->boolean('confirmed')->default(false);
            $t->string('note')->nullable();
            $t->timestamps();
            $t->unique(['firm_id', 'kind', 'slot']);
        });

        Schema::create('attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('owner_type', 30);
            $t->unsignedBigInteger('owner_id');
            $t->string('name');
            $t->string('mime', 100);
            $t->unsignedInteger('size');
            $t->char('sha256', 64);
            $t->string('path');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['firm_id', 'owner_type', 'owner_id']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->nullable()->constrained();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('action', 40);
            $t->string('subject', 40)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('summary', 500)->nullable();
            $t->json('data')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['firm_id', 'created_at']);
            $t->index(['subject', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'attachments', 'posting_accounts', 'vat_entries', 'tax_codes', 'parameters'] as $x) {
            Schema::dropIfExists($x);
        }
        Schema::table('journal_lines', fn (Blueprint $t) => $t->dropColumn(['currency', 'fc_amount']));
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->dropIndex(['source_type', 'source_id']);
            $t->dropColumn(['source_type', 'source_id']);
        });
    }
};
