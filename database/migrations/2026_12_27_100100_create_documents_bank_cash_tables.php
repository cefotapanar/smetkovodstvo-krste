<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Документи (рачни и од ЕРП-от, ист облик), банка, благајна, курсна листа и
 | налози за плаќање.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Една табела за сите документи што се контираат. Рачна фактура и
        // документ од ЕРП-от се ист запис — инаку би имало два патa до истиот налог.
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('kind', 30);
            $t->string('source', 10)->default('manual');      // manual | erp | file
            $t->string('external_id', 60)->nullable();        // ид во ЕРП-от
            $t->unsignedInteger('version')->default(1);       // пратен пак по „Откажи книжење“
            $t->char('content_hash', 64)->nullable();
            $t->string('number', 50)->nullable();
            $t->date('date');
            $t->date('tax_date')->nullable();
            $t->date('due_date')->nullable();
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->json('partner_data')->nullable();             // како што стигнал, за спојување
            $t->char('currency', 3)->default('MKD');
            $t->decimal('rate', 14, 6)->default(1);
            $t->decimal('total', 15, 2)->default(0);
            $t->string('description', 500)->nullable();
            $t->json('data')->nullable();                     // готово/картичка, рафт и сл. по вид
            $t->string('status', 10)->default('new');         // new checked posted withdrawn ignored
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->foreignId('checked_by')->nullable()->constrained('users');
            $t->timestamp('checked_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['firm_id', 'source', 'kind', 'external_id']);
            $t->index(['firm_id', 'kind', 'date']);
            $t->index(['firm_id', 'status']);
        });

        Schema::create('document_rows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('row_no');
            $t->string('code', 20)->nullable();               // goods, service, expense, asset…
            $t->string('description', 500)->nullable();
            $t->foreignId('account_id')->nullable()->constrained();
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->foreignId('cost_center_id')->nullable()->constrained();
            $t->foreignId('tax_code_id')->nullable()->constrained();
            $t->string('side', 1)->nullable();                // D | P — кај слободни пресметки
            $t->decimal('base', 15, 2)->default(0);
            $t->decimal('vat', 15, 2)->default(0);
            $t->decimal('cost', 15, 2)->default(0);           // набавна вредност
            $t->decimal('shelf', 15, 2)->default(0);          // вредност по МПЦ со ДДВ
            $t->decimal('shelf_vat', 15, 2)->default(0);      // вкалкулиран ДДВ во неа
            $t->string('stock', 10)->nullable();              // wholesale | retail
            $t->unsignedBigInteger('match_line_id')->nullable(); // отворена ставка што се затвора
            $t->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('name');
            $t->string('number', 34);
            $t->string('bank')->nullable();
            $t->char('currency', 3)->default('MKD');
            $t->foreignId('account_id')->constrained();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['firm_id', 'number']);
        });

        Schema::create('bank_statements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->foreignId('bank_account_id')->constrained();
            $t->string('number', 20);
            $t->date('date');
            $t->unsignedSmallInteger('year');
            $t->decimal('opening', 15, 2)->default(0);
            $t->decimal('closing', 15, 2)->default(0);
            $t->decimal('rate', 14, 6)->default(1);
            $t->string('source', 10)->default('manual');
            $t->string('status', 10)->default('new');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['bank_account_id', 'year', 'number']);
            $t->index(['firm_id', 'date']);
        });

        Schema::create('bank_statement_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('line_no');
            $t->string('direction', 3);                       // in | out
            $t->decimal('amount', 15, 2);
            $t->foreignId('account_id')->nullable()->constrained();
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->foreignId('cost_center_id')->nullable()->constrained();
            $t->string('doc_number', 50)->nullable();
            $t->unsignedBigInteger('match_line_id')->nullable();
            $t->string('purpose', 500)->nullable();
            $t->string('code', 10)->nullable();
            $t->string('cp_name')->nullable();
            $t->string('cp_account', 34)->nullable();
            $t->string('reference', 60)->nullable();
            $t->timestamps();
        });

        // Правила: „во описот има ПРОВИЗИЈА → 446“. Редоследот е редоследот на проверка.
        Schema::create('bank_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('direction', 3)->nullable();
            $t->string('field', 10)->default('purpose');      // purpose name code account
            $t->string('contains', 100);
            $t->foreignId('account_id')->nullable()->constrained();
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->unsignedSmallInteger('sort')->default(100);
            $t->timestamps();
        });

        Schema::create('partner_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->foreignId('partner_id')->constrained()->cascadeOnDelete();
            $t->string('number', 34);
            $t->timestamps();
            $t->unique(['firm_id', 'number']);
        });

        Schema::table('partners', function (Blueprint $t) {
            $t->string('email', 150)->nullable();
            $t->string('phone', 60)->nullable();
            $t->string('contact')->nullable();
            $t->unsignedSmallInteger('payment_days')->nullable();
            $t->boolean('is_person')->default(false);
            $t->boolean('is_related')->default(false);        // поврзано друштво → 11x/21x
        });

        Schema::create('cash_desks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('name');
            $t->foreignId('account_id')->constrained();
            // Благајнички максимум — го пропишува фирмата со свој акт (чл. 20 ЗПП).
            $t->decimal('cash_limit', 15, 2)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('cash_vouchers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->foreignId('cash_desk_id')->constrained();
            $t->string('direction', 3);                       // in = уплатница, out = исплатница
            $t->unsignedSmallInteger('year');
            $t->unsignedInteger('number');
            $t->date('date');
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->string('person')->nullable();
            $t->foreignId('account_id')->constrained();
            $t->foreignId('cost_center_id')->nullable()->constrained();
            $t->unsignedBigInteger('match_line_id')->nullable();
            $t->string('doc_number', 50)->nullable();
            $t->decimal('amount', 15, 2);
            $t->string('description', 255);
            $t->string('status', 10)->default('new');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['cash_desk_id', 'year', 'direction', 'number'], 'cash_vouchers_no_unique');
            $t->index(['firm_id', 'date']);
        });

        Schema::create('exchange_rates', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->char('currency', 3);
            $t->decimal('rate', 14, 6);                       // денари за 1 единица
            $t->string('source', 10)->default('nbrm');
            $t->timestamps();
            $t->unique(['date', 'currency']);
        });

        Schema::create('payment_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('form', 4)->default('PP30');           // PP30 | PP50 | PP53
            $t->date('date');
            $t->foreignId('bank_account_id')->nullable()->constrained();
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->string('recipient');
            $t->string('recipient_place')->nullable();
            $t->string('recipient_account', 34);
            $t->string('recipient_bank')->nullable();
            $t->decimal('amount', 15, 2);
            $t->string('purpose', 255);
            $t->string('code', 10)->nullable();               // шифра на плаќање
            $t->string('reference_debit', 40)->nullable();    // повикување на број (задолжување)
            $t->string('reference_credit', 40)->nullable();
            // ПП50/ПП53 — уплата кон буџет
            $t->string('budget_account', 34)->nullable();     // уплатна/трезорска сметка
            $t->string('budget_code', 20)->nullable();        // приходна шифра и програма
            $t->string('period', 20)->nullable();
            $t->string('source', 40)->nullable();             // „payroll:12“, „line:884“
            $t->string('status', 10)->default('new');         // new | sent
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['firm_id', 'date']);
        });
    }

    public function down(): void
    {
        foreach (['payment_orders', 'exchange_rates', 'cash_vouchers', 'cash_desks', 'partner_accounts', 'bank_rules',
            'bank_statement_lines', 'bank_statements', 'bank_accounts', 'document_rows', 'documents'] as $x) {
            Schema::dropIfExists($x);
        }
        Schema::table('partners', fn (Blueprint $t) => $t->dropColumn(['email', 'phone', 'contact', 'payment_days', 'is_person', 'is_related']));
    }
};
