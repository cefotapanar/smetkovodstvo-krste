<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\Document;
use App\Models\DocumentRow;
use App\Models\Firm;
use App\Models\Partner;
use App\Models\TaxCode;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * „🏷 Распореди“: што е секоја ставка на влезната фактура од Крсте — стока, зависен трошок, услуга…
 *
 * ЕРП-от го знае само описот и износот. Износите тука не се менуваат; единствено кај услуга од странство
 * (чл. 32 т. 4 ЗДДВ) се ДОДАВА данокот што го пресметуваме сами, и тој не е обврска кон добавувачот.
 *
 * Паметењето нема своја табела: последните фактури од истиот добавувач СЕ паметењето.
 */
final class Raspored
{
    public const NEMA = 'unset';

    private const POLINJA = ['code', 'account_id', 'cost_center_id', 'tax_code_id'];

    /** Колку последни фактури од добавувачот се гледаат. */
    private const NAZAD = 15;

    /**
     * Редови од ЕРП-от без `code` → како минатиот пат, или `unset` (чека „Распореди“, не се книжи).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  ?Document  $star  истиот документ, претходна верзија — неговиот распоред е прв
     */
    public static function dopolni(int $firma, ?int $partnerId, ?Document $star, array $rows): array
    {
        $treba = array_filter($rows, fn ($r) => empty($r['code']));
        if (! $treba) {
            return $rows;
        }
        $shifri = TaxCode::all()->keyBy('id');
        // Видот што го избрале во Крсте е пред историјата — освен ако човекот тука, за истиот вид, веќе одлучил поинаку.
        if ($soVid = array_filter($treba, fn ($r) => ! empty($r['expense_type']))) {
            [$f, $p] = [Firm::findOrFail($firma), $partnerId ? Partner::find($partnerId) : null];
            $bilo = $star->data['expense_types'] ?? [];
            foreach ($soVid as $i => $r) {
                $isto = ($bilo[self::norm($r['description'] ?? '')] ?? null) === $r['expense_type'];
                if (! $isto && ($x = Trosoci::stavka($f, $p, $r, $shifri))) {
                    $rows[$i] = $x;
                    unset($treba[$i]);
                }
            }
        }
        $minati = self::minati($firma, $partnerId, $star);
        foreach ($treba as $i => $r) {
            $soDdv = Money::cents($r['vat'] ?? 0) !== 0;
            $isti = $minati->filter(fn ($x) => self::soDdv($x) === $soDdv);
            $kako = $isti->first(fn ($x) => self::norm($x->description) === self::norm($r['description'] ?? ''))
                // Добавувач од кого СÈ досега било исто (сметководство, филаменти): и новиот опис е тоа.
                ?? ($isti->map(fn ($x) => implode('|', $x->only(self::POLINJA)))->unique()->count() === 1 ? $isti->first() : null);
            if ($kako === null) {
                $rows[$i] = (empty($r['expense_type']) ? null : Trosoci::stavka($f, $p, $r, $shifri)) ?? ['code' => self::NEMA] + $r;

                continue;
            }
            $t = $shifri[$kako->tax_code_id] ?? null;
            $rows[$i] = ['code' => $kako->code, 'account_id' => $kako->account_id, 'cost_center_id' => $kako->cost_center_id] + $r;
            // Стапката е од оваа фактура; од минатата се паметат само одлуките: без одбивка, странска услуга, чл. 32-а.
            if ($t && ($t->direction === 'rev' || ! $t->deductible) && (float) $t->rate > 0) {
                $rows[$i]['tax_code_id'] = $t->id;
                if ($t->direction === 'rev') {
                    $rows[$i]['vat'] = self::obratno($r['base'] ?? 0, $t);
                }
            }
        }

        return $rows;
    }

    /** @return Collection<int, DocumentRow> од најновата наназад, без нераспределените */
    private static function minati(int $firma, ?int $partnerId, ?Document $star): Collection
    {
        if (! $partnerId) {
            return collect();
        }
        $ids = Document::where('firm_id', $firma)->where('partner_id', $partnerId)->where('kind', 'purchase_invoice')->where('source', 'erp')
            ->when($star, fn ($q) => $q->whereKeyNot($star->id))->orderByDesc('date')->orderByDesc('id')->limit(self::NAZAD)->pluck('id')->all();
        $red = array_flip($star ? [$star->id, ...$ids] : $ids);

        return DocumentRow::with('taxCode')->whereIn('document_id', array_keys($red))->whereNotIn('code', [self::NEMA, 'rounding', 'vat_import'])->orderBy('row_no')->get()
            ->sortBy(fn ($r) => $red[$r->document_id])->values();
    }

