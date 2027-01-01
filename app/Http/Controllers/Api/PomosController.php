<?php

namespace App\Http\Controllers\Api;

use App\Actions\Ledger\OpenItems;
use App\Actions\Journal\EntryRules;
use App\Models\Account;
use App\Models\BankAccount;
use App\Moduli\Kursevi;
use App\Models\BankStatement;
use App\Models\CashDesk;
use App\Models\CashVoucher;
use App\Models\CostCenter;
use App\Models\Document;
use App\Models\Filing;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\Parameter;
use App\Models\Partner;
use App\Models\PostingAccount;
use App\Moduli\Blagajna;
use App\Moduli\Ddv;
use App\Moduli\Konta;
use App\Moduli\Krste;
use App\Moduli\Naplata;
use App\Moduli\Obrasci;
use App\Models\User;
use App\Projekt\ProjectItem;
use App\Projekt\ProjectSync;
use App\Projekt\ProjektController;
use App\Support\Money;
use App\Support\Transliterator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Избирачи (конто, клиент, место, отворена ставка), Почетна и „За потврда“.
 *
 * Избирачите ги смее секој со пристап до фирмата: кој внесува извод мора да
 * избере конто и кога нема право да го МЕНУВА контниот план.
 */
class PomosController extends ApiController
{
    public function accounts(Request $r): JsonResponse
    {
        $q = trim((string) $r->query('q'));
        $firm = Firm::current();
        $a = Account::where('firm_id', $firm->id)->where('is_active', true)
            ->when($q !== '', fn ($b) => ctype_digit($q) ? $b->where('code', 'like', $q.'%') : $b->where(fn ($w) => Transliterator::bara($w, $q, ['name'])))
            ->when($r->query('id'), fn ($b, $v) => $b->where('id', (int) $v))
            ->whereRaw('LENGTH(code) >= 3')
            ->orderBy('code')->get(['id', 'code', 'name', 'needs_partner', 'needs_cost_center']);
        // Само конта на кои се книжи: синтетика со своја аналитика не се нуди.
        $soAnalitika = EntryRules::codesWithChildren($firm->id);
        $a = $a->reject(fn ($x) => isset($soAnalitika[$x->code]))->take($r->query('all') ? 5000 : 60)->values();

        return response()->json(['data' => $a->map(fn ($x) => ['id' => $x->id, 'code' => $x->code, 'name' => $x->name, 'needs_partner' => (bool) $x->needs_partner, 'needs_cost_center' => (bool) $x->needs_cost_center])->all()]);
    }

