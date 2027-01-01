<?php

namespace App\Resursi;

use App\Models\Account;
use App\Models\Document;
use App\Models\TaxCode;
use App\Models\User;
use App\Moduli\Dokumenti;
use App\Moduli\Knizi;
use App\Moduli\Kontiranje;
use App\Moduli\Krste;
use App\Moduli\Kursevi;
use App\Moduli\Raspored;
use App\Moduli\Trosoci;
use App\Moduli\Vidovi;
use App\Support\Money;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Документи по група (излезни, влезни, материјално, пресметки) и Сандаче (сите од ЕРП-от). */
class Dokument extends Resurs
{
    public string $model = Document::class;

    public array $actions = ['preview', 'post', 'check', 'ignore', 'restore', 'return', 'arrange'];

    public array $collectionActions = ['preview', 'post'];

    public function __construct(private ?string $grupa)
    {
        $this->permission = $grupa ? Vidovi::GRUPI[$grupa][1] : 'inbox';
        $this->canCreate = $grupa !== null;
    }

    public function query(Request $r): Builder
    {
        $q = parent::query($r)->with(['partner', 'entry.type', ...(Krste::ima() ? ['erpRecord'] : [])])->withCount(['rows as unset_count' => fn ($q) => $q->where('code', Raspored::NEMA)]);

        return $this->grupa ? $q->whereIn('kind', Vidovi::vo($this->grupa)) : $q->where('source', 'erp');
    }

    public function filter(Builder $q, Request $r): Builder
    {
        $this->period($q, $r);

        return $q->when($r->query('kind'), fn ($b, $v) => $b->where('kind', $v))
            ->when($r->query('status'), fn ($b, $v) => $v === 'open' ? $b->whereIn('status', ['new', 'checked']) : $b->where('status', $v))
            ->when($r->query('origin'), fn ($b, $v) => $b->whereHas('partner', fn ($p) => $v === 'foreign' ? $p->where('country', '!=', 'MK') : $p->where(fn ($w) => $w->where('country', 'MK')->orWhereNull('country'))))
            ->when($r->query('partner_id'), fn ($b, $v) => $b->where('partner_id', (int) $v))
            ->when(trim((string) $r->query('q')), fn ($b, $v) => $b->where(fn ($w) => Transliterator::bara($w, $v, ['number', 'description'])
                ->orWhereHas('partner', fn ($p) => $p->baraj($v))))
            ->orderByDesc('date')->orderByDesc('id');
    }

    public function meta(Builder $q, Request $r): array
    {
        return ['sum_total' => Money::out(Money::cents((clone $q)->reorder()->sum(DB::raw('total * rate'))))];
    }

    public function filters(Request $r): array
    {
        $vidovi = $this->grupa ? Vidovi::vo($this->grupa) : array_keys(Vidovi::SITE);

        return [
            'kinds' => array_map(fn ($k) => ['key' => $k, 'label' => Vidovi::label($k), 'group' => Vidovi::grupa($k),
                'rows' => array_map(fn ($s) => ['key' => $s, 'label' => Vidovi::STAVKI[$s]], Vidovi::SITE[$k][3])], $vidovi),
            'tax_codes' => self::danocni(),
            'statuses' => self::SOSTOJBI,
        ];
    }

    public const SOSTOJBI = ['new' => 'Нов', 'checked' => 'Проверен', 'posted' => 'Прокнижен', 'withdrawn' => 'Повлечен', 'ignored' => 'Игнориран'];

