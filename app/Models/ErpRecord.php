<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use App\Models\Concerns\ImaPrebaruvanje;
use App\Support\Transliterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Еден запис од ЕРП-от, како што го понудил последен пат (`App\Moduli\Krste`). */
class ErpRecord extends Model
{
    use BelongsToFirm;
    use ImaPrebaruvanje;

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'imported_data' => 'array', 'offered' => 'boolean', 'gone' => 'boolean', 'imported_at' => 'datetime', 'skipped_at' => 'datetime'];

    protected static function booted(): void
    {
        // Крсте ја споредува верзијата што ја имаме со својата (`KrstePogled`). Кај влезна неговиот број е `own_number`.
        static::saving(function (self $e): void {
            if ($e->imported_data && ! in_array($e->kind, ['customer', 'item'], true) && \App\Moduli\Krste::imaPogled()) {
                $e->taken_hash = $e->imported_data['hash'] ?? null;
                $e->taken_number = mb_substr((string) ($e->imported_data['own_number'] ?? $e->imported_data['number'] ?? ''), 0, 60) ?: null;
            }
        });
    }

    public const SOSTOJBI = ['new' => 'Нови', 'changed' => 'Сменети', 'rest' => 'Без документи', 'skipped' => 'Прескокнати', 'imported' => 'Преземени'];

    /**
     * Само овие може да се прескокнат: нив ги нуди самото постоење, па инаку би се враќале. Фактура и извод ги нуди „Книжи“ од
     * човек — непотребниот се трга таму; прескокнат тука само се крие и се заборава (барање на Стефан, 0.23.0).
     */
    public const SO_PRESKOKNI = ['customer', 'item'];

    public function scopeVoSostojba(Builder $q, string $s): Builder
    {
        $neskrien = fn ($w) => $w->whereNull('skipped_at')->orWhereNotIn('kind', self::SO_PRESKOKNI);

        return match ($s) {
            'new'      => $q->whereNull('local_id')->where($neskrien)->where('gone', false)->where('offered', true),
            'rest'     => $q->whereNull('local_id')->where($neskrien)->where('gone', false)->where('offered', false),
            'skipped'  => $q->whereNull('local_id')->whereNotNull('skipped_at')->whereIn('kind', self::SO_PRESKOKNI)->where('gone', false),
            'changed'  => $q->whereNotNull('local_id')->where('gone', false)->where(fn ($w) => $w->whereNull('imported_hash')->orWhereColumn('imported_hash', '!=', 'hash')),
            'imported' => $q->whereNotNull('local_id')->where(fn ($w) => $w->where('gone', true)->orWhereColumn('imported_hash', 'hash')),
        };
    }

    public function zaPrebaruvanje(): string
    {
        return self::tekst((string) $this->label, (array) $this->data);
    }

    /** Посебно, зашто `Krste::zapishi` новите ги внесува со `insert()`. */
    public static function tekst(string $label, array $d): string
    {
        return Transliterator::kolona($label, $d['code'] ?? null, $d['tax_id'] ?? null, $d['barcode'] ?? null, $d['phone'] ?? null, $d['partner']['tax_id'] ?? null);
    }
}