    /** ДДВ што го напишал добавувачот. Кај „обратно“ го додадовме ние. */
    private static function soDdv(DocumentRow $r): bool
    {
        return $r->taxCode?->direction !== 'rev' && Money::cents($r->vat) !== 0;
    }

    /** „Mobile500 12/2026“ и „Mobile500 01/2027“ се истата ставка. */
    public static function norm(?string $t): string
    {
        return trim(preg_replace('/[^\p{L}]+/u', ' ', mb_strtolower((string) $t)));
    }

    public static function obratno(mixed $osnova, TaxCode $t): string
    {
        return Money::db((int) round(Money::cents($osnova) * (float) $t->rate / 100));
    }

    /**
     * @param  list<array{id: int, code: string, account_id?: ?int, cost_center_id?: ?int, tax_code_id?: ?int}>  $rows  само редовите што се менуваат
     */
    public static function zapishi(Document $d, array $rows, ?string $datumDdv): Document
    {
        return DB::transaction(function () use ($d, $rows, $datumDdv) {
            $d = Document::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->source !== 'erp' || $d->kind !== 'purchase_invoice') {
                throw new DocumentLocked('Се распоредува само влезна фактура преземена од Крсте.');
            }
            if (! in_array($d->status, ['new', 'checked'], true)) {
                throw new DocumentLocked($d->status === 'posted' ? 'Документот е прокнижен — прво раскнижи го.' : 'Документот е повлечен или игнориран.');
            }
            $nashi = $d->rows()->with('taxCode')->get()->keyBy('id');
            $shifri = TaxCode::all()->keyBy('id');
            foreach ($rows as $x) {
                $r = $nashi[$x['id']] ?? throw ValidationException::withMessages(['rows' => 'Документот е сменет во меѓувреме — отвори го пак.']);
                if ($r->code === 'rounding') {
                    continue;
                }
                $t = $shifri[$x['tax_code_id'] ?? null] ?? null;
                $ddv = self::proveri($r, $x['code'], $t);
                $r->update(['code' => $x['code'], 'account_id' => $x['account_id'] ?? null, 'cost_center_id' => $x['cost_center_id'] ?? null, 'tax_code_id' => $t->id, 'vat' => $ddv]);
            }
            $d->unsetRelation('rows');
            // Сменето по проверката → пак чека проверка.
            $d->update(['tax_date' => $datumDdv ?: $d->date, 'total' => Dokumenti::vkupno($d), 'status' => 'new', 'checked_by' => null, 'checked_at' => null]);

            return $d;
        }, 3);
    }

    /** @return string ДДВ-то на редот; фрла кога шифрата не одговара на она што пишува на фактурата */
    private static function proveri(DocumentRow $r, string $kod, ?TaxCode $t): string
    {
        $ne = fn (string $z) => ValidationException::withMessages(['rows' => "Ставка {$r->row_no}".($r->description ? " („{$r->description}“)" : '').": {$z}"]);
        if ($t === null || $t->direction === 'out') {
            throw $ne('избери даночна шифра.');
        }
        $osnova = Money::cents($r->base);
        $ddv = self::soDdv($r) ? Money::cents($r->vat) : 0;
        $uvoz = (int) $t->in_base === 27;
        if ($kod === 'vat_import' && ($osnova !== 0 || ! $uvoz)) {
            throw $ne('„ДДВ при увоз“ е само износ на данок, без основица, со шифра за увоз (У18).');
        }
        if ($uvoz && $kod !== 'vat_import') {
            throw $ne('шифрата за увоз важи само за „ДДВ при увоз“ — платениот данок од царинската декларација.');
        }
        if ($t->direction === 'rev') {
            return $ddv === 0 ? self::obratno($r->base, $t) : throw $ne('на фактурата веќе има ДДВ — данокот не го пресметуваме ние.');
        }
        $stapka = (float) $t->rate;
        if ($stapka === 0.0 && $ddv !== 0) {
            throw $ne('на фактурата има ДДВ, а избрана е шифра без ДДВ.');
        }
        if ($stapka > 0 && $ddv === 0 && $osnova !== 0) {
            throw $ne('на фактурата нема ДДВ. За услуга од странство избери С18.');
        }
        // До 1 денар: на фактурата ДДВ-то се заокружува збирно.
        if ($stapka > 0 && $t->deductible && $osnova !== 0 && abs((int) round($osnova * $stapka / 100) - $ddv) > 100) {
            throw $ne("ДДВ-то на фактурата не е {$stapka} %.");
        }

        return Money::db($ddv);
    }
}
