<?php

namespace App\Resursi;

use App\Exceptions\DocumentLocked;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankStatementFile;
use App\Models\User;
use App\Moduli\Banka;
use App\Moduli\Knizi;
use App\Moduli\Krste;
use App\Moduli\KrsteIzvodi;
use App\Moduli\Kursevi;
use App\Moduli\Trosoci;
use App\Support\Money;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Izvod extends Resurs
{
    public string $permission = 'bank';

    public string $model = BankStatement::class;

    public array $actions = ['preview', 'post', 'return'];

    public array $collectionActions = ['import', 'post'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with(['bankAccount', 'entry.type', 'rows']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $this->period($q, $r)->when($r->query('bank_account_id'), fn ($b, $v) => $b->where('bank_account_id', (int) $v))
            ->when($r->query('status'), fn ($b, $v) => $b->where('status', $v === 'open' ? 'new' : $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => $w->where('number', $v)
                ->orWhereHas('rows', fn ($x) => $x->where(fn ($y) => Transliterator::bara($y, $v, ['purpose', 'cp_name'])))))
            ->orderByDesc('date')->orderByDesc('id');
    }

    public function filters(Request $r): array
    {
        return ['bank_accounts' => BankAccount::ofFirm()->orderBy('name')->get()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'number' => $b->number, 'currency' => $b->currency])->all()];
    }

    public function rules(Request $r, ?Model $m): array
    {
        return [
            'bank_account_id' => ['required', 'integer', $this->own('bank_accounts')], 'number' => ['required', 'string', 'max:20'],
            'date' => $this->date(true), 'opening' => $this->money(true), 'closing' => $this->money(true), 'rate' => ['nullable', 'numeric', 'gt:0'],
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*.direction' => ['required', Rule::in(['in', 'out'])],
            'rows.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'rows.*.account_id' => ['nullable', 'integer', $this->own('accounts')],
            'rows.*.partner_id' => ['nullable', 'integer', $this->own('partners')],
            'rows.*.cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')],
            'rows.*.match_line_id' => ['nullable', 'integer'],
            'rows.*.doc_number' => ['nullable', 'string', 'max:50'], 'rows.*.purpose' => ['nullable', 'string', 'max:500'],
            'rows.*.code' => ['nullable', 'string', 'max:10'], 'rows.*.cp_name' => ['nullable', 'string', 'max:255'],
            'rows.*.cp_account' => ['nullable', 'string', 'max:34'], 'rows.*.reference' => ['nullable', 'string', 'max:60'],
            'rows.*.netted' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['bank_account_id' => 'банкарска сметка', 'number' => 'број на извод', 'date' => 'датум', 'opening' => 'почетна состојба', 'closing' => 'крајна состојба',
            'rows' => 'ставки', 'rows.*.amount' => 'износ', 'rows.*.direction' => 'насока', 'rows.*.account_id' => 'конто', 'rows.*.partner_id' => 'клиент'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        if ($m && $m->status === 'new') {
            Banka::proveriOriginal($m, $data);
            isset($data['rows']) && $data['rows'] = Banka::soValuta($m, $data['rows']);
        }

        return Banka::save($this->firm(), $u, $data, $m);
    }

    public function delete(Model $m): void
    {
        Krste::izbrishan($this->firm(), KrsteIzvodi::VID, $m->id);
        DB::transaction(function () use ($m) {
            Trosoci::bezIzvod($m);
            $m->delete();
        });
    }

    public function row(Model $m): array
    {
        $banka = $m->rows->where('netted', false);
        $in = $banka->where('direction', 'in')->sum(fn ($x) => Money::cents($x->amount));
        $out = $banka->where('direction', 'out')->sum(fn ($x) => Money::cents($x->amount));

        return ['id' => $m->id, 'bank_account_id' => $m->bank_account_id, 'bank_account' => $m->bankAccount->name, 'currency' => $m->bankAccount->currency,
            'number' => $m->number, 'date' => self::d($m->date), 'opening' => (float) $m->opening, 'closing' => (float) $m->closing, 'rate' => (float) $m->rate,
            'in' => Money::out($in), 'out' => Money::out($out), 'difference' => Money::out(Banka::razlika($m)),
            'unassigned' => $m->rows->whereNull('account_id')->count(), 'source' => $m->source, 'status' => $m->status,
            'status_label' => $m->status === 'posted' ? 'Прокнижен' : 'Непрокнижен', 'entry' => self::nalog($m)];
    }

    public function full(Model $m): array
    {
        $m->load(['rows.account', 'rows.partner', 'rows.costCenter']);
        $banka = Banka::odBanka($m) ? Banka::poBanka($m, $m->rows->map(fn ($x) => $x->only(Banka::RED))->values()->all()) : null;

        // `from_bank` = полињата од банката се само за гледање; `bank_line` = од која ставка на банката е редот.
        return $this->row($m) + ['from_bank' => Banka::odBanka($m), 'rate_note' => $m->bankAccount->currency === 'MKD' ? null : Kursevi::opis($m->bankAccount->currency, (float) $m->rate, substr((string) $m->date, 0, 10)),
            'expenses' => Trosoci::na($m->firm_id, $m->id)->map(fn ($d) => ['id' => $d->id, 'number' => $d->number, 'description' => $d->description, 'total' => (float) $d->total, 'status' => $d->status, 'note' => Trosoci::cheka($d)])->all(),
            'original' => BankStatementFile::ima() ? ($m->original ? ['name' => $m->original->name] : null) : null, 'rows' => $m->rows->values()->map(fn ($x, $i) => [
            'bank_line' => $banka[$i] ?? null, 'direction' => $x->direction, 'amount' => (float) $x->amount, 'account_id' => $x->account_id, 'account' => self::konto($x->account),
            'partner_id' => $x->partner_id, 'partner' => self::partner($x->partner), 'cost_center_id' => $x->cost_center_id, 'cost_center' => $x->costCenter?->name,
            'doc_number' => $x->doc_number, 'match_line_id' => $x->match_line_id, 'purpose' => $x->purpose, 'code' => $x->code,
            'cp_name' => $x->cp_name, 'cp_account' => $x->cp_account, 'reference' => $x->reference, 'netted' => $x->netted,
            'currency' => $x->currency, 'fc_amount' => $x->fc_amount === null ? null : (float) $x->fc_amount,
        ])->all()];
    }

    public function name(Model $m): string
    {
        return "Извод {$m->number}/{$m->year}";
    }

    public function doPreview(BankStatement $s): array
    {
        return Knizi::pregled($this->firm(), Banka::stavki($s));
    }

    public function doPost(BankStatement $s, Request $r): BankStatement
    {
        Banka::post($s, $r->user());

        return $s->fresh();
    }

    /** Назад во Крсте: прокнижениот се сторнира, таму се отклучува и пак се нуди; тука изводот го нема. */
    public function doReturn(BankStatement $s, Request $r): array
    {
        Krste::vrati($s, $r->user());

        return ['message' => 'Изводот е вратен во Крсте.'];
    }

    /** Повеќе изводи по датум; што не може, се кажува и останатите продолжуваат. */
    public function allPost(Request $r): array
    {
        $ids = $r->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $site = BankStatement::ofFirm()->with('rows')->where('status', 'new')->whereIn('id', $ids)->orderBy('date')->orderBy('id')->get();
        $o = Banka::postSite($site, $r->user());
        $ok = count($o['nalozi']);
        $greshki = $site->filter(fn ($s) => isset($o['greshki'][$s->id]))->map(fn ($s) => ['id' => $s->id, 'label' => $this->name($s),
            'message' => ($e = $o['greshki'][$s->id]) instanceof ValidationException ? $e->validator->errors()->first() : $e->getMessage()])->values()->all();

        return ['message' => "Прокнижени: {$ok}".($greshki ? ', непрокнижени: '.count($greshki) : '').'.'.($o['cheka'] ? ' Трошоци што чекаат ('.count($o['cheka']).'): '.implode('; ', array_slice($o['cheka'], 0, 5)).'.' : ''), 'posted' => $ok, 'errors' => $greshki];
    }

    public function allImport(Request $r): array
    {
        // `content` = оригиналните бајти (base64) — така се чуваат. `raw` е текстот од програмите пред 1.8.0.
        $d = $r->validate(['raw' => ['required_without:content', 'nullable', 'string', 'max:3000000'], 'content' => ['nullable', 'string', 'max:4000000'], 'name' => ['nullable', 'string', 'max:255']], [], ['raw' => 'датотека']);
        $bajti = isset($d['content']) ? base64_decode($d['content'], true) : $d['raw'];
        if ($bajti === false) {
            throw ValidationException::withMessages(['content' => 'Датотеката не стигна цела.']);
        }
        $o = Banka::uvezi($this->firm(), $r->user(), $bajti, $d['name'] ?? null);

        return $o + ['message' => 'Увезени изводи: '.count($o['created']).($o['skipped'] ? ', прескокнати: '.count($o['skipped']) : '').'.'];
    }
}
