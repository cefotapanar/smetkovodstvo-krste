<?php

namespace App\Resursi;

use App\Exceptions\DocumentLocked;
use App\Models\CashDesk;
use App\Models\CashVoucher;
use App\Models\User;
use App\Moduli\Blagajna;
use App\Moduli\Knizi;
use App\Support\Money;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BlagajnickiNalog extends Resurs
{
    public string $permission = 'cash';

    public string $model = CashVoucher::class;

    public array $collectionActions = ['post-day', 'preview-day'];

    public function query(Request $r): Builder
    {
        return parent::query($r)->with(['desk', 'partner', 'account', 'costCenter', 'entry.type']);
    }

    public function filter(Builder $q, Request $r): Builder
    {
        return $this->period($q, $r)->when($r->query('cash_desk_id'), fn ($b, $v) => $b->where('cash_desk_id', (int) $v))
            ->when($r->query('status'), fn ($b, $v) => $b->where('status', $v === 'open' ? 'new' : $v))
            ->when($r->query('direction'), fn ($b, $v) => $b->where('direction', $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => Transliterator::bara($w, $v, ['description', 'person'])->orWhere('number', $v)))
            ->orderByDesc('date')->orderByDesc('id');
    }

    public function filters(Request $r): array
    {
        $den = now()->toDateString();

        return ['cash_desks' => CashDesk::ofFirm()->where('is_active', true)->orderBy('name')->get()->map(function ($d) use ($den) {
            $s = Blagajna::sostojba($d, $den);
            $max = $d->cash_limit === null ? null : Money::cents($d->cash_limit);

            return ['id' => $d->id, 'name' => $d->name, 'balance' => Money::out($s), 'cash_limit' => $max === null ? null : Money::out($max), 'over_limit' => $max !== null && $s > $max];
        })->all()];
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['cash_desk_id' => ['required', 'integer', $this->own('cash_desks')], 'direction' => ['required', Rule::in(['in', 'out'])], 'date' => $this->date(true),
            'partner_id' => ['nullable', 'integer', $this->own('partners')], 'person' => ['nullable', 'string', 'max:255'],
            'account_id' => ['required', 'integer', $this->own('accounts')], 'cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')],
            'match_line_id' => ['nullable', 'integer'], 'doc_number' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'], 'description' => ['required', 'string', 'max:255']];
    }

    public function attributes(): array
    {
        return ['cash_desk_id' => 'благајна', 'direction' => 'вид', 'date' => 'датум', 'partner_id' => 'клиент', 'account_id' => 'конто', 'amount' => 'износ', 'description' => 'опис'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        if ($m && $m->status !== 'new') {
            throw new DocumentLocked('Прокнижена е — прво сторнирај го налогот.');
        }
        $god = (int) substr($data['date'], 0, 4);
        $m ??= new CashVoucher(['firm_id' => $this->firm()->id, 'created_by' => $u->id]);
        $noviot = ! $m->exists || (int) $m->year !== $god || $m->direction !== $data['direction'] || (int) $m->cash_desk_id !== (int) $data['cash_desk_id'];
        $m->fill($data);
        $m->year = $god;
        if ($noviot) {
            $m->number = Blagajna::sledenBroj(CashDesk::findOrFail($m->cash_desk_id), $god, $m->direction);
        }
        $m->save();

        return $m;
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'cash_desk_id' => $m->cash_desk_id, 'cash_desk' => $m->desk->name, 'direction' => $m->direction,
            'direction_label' => $m->direction === 'in' ? 'Уплатница' : 'Исплатница', 'number' => $m->number, 'year' => $m->year, 'date' => self::d($m->date),
            'partner_id' => $m->partner_id, 'partner' => self::partner($m->partner), 'person' => $m->person, 'account_id' => $m->account_id, 'account' => self::konto($m->account),
            'cost_center_id' => $m->cost_center_id, 'cost_center' => $m->costCenter?->name, 'match_line_id' => $m->match_line_id, 'doc_number' => $m->doc_number,
            'amount' => (float) $m->amount, 'description' => $m->description, 'status' => $m->status,
            'status_label' => $m->status === 'posted' ? 'Прокнижена' : 'Непрокнижена', 'entry' => self::nalog($m)];
    }

    public function name(Model $m): string
    {
        return ($m->direction === 'in' ? 'Уплатница ' : 'Исплатница ').$m->number.'/'.$m->year;
    }

    private function den(Request $r): array
    {
        return $r->validate(['cash_desk_id' => ['required', 'integer', $this->own('cash_desks')], 'date' => $this->date(true)], [], $this->attributes());
    }

    public function allPreviewDay(Request $r): array
    {
        $d = $this->den($r);
        $desk = CashDesk::findOrFail($d['cash_desk_id']);

        return Knizi::pregled($this->firm(), Blagajna::stavki($desk, CashVoucher::where('cash_desk_id', $desk->id)->where('date', $d['date'])->where('status', 'new')->orderBy('direction')->orderBy('number')->get()));
    }

    public function allPostDay(Request $r): array
    {
        $d = $this->den($r);
        $e = Blagajna::knizi(CashDesk::findOrFail($d['cash_desk_id']), $d['date'], $r->user());

        return ['message' => 'Благајната за денот е прокнижена: '.$e->loadMissing('type')->label().'.', 'entry_id' => $e->id];
    }
}