    public static function danocni(): array
    {
        return TaxCode::where('is_active', true)->orderBy('sort')->get()
            ->map(fn ($t) => ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'direction' => $t->direction, 'rate' => (float) $t->rate])->all();
    }

    public function rules(Request $r, ?Model $m): array
    {
        $vidovi = $this->grupa ? Vidovi::vo($this->grupa) : array_keys(Vidovi::SITE);
        $kind = $r->input('kind', $m?->kind);
        $stavki = Vidovi::SITE[$kind][3] ?? [];
        $partner = in_array($this->grupa, ['prodazba', 'nabavka'], true) ? 'required' : 'nullable';

        return [
            'kind' => ['required', Rule::in($vidovi)],
            'number' => [in_array($this->grupa, ['prodazba', 'nabavka'], true) ? 'required' : 'nullable', 'string', 'max:50'],
            'date' => $this->date(true), 'tax_date' => $this->date(), 'due_date' => $this->date(),
            'partner_id' => [$partner, 'integer', $this->own('partners')],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'rate' => ['nullable', 'numeric', 'gt:0'],
            'description' => ['nullable', 'string', 'max:500'],
            'data' => ['nullable', 'array'],
            'data.card' => $this->money(),
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.code' => ['required', Rule::in($stavki)],
            'rows.*.description' => ['nullable', 'string', 'max:500'],
            'rows.*.account_id' => ['nullable', 'integer', $this->own('accounts')],
            'rows.*.partner_id' => ['nullable', 'integer', $this->own('partners')],
            'rows.*.cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')],
            'rows.*.tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')],
            'rows.*.side' => ['nullable', Rule::in(['D', 'P'])],
            'rows.*.stock' => ['nullable', Rule::in(['wholesale', 'retail', 'material'])],
            'rows.*.match_line_id' => ['nullable', 'integer'],
            'rows.*.base' => $this->money(), 'rows.*.vat' => $this->money(), 'rows.*.cost' => $this->money(),
            'rows.*.shelf' => $this->money(), 'rows.*.shelf_vat' => $this->money(),
            'allow_duplicate' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['kind' => 'вид', 'number' => 'број', 'date' => 'датум', 'tax_date' => 'датум за ДДВ', 'due_date' => 'доспевање', 'partner_id' => 'клиент',
            'currency' => 'валута', 'rate' => 'курс', 'description' => 'опис', 'rows' => 'ставки', 'rows.*.code' => 'вид ставка', 'rows.*.account_id' => 'конто',
            'rows.*.tax_code_id' => 'даночна шифра', 'rows.*.base' => 'основица', 'rows.*.vat' => 'ДДВ', 'rows.*.cost' => 'набавна вредност',
            'rows.*.shelf' => 'малопродажна вредност', 'rows.*.shelf_vat' => 'вкалкулиран ДДВ', 'rows.*.partner_id' => 'клиент', 'rows.*.cost_center_id' => 'место на трошок'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        if (empty($data['allow_duplicate']) && ($d = Dokumenti::dvojnik($this->firm(), $data['kind'], $data['number'] ?? null, $data['partner_id'] ?? null, $m?->id))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['number' => "Документ со број {$d->number} веќе постои (".date('d.m.Y', strtotime(self::d($d->date))).'). Провери да не е двоен внес.']);
        }
        unset($data['allow_duplicate']);
        if ($m?->source === Trosoci::IZVOR) {
            $data['kind'] = $m->kind;       // по видот и бројот од Крсте се наоѓа кога ќе дојде следниот извод
        }
        $stapki = TaxCode::pluck('rate', 'id');
        foreach ($data['rows'] as &$red) {
            // ДДВ-то не е пратено → по стапката на шифрата; пратено (заокружено на фактурата) се почитува.
            if (($red['vat'] ?? null) === null && ! empty($red['tax_code_id'])) {
                $red['vat'] = Money::db((int) round(Money::cents($red['base'] ?? 0) * (float) $stapki[$red['tax_code_id']] / 100));
            }
        }
        unset($red);

        return Dokumenti::save($this->firm(), $u, $data, $m);
    }

    public function row(Model $m): array
    {
        return [
            'id' => $m->id, 'kind' => $m->kind, 'kind_label' => Vidovi::ime($m), 'source' => $m->source, 'external_id' => $m->external_id,
            'number' => $m->number, 'date' => self::d($m->date), 'tax_date' => self::d($m->tax_date), 'due_date' => self::d($m->due_date),
            'partner' => self::partner($m->partner) ?? ($m->partner_data ? ['id' => null] + $m->partner_data : null),
            'currency' => $m->currency, 'rate' => (float) $m->rate, 'total' => (float) $m->total, 'description' => $m->description,
            'status' => $m->status, 'status_label' => self::SOSTOJBI[$m->status] ?? $m->status, 'entry' => self::nalog($m),
            'erp_note' => $m->source === 'erp' ? Krste::zabeleshka($m) : ($m->status === 'ignored' ? null : Trosoci::cheka($m)),
            // Колку ставки чекаат „🏷 Распореди“
            'unset' => $m->source === 'erp' ? (int) ($m->unset_count ?? $m->rows()->where('code', Raspored::NEMA)->count()) : 0,
            'foreign' => ! in_array($m->partner?->country, ['MK', null, ''], true),
        ];
    }

    public function full(Model $m): array
    {
        $m->load(['rows.account', 'rows.partner', 'rows.taxCode', 'rows.costCenter', 'checker']);
        $r = $this->row($m);
        $r['data'] = $m->data ?? (object) [];
        $r['checked_by'] = $m->checker?->name;
        if ($m->currency !== 'MKD') {
            $r['rate_note'] = Kursevi::opis($m->currency, (float) $m->rate, Dokumenti::denZaKurs($m));
            $r['total_mkd'] = round((float) $m->total * (float) $m->rate, 2);
        }
        $r['rows'] = $m->rows->map(fn ($x) => [
            'id' => $x->id, 'code' => $x->code, 'code_label' => Vidovi::STAVKI[$x->code] ?? $x->code, 'description' => $x->description,
            'account_id' => $x->account_id, 'account' => self::konto($x->account), 'partner_id' => $x->partner_id, 'partner' => self::partner($x->partner),
            'cost_center_id' => $x->cost_center_id, 'cost_center' => $x->costCenter?->name, 'tax_code_id' => $x->tax_code_id, 'tax_code' => $x->taxCode?->code,
            'side' => $x->side, 'stock' => $x->stock, 'match_line_id' => $x->match_line_id,
            'base' => (float) $x->base, 'vat' => (float) $x->vat, 'cost' => (float) $x->cost, 'shelf' => (float) $x->shelf, 'shelf_vat' => (float) $x->shelf_vat,
        ])->all();

        return $r;
    }

    public function name(Model $m): string
    {
        return Vidovi::ime($m).' '.$m->number;
    }

    // ── дејства ─────────────────────────────────────────────────────────────

    public function doPreview(Document $d): array
    {
        $k = Kontiranje::za($d);

        return Knizi::pregled($this->firm(), $k['lines'], $k['vat']);
    }

    /** Преглед на налогот ПРЕД зачувување: истата патека, па враќање на трансакцијата. */
    public function allPreview(Request $r): array
    {
        $data = $r->validate($this->rules($r, null), [], $this->attributes());
        DB::beginTransaction();
        try {
            return $this->doPreview($this->save(['allow_duplicate' => true] + $data, $r->user(), null)->fresh());
        } finally {
            DB::rollBack();
        }
    }

    public function doPost(Document $d, Request $r): Document
    {
        Dokumenti::post($d, $r->user());

        return $d->fresh();
    }

    /** Повеќе одеднаш: секој своја трансакција — еден погрешен не ги враќа другите. */
    public function allPost(Request $r): array
    {
        $ids = $r->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $site = $this->query($r)->whereIn('id', $ids)->orderBy('date')->orderBy('id')->get();
        $o = Dokumenti::postSite($site, $r->user());
        $ok = count($o['nalozi']);
        $greshki = $site->filter(fn ($d) => isset($o['greshki'][$d->id]))
            ->map(fn ($d) => ['id' => $d->id, 'label' => $this->name($d), 'message' => $o['greshki'][$d->id]->getMessage()])->values()->all();

        return ['message' => "Прокнижени: {$ok}".($greshki ? ', непрокнижени: '.count($greshki) : '').'.', 'posted' => $ok, 'errors' => $greshki];
    }

    public function doCheck(Document $d, Request $r): Document
    {
        if ($d->status !== 'new') {
            throw new \App\Exceptions\DocumentLocked('Само нов документ се означува како проверен.');
        }
        // Проверен значи и дека може да се прокнижи — падне ли контирањето, се гледа сега.
        Kontiranje::za($d);
        $d->update(['status' => 'checked', 'checked_by' => $r->user()->id, 'checked_at' => now()]);

        return $d;
    }

    public function doIgnore(Document $d): Document
    {
        if (! in_array($d->status, ['new', 'checked'], true)) {
            throw new \App\Exceptions\DocumentLocked('Само непрокнижен документ може да се игнорира.');
        }
        $d->update(['status' => 'ignored']);

        return $d;
    }

    public function doRestore(Document $d): Document
    {
        if ($d->status !== 'ignored') {
            throw new \App\Exceptions\DocumentLocked('Документот не е игнориран.');
        }
        $d->update(['status' => 'new']);

        return $d;
    }

    /** Што е секоја ставка на преземена влезна фактура. Износите се од Крсте и тука не се менуваат. */
    public function doArrange(Document $d, Request $r): Document
    {
        $v = $r->validate([
            'tax_date' => $this->date(), 'rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*.id' => ['required', 'integer', 'distinct'],
            'rows.*.code' => ['required', Rule::in(Vidovi::SITE['purchase_invoice'][3])], 'rows.*.account_id' => ['nullable', 'integer', $this->own('accounts')],
            'rows.*.cost_center_id' => ['nullable', 'integer', $this->own('cost_centers')], 'rows.*.tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')],
        ], [], ['tax_date' => 'датум за ДДВ'] + $this->attributes());

        return Raspored::zapishi($d, $v['rows'], $v['tax_date'] ?? null)->fresh();
    }

    public function doReturn(Document $d, Request $r): Document
    {
        Krste::vrati($d, $r->user());

        return $d->fresh();
    }

    public function delete(Model $m): void
    {
        if ($m->source === 'erp') {
            throw new \App\Exceptions\DocumentLocked('Документ од ЕРП-от не се брише — се игнорира или се повлекува во ЕРП-от.');
        }
        if ($m->source === Trosoci::IZVOR) {
            throw new \App\Exceptions\DocumentLocked('Трошокот е од извод и се брише само со него. Контото може да го смениш.');
        }
        $m->delete();
    }
}