    public function partners(Request $r): JsonResponse
    {
        $q = trim((string) $r->query('q'));

        return response()->json(['data' => Partner::ofFirm()->where('is_active', true)->baraj($q)
            ->orderBy('name')->limit(60)->get()->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'tax_id' => $p->tax_id, 'city' => $p->city, 'payment_days' => $p->payment_days, 'country' => $p->country])->all()]);
    }

    public function costCenters(): JsonResponse
    {
        return response()->json(['data' => CostCenter::ofFirm()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->toArray()]);
    }

    /** Отворени ставки на клиентот — за врзување уплата со фактура. */
    public function openItems(Request $r, OpenItems $items): JsonResponse
    {
        $d = $r->validate(['partner_id' => ['required', 'integer'], 'account_id' => ['nullable', 'integer']]);
        $p = Partner::ofFirm()->findOrFail($d['partner_id']);

        return response()->json(['data' => $items->list(Firm::current(), $p->id, isset($d['account_id']) ? (int) $d['account_id'] : null, false)]);
    }

    /** Курсот за денот, со изворот — формата го покажува пред зачувување. Нема → `rate: null`, не грешка. */
    public function rate(Request $r): JsonResponse
    {
        $d = $r->validate(['currency' => ['required', 'string', 'size:3', 'alpha'], 'date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01']]);
        $v = strtoupper($d['currency']);
        $k = Kursevi::zaIliPovlechi($v, $d['date']);

        return response()->json(['rate' => $k, 'note' => $k === null ? 'нема курс за '.date('d.m.Y', strtotime($d['date'])).' — внеси го рачно' : Kursevi::opis($v, $k, $d['date'])]);
    }

    public function home(Request $r): JsonResponse
    {
        $f = Firm::current();
        $u = $r->user();
        $sme = fn (string $k) => $u->hasPermission($k, $f);
        $denes = date('Y-m-d');
        $year = (int) date('Y');
        $o = ['firm' => $f->name, 'date' => $denes, 'cards' => [], 'todo' => [], 'deadlines' => self::rokovi($f, $denes), 'questions' => self::prasanja($u, true)];
        $kart = function (string $l, int|string $v, string $ekran, string $opis = '') use (&$o) {
            $o['cards'][] = ['label' => $l, 'value' => is_int($v) ? Money::out($v) : $v, 'screen' => $ekran, 'note' => $opis];
        };
        $rabota = function (string $l, int $n, string $ekran) use (&$o) {
            $n > 0 && $o['todo'][] = ['label' => $l, 'count' => $n, 'screen' => $ekran];
        };

        if ($sme('bank')) {
            foreach (BankAccount::ofFirm()->where('is_active', true)->orderBy('name')->get() as $b) {
                $s = BankStatement::where('bank_account_id', $b->id)->orderByDesc('date')->orderByDesc('id')->first();
                $kart($b->name, $s ? Money::cents($s->closing) : 0, 'izvodi', $s ? 'извод '.$s->number.' од '.date('d.m.Y', strtotime($s->date)).($b->currency !== 'MKD' ? ' · '.$b->currency : '') : 'нема извод');
            }
            $rabota('Изводи за книжење', BankStatement::ofFirm()->where('status', 'new')->count(), 'izvodi');
        }
        if ($sme('cash')) {
            foreach (CashDesk::ofFirm()->where('is_active', true)->get() as $d) {
                $s = Blagajna::sostojba($d, $denes);
                $nad = $d->cash_limit !== null && $s > Money::cents($d->cash_limit);
                $kart($d->name, $s, 'blagajna', $nad ? '⚠ над благајничкиот максимум' : 'во книги');
            }
            $rabota('Благајнички налози за книжење', CashVoucher::ofFirm()->where('status', 'new')->count(), 'blagajna');
        }
        if ($sme('cards')) {
            foreach (['receivable' => 'Побарувања', 'payable' => 'Обврски'] as $st => $l) {
                $s = Naplata::starosna($f, $st, $denes);
                $dosp = array_sum(array_map(fn ($x) => $x['total'] - $x['groups']['not_due'], $s));
                $kart($l, array_sum(array_column($s, 'total')), 'naplata', 'доспеано '.number_format($dosp / 100, 2, ',', '.'));
            }
        }
        if ($sme('reports')) {
            $kart("Резултат {$year}", Obrasci::rezultat($f, $year, true), 'izvestai', 'пред данок, прокнижено');
        }
        if ($sme('journal')) {
            $rabota('Нацрт-налози', JournalEntry::ofFirm()->where('status', 'draft')->count(), 'nalozi');
        }
        foreach (['invoices' => ['Фактури за книжење', ['prodazba', 'nabavka'], 'fakturi'], 'stock_docs' => ['Материјални документи за книжење', ['zaliha'], 'materijalno'], 'settlements' => ['Трошоци и пресметки за книжење', ['presmetki'], 'presmetki']] as $k => [$l, $g, $e]) {
            if ($sme($k)) {
                $rabota($l, Document::ofFirm()->where('source', '!=', 'erp')->whereIn('status', ['new', 'checked'])->whereIn('kind', array_merge(...array_map(\App\Moduli\Vidovi::vo(...), $g)))->count(), $e);
            }
        }
        if ($sme('inbox')) {
            $rabota('Во Сандаче од ЕРП', Document::ofFirm()->where('source', 'erp')->whereIn('status', ['new', 'checked'])->count(), 'sandace');
        }
        if ($sme('partners')) {
            $o['krste'] = Krste::sostojba($f);
        }
        if ($sme('setup')) {
            $rabota('Претпоставки за потврда', Parameter::where(fn ($q) => $q->whereNull('firm_id')->orWhere('firm_id', $f->id))->where('confirmed', false)->count(), 'za_potvrda');
        }

        return response()->json($o);
    }

    /** Законските рокови во наредните 45 дена. */
    private static function rokovi(Firm $f, string $denes): array
    {
        $r = [];
        $m0 = strtotime(date('Y-m-01', strtotime($denes)));
        for ($i = 0; $i < 3; $i++) {
            $m = strtotime("+$i month", $m0);
            $pred = strtotime('-1 month', $m);
            $r[] = [date('Y-m-10', $m), 'МПИН — плата за '.date('m/Y', $pred)];
            $r[] = [date('Y-m-15', $m), 'Аконтација на данок на добивка за '.date('m/Y', $pred)];
            if ($f->vat_period === 'month' || (int) date('n', $pred) % 3 === 0) {
                $p = Ddv::periodZa($f, date('Y-m-d', $pred));
                if (! Filing::where('firm_id', $f->id)->where('form', 'ddv04')->where('period', $p)->where('status', 'posted')->exists()) {
                    $r[] = [date('Y-m-25', $m), "ДДВ-04 за {$p}"];
                }
            }
            $g = (int) date('Y', $m);
            if ((int) date('n', $m) === 3) {
                $r[] = ["$g-03-15", 'Годишна сметка во ЦРСМ и даночен биланс за '.($g - 1).' (електронски)'];
            }
        }
        $do = date('Y-m-d', strtotime("$denes +45 days"));
        $r = array_filter($r, fn ($x) => $x[0] >= $denes && $x[0] <= $do);
        sort($r);

        return array_map(fn ($x) => ['date' => $x[0], 'label' => $x[1], 'days' => (int) round((strtotime($x[0]) - strtotime($denes)) / 86400)], array_values($r));
    }

    /** Сè што програмата го претпоставила додека не го потврди човек. */
    public function zaPotvrda(Request $r): JsonResponse
    {
        $f = Firm::current();
        $potvrdeni = PostingAccount::where('firm_id', $f->id)->where('confirmed', true)->get()->map(fn ($x) => $x->kind.'.'.$x->slot)->flip();
        $konta = [];
        foreach (Konta::DEFAULTS as $v => $s) {
            $n = count(array_filter(array_keys($s), fn ($k) => ! isset($potvrdeni["$v.$k"])));
            $n > 0 && $konta[] = ['kind' => $v, 'label' => Konta::VIDOVI[$v], 'open' => $n, 'total' => count($s)];
        }

        return response()->json([
            'parameters' => Parameter::where(fn ($q) => $q->whereNull('firm_id')->orWhere('firm_id', $f->id))->where('confirmed', false)->orderBy('key')->orderBy('valid_from')->get()
                ->map(fn ($p) => ['id' => $p->id, 'key' => $p->key, 'key_name' => \App\Moduli\LawData::PARAMETERS_IMINJA[$p->key] ?? $p->key, 'value' => $p->value, 'valid_from' => substr((string) $p->valid_from, 0, 10), 'note' => $p->note])->all(),
            'accounts'   => $konta,
            'questions'  => self::prasanja($r->user(), false),
        ]);
    }

    /** Прашањата од кодот и од почетната страница: своите прво, па по ред. `$samoMoi` = отворени што корисникот смее да ги одговори. */
    private static function prasanja(User $u, bool $samoMoi): array
    {
        ProjectSync::ifChanged();
        $strana = ProjektController::sideOf($u);

        return ProjectItem::with('comments.user', 'decider')->where('kind', 'question')->when($samoMoi, fn ($q) => $q->where('status', 'open'))->orderBy('sort')->orderBy('id')->get()
            ->filter(fn ($i) => ! $samoMoi || ProjektController::canDecide($u, $i))
            ->sortBy(fn ($i) => [$i->isDecided() ? 1 : 0, $i->side === $strana ? 0 : 1])->values()
            ->map(fn ($i) => [
                'id' => $i->id, 'side' => $i->side, 'side_name' => ProjectItem::SIDES[$i->side] ?? $i->side, 'phase' => $i->phase, 'title' => $i->title, 'body' => $i->body,
                'proposal' => $i->predlog(), 'can_answer' => ProjektController::canDecide($u, $i), 'answered' => $i->isDecided(),
                'answer' => $i->decision, 'answered_by' => $i->deciderName(), 'answered_at' => $i->decided_at?->format('Y-m-d'),
                'comments' => $i->comments->map(fn ($c) => ['user' => $c->user?->name, 'at' => $c->created_at->format('Y-m-d'), 'body' => $c->body])->all(),
            ])->all();
    }

    /** Оригиналната датотека од банката, непроменета. */
    public function izvodOriginal(int $id): \Illuminate\Http\Response
    {
        $s = \App\Models\BankStatement::ofFirm()->findOrFail($id);
        $o = \App\Models\BankStatementFile::ima() ? $s->original : null;
        abort_if($o === null, 404, 'Оригиналот од банката го нема.');

        return response($o->bajti(), 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => "attachment; filename=\"Izvod-{$s->year}-{$s->number}.txt\""]);
    }

    /** Одговор на прашање; без `body` = „✔ Потврди“ (така како што работи сега). */
    public function odgovori(Request $r, ProjectItem $item): JsonResponse
    {
        abort_unless(ProjektController::canDecide($r->user(), $item), 403, 'На ова прашање одговара другата страна.');
        $d = $r->validate(['body' => ['nullable', 'string', 'max:5000']]);
        $item->odgovori($r->user(), $d['body'] ?? null);

        return response()->json(['questions' => self::prasanja($r->user(), false)]);
    }

    public function otvoriPrasanje(Request $r, ProjectItem $item): JsonResponse
    {
        abort_unless(ProjektController::canDecide($r->user(), $item), 403, 'На ова прашање одговара другата страна.');
        $item->isDecided() && $item->otvoriPak($r->user());

        return response()->json(['questions' => self::prasanja($r->user(), false)]);
    }
}
