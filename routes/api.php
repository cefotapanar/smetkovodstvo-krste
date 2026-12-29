<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Middleware\EnsureClientVersion;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\JournalController;
use App\Http\Controllers\Api\LedgerController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\AppUpdateController;
use App\Http\Controllers\Api\IzvestajController;
use App\Http\Controllers\Api\ObrasciController;
use App\Http\Controllers\Api\PaketiController;
use App\Http\Controllers\Api\PomosController;
use App\Http\Controllers\Api\PrilogController;
use App\Http\Controllers\Api\ResursController;
use App\Http\Controllers\Api\KrsteController;
use App\Moduli\Krste;
use App\Resursi\Registar;
use App\Support\Paketi;
use Illuminate\Support\Facades\Route;

/*
 | API за локалната апликација — договорот е во API.md.
 | Нова рута прво се запишува таму, па дури потоа тука.
 |
 | Слоеви на заштита, по ред:
 |   auth:sanctum → active → (firm → permission:клуч) или super
 | Рута во рамки на фирма БЕЗ `firm` не смее да постои — `permission` тоа го фаќа.
 */

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('ping', [AuthController::class, 'ping'])->name('ping');
    Route::post('login', [AuthController::class, 'login'])->name('login')->middleware('throttle:10,1')->withoutMiddleware(EnsureClientVersion::class);

    // Објава на пакет од lokalna-app/build.py — со клуч, не со токен.
    Route::prefix('paketi/{app}')->whereIn('app', Paketi::APLIKACII)->middleware('throttle:paketi')->name('paketi.')->controller(PaketiController::class)->group(function () {
        Route::get('/', 'stanje')->name('stanje');
        Route::post('pochni', 'pochni')->name('pochni');
        Route::post('del', 'del')->name('del');
        Route::post('zavrshi', 'zavrshi')->name('zavrshi');
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        // ⚠ Без проверка на верзијата (и најавата): токму престарата апликација мора да може да се
        // најави и да ја симне новата — со 426 тука, 1.1.2 остана без излез (28.12.2026).
        Route::withoutMiddleware(EnsureClientVersion::class)->group(function () {
            Route::get('app/update', [AppUpdateController::class, 'update'])->name('app.update');
            Route::get('app/package', [AppUpdateController::class, 'package'])->name('app.package');
        });

        // ── Во рамки на фирма (X-Firm) ──────────────────────────────────────
        Route::middleware('firm')->group(function () {
            Route::get('firm', [AuthController::class, 'firm'])->name('firm');

            // Почетна и избирачи — секој со пристап до фирмата; деловите се по дозвола.
            Route::controller(PomosController::class)->group(function () {
                Route::get('home', 'home')->name('home');
                Route::get('lookup/accounts', 'accounts')->name('lookup.accounts');
                Route::get('lookup/partners', 'partners')->name('lookup.partners');
                Route::get('lookup/cost-centers', 'costCenters')->name('lookup.cost-centers');
                Route::get('lookup/open-items', 'openItems')->name('lookup.open-items');
                Route::get('lookup/rate', 'rate')->name('lookup.rate');
                Route::post('questions/{item}/answer', 'odgovori')->name('questions.answer');
                Route::post('questions/{item}/reopen', 'otvoriPrasanje')->name('questions.reopen');
                Route::get('confirmations', 'zaPotvrda')->middleware('permission:setup')->name('confirmations');
            });

            // ── Ресурси: еден облик за сите модули (App\Resursi\Registar) ───
            foreach (array_keys(Registar::SITE) as $kluc) {
                Route::middleware('permission:'.Registar::get($kluc)->permission)->prefix("r/{$kluc}")->name("r.{$kluc}.")->controller(ResursController::class)->group(function () use ($kluc) {
                    Route::get('/', 'index')->name('index')->defaults('resurs', $kluc);
                    Route::post('/', 'store')->name('store')->defaults('resurs', $kluc);
                    Route::post('-/{action}', 'all')->name('all')->defaults('resurs', $kluc);
                    Route::get('{id}', 'show')->whereNumber('id')->name('show')->defaults('resurs', $kluc);
                    Route::put('{id}', 'update')->whereNumber('id')->name('update')->defaults('resurs', $kluc);
                    Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy')->defaults('resurs', $kluc);
                    Route::post('{id}/{action}', 'action')->whereNumber('id')->name('action')->defaults('resurs', $kluc);
                });
            }

            // ── Извештаи, обрасци, прилози — дозволата е по извештај/образец ──
            Route::get('izvestai', [IzvestajController::class, 'index'])->name('izvestai.index');
            Route::get('izvestai/{key}', [IzvestajController::class, 'show'])->name('izvestai.show');
            Route::controller(ObrasciController::class)->group(function () {
                Route::get('forms/{form}', 'show')->whereIn('form', ['ddv04', 'bs', 'bu', 'de', 'db', 'dbvp'])->name('forms.show');
                Route::put('forms/{form}', 'set')->whereIn('form', ['ddv04', 'bs', 'bu', 'de', 'db', 'dbvp'])->name('forms.set');
                Route::post('forms/{form}/file', 'file')->whereIn('form', ['bs', 'bu', 'de', 'db', 'dbvp'])->name('forms.file');
                Route::middleware('permission:vat')->group(function () {
                    Route::get('vat/periods', 'vatPeriods')->name('vat.periods');
                    Route::post('vat/submit', 'vatSubmit')->name('vat.submit');
                });
                Route::middleware('permission:closing')->group(function () {
                    Route::get('closing/month', 'month')->name('closing.month');
                    Route::post('closing/month/step', 'step')->name('closing.step');
                    Route::get('closing/year', 'year')->name('closing.year');
                    Route::post('closing/year/{step}', 'yearStep')->whereIn('step', ['closing_tax', 'closing', 'opening', 'transfer'])->name('closing.year-step');
                });
                Route::post('exchange-differences', 'fx')->middleware('permission:bank')->name('fx');
                Route::middleware('permission:inbox')->prefix('connector')->name('connector.')->group(function () {
                    Route::post('documents', 'primi')->name('documents');
                    Route::post('withdraw', 'povleci')->name('withdraw');
                    Route::get('status', 'sostojba')->name('status');
                });
            });
            Route::get('bank-statements/{id}/original', [PomosController::class, 'izvodOriginal'])->whereNumber('id')->middleware('permission:bank')->name('bank-statements.original');
            Route::controller(PrilogController::class)->prefix('attachments')->name('attachments.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('{id}', 'show')->whereNumber('id')->name('show');
                Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
            });

            Route::middleware('permission:accounts')->group(function () {
                Route::get('accounts', [CatalogController::class, 'accounts'])->name('accounts.index');
                Route::get('accounts/{id}', [CatalogController::class, 'showAccount'])->whereNumber('id')->name('accounts.show');
                Route::post('accounts', [CatalogController::class, 'storeAccount'])->name('accounts.store');
                Route::put('accounts/{id}', [CatalogController::class, 'updateAccount'])->whereNumber('id')->name('accounts.update');
                Route::delete('accounts/{id}', [CatalogController::class, 'deleteAccount'])->whereNumber('id')->name('accounts.destroy');

                Route::get('cost-centers', [CatalogController::class, 'costCenters'])->name('cost-centers.index');
                Route::get('cost-centers/{id}', [CatalogController::class, 'showCostCenter'])->whereNumber('id')->name('cost-centers.show');
                Route::post('cost-centers', [CatalogController::class, 'storeCostCenter'])->name('cost-centers.store');
                Route::put('cost-centers/{id}', [CatalogController::class, 'updateCostCenter'])->whereNumber('id')->name('cost-centers.update');
                Route::delete('cost-centers/{id}', [CatalogController::class, 'deleteCostCenter'])->whereNumber('id')->name('cost-centers.destroy');
            });

            Route::middleware('permission:partners')->group(function () {
                Route::get('partners', [CatalogController::class, 'partners'])->name('partners.index');
                Route::get('partners/{id}', [CatalogController::class, 'showPartner'])->whereNumber('id')->name('partners.show');
                Route::post('partners', [CatalogController::class, 'storePartner'])->name('partners.store');
                Route::put('partners/{id}', [CatalogController::class, 'updatePartner'])->whereNumber('id')->name('partners.update');
                Route::delete('partners/{id}', [CatalogController::class, 'deletePartner'])->whereNumber('id')->name('partners.destroy');
            });

            // Празнење на книгите, само во пробниот период — App\Actions\System\Pocetok.
            Route::middleware('super')->controller(SystemController::class)->group(function () {
                Route::get('start-over', 'pocetok')->name('start-over');
                Route::post('start-over', 'isprazni')->name('start-over.run');
            });

            // Преземање од „Управник КРСТЕ“ (клиенти, артикли, документи) — App\Moduli\Krste.
            Route::prefix('krste')->name('krste.')->controller(KrsteController::class)->group(function () {
                Route::middleware('super')->group(function () {
                    Route::put('connection', 'connect')->name('connect');
                    Route::delete('connection', 'disconnect')->name('disconnect');
                });
                Route::middleware('permission:partners')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('refresh', 'refresh')->name('refresh');
                });
                // Шифрарниците се со дозволата за клиенти, документите со онаа за Сандаче.
                foreach (array_keys(Krste::VIDOVI) as $vid) {
                    Route::middleware('permission:'.Krste::dozvola($vid))->prefix($vid)->name("{$vid}.")->group(function () use ($vid) {
                        Route::get('/', 'records')->name('records')->defaults('kind', $vid);
                        Route::post('import', 'import')->name('import')->defaults('kind', $vid);
                        Route::post('skip', 'skip')->name('skip')->defaults('kind', $vid);
                    });
                }
            });

            Route::middleware('permission:journal')->group(function () {
                Route::get('journal-types', [CatalogController::class, 'journalTypes'])->name('journal-types.index');
                Route::get('journal', [JournalController::class, 'index'])->name('journal.index');
                Route::get('journal/{id}', [JournalController::class, 'show'])->whereNumber('id')->name('journal.show');
                Route::post('journal', [JournalController::class, 'store'])->name('journal.store');
                Route::put('journal/{id}', [JournalController::class, 'update'])->whereNumber('id')->name('journal.update');
                Route::delete('journal/{id}', [JournalController::class, 'destroy'])->whereNumber('id')->name('journal.destroy');
                Route::post('journal/{id}/post', [JournalController::class, 'post'])->whereNumber('id')->name('journal.post');
                Route::post('journal/{id}/storno', [JournalController::class, 'storno'])->whereNumber('id')->name('journal.storno');

                Route::post('open-items/match', [LedgerController::class, 'match'])->name('open-items.match');
                Route::delete('open-items/match/{id}', [LedgerController::class, 'unmatch'])->whereNumber('id')->name('open-items.unmatch');
            });

            Route::middleware('permission:closing')->group(function () {
                Route::get('periods', [LedgerController::class, 'periods'])->name('periods.index');
                Route::post('periods/lock', [LedgerController::class, 'lock'])->name('periods.lock');
                Route::post('periods/unlock', [LedgerController::class, 'unlock'])->name('periods.unlock');
            });

            Route::middleware('permission:cards')->group(function () {
                Route::get('open-items', [LedgerController::class, 'openItems'])->name('open-items.index');
                Route::get('cards/account/{id}', [LedgerController::class, 'accountCard'])->whereNumber('id')->name('cards.account');
                Route::get('cards/partner/{id}', [LedgerController::class, 'partnerCard'])->whereNumber('id')->name('cards.partner');
            });

            Route::middleware('permission:reports')->prefix('reports')->name('reports.')->group(function () {
                Route::get('trial-balance', [LedgerController::class, 'trialBalance'])->name('trial-balance');
                Route::get('journal-book', [LedgerController::class, 'journalBook'])->name('journal-book');
                Route::get('general-ledger', [LedgerController::class, 'generalLedger'])->name('general-ledger');
                Route::get('integrity', [LedgerController::class, 'integrity'])->name('integrity');
            });
        });

        // ── Систем — само главен администратор ─────────────────────────────
        Route::middleware('super')->prefix('system')->name('system.')->group(function () {
            Route::get('schema', [SystemController::class, 'schema'])->name('schema.status');
            Route::post('schema/migrate', [SystemController::class, 'migrate'])->name('schema.migrate');
            Route::post('schema/pause', [SystemController::class, 'pause'])->name('schema.pause');
            Route::post('schema/resume', [SystemController::class, 'resume'])->name('schema.resume');

            Route::get('backup/download', [SystemController::class, 'backup'])->name('backup');
            Route::get('attachments', [SystemController::class, 'attachments'])->name('attachments');
            Route::get('attachments/{id}', [SystemController::class, 'attachment'])->whereNumber('id')->name('attachments.show');

            Route::get('firms', [SystemController::class, 'firms'])->name('firms.index');
            Route::post('firms', [SystemController::class, 'storeFirm'])->name('firms.store');
            Route::put('firms/{firm}', [SystemController::class, 'updateFirm'])->name('firms.update');

            Route::get('roles', [SystemController::class, 'roles'])->name('roles.index');
            Route::post('roles', [SystemController::class, 'storeRole'])->name('roles.store');
            Route::put('roles/{role}', [SystemController::class, 'updateRole'])->name('roles.update');

            Route::get('users', [SystemController::class, 'users'])->name('users.index');
            Route::post('users', [SystemController::class, 'storeUser'])->name('users.store');
            Route::put('users/{user}', [SystemController::class, 'updateUser'])->name('users.update');
            Route::delete('users/{user}/devices/{token}', [SystemController::class, 'revokeDevice'])
                ->whereNumber('token')->name('users.devices.revoke');
        });
    });
});
