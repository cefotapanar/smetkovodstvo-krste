<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Основни средства, плати и затворање на година.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Групите и стапките од Уредбата 277/2019 (database/data/amortizacija_277_2019.php).
        Schema::create('depreciation_groups', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->decimal('rate', 5, 2);
            $t->timestamps();
        });

        Schema::create('fixed_assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('kind', 10)->default('asset');         // asset | small (ситен инвентар)
            $t->string('inv_no', 30);
            $t->string('name');
            $t->foreignId('depreciation_group_id')->nullable()->constrained();
            $t->foreignId('account_id')->constrained();       // набавна вредност
            $t->foreignId('acc_account_id')->nullable()->constrained('accounts'); // исправка
            $t->foreignId('expense_account_id')->nullable()->constrained('accounts');
            $t->foreignId('cost_center_id')->nullable()->constrained();
            $t->foreignId('partner_id')->nullable()->constrained(); // добавувач
            $t->string('doc_number', 50)->nullable();
            $t->date('acquired_at');
            $t->date('in_use_from')->nullable();              // оттука тече амортизацијата
            $t->decimal('cost', 15, 2);
            $t->decimal('residual', 15, 2)->default(0);
            $t->decimal('rate', 5, 2)->default(0);            // сметководствена стапка
            $t->decimal('tax_rate', 5, 2)->default(0);        // даночна (Уредба)
            // Состојба при пренос од стара евиденција.
            $t->date('opening_date')->nullable();
            $t->decimal('opening_accumulated', 15, 2)->default(0);
            $t->decimal('opening_tax_accumulated', 15, 2)->default(0);
            $t->string('location')->nullable();
            $t->string('person')->nullable();                 // реверс
            $t->string('serial_no', 80)->nullable();
            $t->string('note', 500)->nullable();
            $t->string('status', 10)->default('active');      // active | disposed
            $t->date('disposed_at')->nullable();
            $t->string('disposal_kind', 10)->nullable();      // sale | scrap | shortage
            $t->decimal('disposal_amount', 15, 2)->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained(); // налогот за отуѓување
            $t->timestamps();
            $t->unique(['firm_id', 'inv_no']);
        });

        Schema::create('depreciation_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->date('date_from');
            $t->date('date_to');
            $t->decimal('total', 15, 2)->default(0);
            $t->decimal('tax_total', 15, 2)->default(0);
            $t->string('status', 10)->default('new');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['firm_id', 'date_to']);
        });

        Schema::create('depreciation_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('depreciation_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('fixed_asset_id')->constrained();
            $t->unsignedSmallInteger('days');
            $t->decimal('rate', 5, 2);
            $t->decimal('amount', 15, 2);
            $t->decimal('tax_amount', 15, 2);
            $t->timestamps();
        });

        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('name');
            $t->string('embg', 13);
            $t->string('address')->nullable();
            $t->string('municipality', 5)->nullable();        // шифра за МПИН
            $t->string('bank_account', 34)->nullable();
            $t->string('bank')->nullable();
            $t->string('position')->nullable();
            $t->date('hired_at');
            $t->date('left_at')->nullable();
            $t->string('contract_no', 40)->nullable();
            $t->decimal('gross', 15, 2);                      // договорена бруто плата за полно време
            $t->decimal('weekly_hours', 5, 2)->default(40);
            $t->boolean('allowance')->default(true);          // лично ослободување кај овој работодавач
            $t->unsignedSmallInteger('prior_months')->default(0); // стаж пред фирмата (минат труд)
            $t->boolean('seniority')->default(true);          // додаток 0,5 % по година
            $t->boolean('production')->default(false);        // 420 наместо 421
            $t->string('mpin_codes', 200)->nullable();        // шифри за МПИН, кога се познати
            $t->foreignId('cost_center_id')->nullable()->constrained();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['firm_id', 'embg']);
        });

        Schema::create('payrolls', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->date('date');                                 // датум на книжење
            $t->date('pay_date')->nullable();
            $t->unsignedSmallInteger('hours');                // фонд на часови
            $t->json('params')->nullable();                   // стапките со кои е пресметана
            $t->decimal('gross', 15, 2)->default(0);
            $t->decimal('contributions', 15, 2)->default(0);
            $t->decimal('tax', 15, 2)->default(0);
            $t->decimal('net', 15, 2)->default(0);
            $t->string('status', 10)->default('new');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['firm_id', 'year', 'month']);
        });

        Schema::create('payroll_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained();
            $t->decimal('hours_work', 6, 2)->default(0);
            $t->decimal('hours_vacation', 6, 2)->default(0);
            $t->decimal('hours_sick', 6, 2)->default(0);       // боледување на товар на фирмата
            $t->decimal('sick_percent', 5, 2)->default(70);
            $t->decimal('hours_overtime', 6, 2)->default(0);
            $t->decimal('hours_unpaid', 6, 2)->default(0);
            $t->decimal('bonus', 15, 2)->default(0);           // додаток во бруто
            $t->decimal('gross', 15, 2)->default(0);
            $t->decimal('base', 15, 2)->default(0);            // основица за придонеси
            $t->decimal('pio', 15, 2)->default(0);
            $t->decimal('health', 15, 2)->default(0);
            $t->decimal('health_extra', 15, 2)->default(0);
            $t->decimal('unemployment', 15, 2)->default(0);
            $t->decimal('top_up', 15, 2)->default(0);          // придонес до најниска основица (товар на фирмата)
            $t->decimal('allowance', 15, 2)->default(0);
            $t->decimal('tax_base', 15, 2)->default(0);
            $t->decimal('tax', 15, 2)->default(0);
            $t->decimal('net', 15, 2)->default(0);
            $t->decimal('deductions', 15, 2)->default(0);      // забрани, кредити
            $t->string('deduction_note')->nullable();
            $t->decimal('payable', 15, 2)->default(0);
            $t->timestamps();
            $t->unique(['payroll_id', 'employee_id']);
        });

        // Рачно внесени износи во обрасците (БС, БУ, ДЕ, ДБ, ДДВ-04 поле 30…).
        Schema::create('statement_values', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->unsignedSmallInteger('year');
            $t->string('form', 10);
            $t->string('period', 10)->default('');             // „2027-03“ кај ДДВ-04
            $t->string('field', 10);
            $t->decimal('value', 18, 2)->nullable();
            $t->string('note')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['firm_id', 'year', 'form', 'period', 'field'], 'statement_values_unique');
        });

        // Поднесени обрасци — замрзната слика (тоа што е пратено во УЈП/ЦРМ).
        Schema::create('filings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->string('form', 10);
            $t->unsignedSmallInteger('year');
            $t->string('period', 10)->default('');
            $t->unsignedTinyInteger('version')->default(1);    // исправка = нова верзија
            $t->json('data');
            $t->string('app_version', 20)->nullable();
            $t->string('note')->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->string('status', 10)->default('posted');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['firm_id', 'form', 'year', 'period', 'version'], 'filings_unique');
        });

        // Чекорите на затворање: што е означено како проверено, од кого.
        Schema::create('closing_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('firm_id')->constrained();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month')->default(0);      // 0 = годишно
            $t->string('step', 40);
            $t->boolean('done')->default(true);
            $t->string('note', 500)->nullable();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->timestamps();
            $t->unique(['firm_id', 'year', 'month', 'step']);
        });
    }

    public function down(): void
    {
        foreach (['closing_steps', 'filings', 'statement_values', 'payroll_items', 'payrolls', 'employees',
            'depreciation_lines', 'depreciation_runs', 'fixed_assets', 'depreciation_groups'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
