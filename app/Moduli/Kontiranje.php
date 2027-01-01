<?php

namespace App\Moduli;

use App\Models\Document;
use App\Models\DocumentRow;
use App\Models\Firm;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Документ → ставки на налогот и ДДВ записи. Ништо не запишува: истата
 * пресметка ја гледа човекот („Преглед на налогот“) и ја книжи `PostDocument`.
 *
 * Книжните одобренија се внесуваат со ПОЗИТИВНИ износи; минусот го става
 * кодот на едно место (`$znak`) — исто како во ЕРП-от. Книжат „црвено“: исти
 * страни, негативен износ.
 */
final class Kontiranje
{
    /** @var array<string, array<string, mixed>> */
    private array $lines = [];

    /** @var list<array<string, mixed>> */
    private array $vat = [];

    private int $znak = 1;

    private function __construct(private Firm $firm, private Document $d)
    {
    }

    /** @return array{lines: list<array<string, mixed>>, vat: list<array<string, mixed>>} */
    public static function za(Document $d): array
    {
        $d->loadMissing('rows.taxCode', 'rows.account', 'partner');
        $k = new self(Firm::findOrFail($d->firm_id), $d);
        $k->znak = str_ends_with($d->kind, '_credit') ? -1 : 1;

        match (Vidovi::grupa($d->kind)) {
            'prodazba'  => $k->prodazba(),
            'nabavka'   => $d->kind === 'customs' ? $k->carina() : $k->nabavka(),
            'zaliha'    => $k->zaliha(),
            'presmetki' => $k->slobodno(),
        };

        $lines = array_values(array_filter($k->lines, fn ($l) => $l['debit'] !== 0 || $l['credit'] !== 0));

        return ['lines' => array_map(fn ($l) => ['debit' => Money::db($l['debit']), 'credit' => Money::db($l['credit'])] + $l, $lines), 'vat' => $k->vat];
    }

    // ── Продажба ────────────────────────────────────────────────────────────

    private function prodazba(): void
    {
        $kupuvac = $this->partnerKonto('prodazba', 'kupuvac');
        $avansna = $this->d->kind === 'sales_advance';
        $vkupno = 0;

        foreach ($this->d->rows as $r) {
            [$osnova, $ddv] = $this->iznosi($r);
            $vkupno += $osnova + $ddv;

            if ($avansna) {
                // Авансот веќе е на 222 (со ДДВ) од изводот; фактурата само го издвојува ДДВ-то.
                $this->add($this->konto('prodazba', 'avans'), 'D', $ddv, partner: true, opis: $r->description);
            } elseif ($r->code === 'advance') {
                // Одбиен аванс на конечната фактура: внесен со минус, го затвора 222 без ДДВ.
                $this->add($r->account_id ?? $this->konto('prodazba', 'avans'), 'D', -$osnova, partner: true, opis: $r->description ?: 'Одбиен аванс');
            } else {
                $slot = match (true) {
                    $this->stranec()        => 'prihod_stranstvo',
                    $r->code === 'service'  => 'prihod_uslugi',
                    $r->code === 'product'  => 'prihod_proizvodi',
                    $r->code === 'asset'    => 'prihod_sredstva',
                    $r->code === 'other'    => 'prihod_ostanato',
                    default                 => 'prihod_stoki',
                };
                $this->add($r->account_id ?? $this->konto('prodazba', $slot), 'P', $osnova, cc: $r->cost_center_id, opis: $r->description);
            }
            $this->add($this->konto('prodazba', 'ddv'), 'P', $ddv, opis: 'ДДВ '.$this->stapka($r));
            $this->ddv($r, $osnova, $ddv);
            $this->razdolzi($r);
        }

        if (! $avansna) {
            $this->add($kupuvac, 'D', $vkupno, partner: true, prva: true);
        }
    }

    /** Раздолжување на залихата за продаденото — по набавна вредност од документот. */
    private function razdolzi(DocumentRow $r): void
    {
        $cost = $this->c($r->cost);
        if ($cost === 0 && $this->c($r->shelf) === 0) {
            return;
        }
        if ($r->code === 'product') {
            $this->add($this->konto('prodazba', 'nabavna_proizvodi'), 'D', $cost);
            $this->add($this->konto('zaliha', 'proizvodi'), 'P', $cost);

            return;
        }
        $this->add($this->konto('prodazba', 'nabavna_stoki'), 'D', $cost);
        if ($r->stock === 'retail') {
            $this->odProdavnica($r, $cost);
        } else {
            $this->add($this->konto('zaliha', 'stoki'), 'P', $cost);
        }
    }

    /** Продавницата е по малопродажна цена: 663 рафт, 664 ДДВ во неа, 669 разлика. */
    private function odProdavnica(DocumentRow $r, int $cost): void
    {
        $shelf = $this->c($r->shelf);
        $vat = $this->c($r->shelf_vat);
        $this->add($this->konto('zaliha', 'vkalk_ddv'), 'D', $vat);
        $this->add($this->konto('zaliha', 'razlika'), 'D', $shelf - $vat - $cost);
        $this->add($this->konto('zaliha', 'prodavnica'), 'P', $shelf);
    }

    // ── Набавка ─────────────────────────────────────────────────────────────

    private function nabavka(): void
    {
        $dobavuvac = $this->partnerKonto('nabavka', 'dobavuvac');
        $avansna = $this->d->kind === 'purchase_advance';
        $obvrska = $vo_valuta = 0;
        if ($cekaat = $this->d->rows->where('code', Raspored::NEMA)->count()) {
            throw Dokumenti::nerasporedena($cekaat);
        }

        foreach ($this->d->rows as $r) {
            [$osnova, $ddv] = $this->iznosi($r);
            $tc = $r->taxCode;
            $obratno = $tc?->direction === 'rev';
            $odbivka = $tc?->deductible ?? false;
            $vo_valuta += $this->c($r->base) + ($obratno ? 0 : $this->c($r->vat));
            if ($obratno && $this->d->currency !== 'MKD') {
                $ddv = (int) round($osnova * (float) $tc->rate / 100);      // данокот е во денари, не цент × курс
            }

            if ($r->code === 'vat_import') {
                // Шпедитерот го платил данокот на Царина и ни го префрла. Основата е царинската вредност: во книгата за ДДВ, не во трошокот.
                $this->add($this->konto('nabavka', 'ddv_uvoz'), 'D', $ddv, opis: 'ДДВ при увоз '.$this->stapka($r));
                $this->ddv($r, $osnova ?: (int) round($ddv * 100 / max(1, (float) $tc?->rate)), $ddv);
                $obvrska += $osnova + $ddv;

                continue;
            }

            if ($avansna) {
                $this->add($this->konto('nabavka', 'avans'), 'P', $odbivka ? $ddv : 0, partner: true, opis: $r->description);
            } elseif ($r->code === 'advance') {
                $this->add($r->account_id ?? $this->konto('nabavka', 'avans'), 'P', -$osnova, partner: true, opis: $r->description ?: 'Одбиен аванс');
            } elseif ($r->code === 'rounding') {
                $this->add($this->konto('ddv', 'zaokruzuvanje_rashod'), 'D', $osnova, opis: 'Заокружување');
            } else {
                $slot = match ($r->code) {
                    'dependent' => 'zavisni', 'duty' => 'carina', 'expense' => 'trosok', 'service' => 'uslugi',
                    'material' => 'materijali', 'asset' => 'sredstva', default => 'stoki',
                };
                // ДДВ без право на одбивка е дел од трошокот.
                $this->add($r->account_id ?? $this->konto('nabavka', $slot), 'D', $osnova + ($odbivka || $obratno ? 0 : $ddv), cc: $r->cost_center_id,
                    // Стоката од Крсте е ставка по артикл — во темелникот е еден збир.
                    opis: $r->code === 'goods' && $this->d->source === 'erp' ? null : $r->description);
            }

            if ($obratno) {
                // Обврската за ДДВ е наша (чл. 32, 32-а): и пресметан и претходен, добавувачот не го добива.
                $this->add($this->konto('nabavka', 'ddv_obratno'), 'D', $ddv, opis: 'ДДВ обратно '.$this->stapka($r));
                $this->add($this->konto('nabavka', 'ddv_obratno_obvrska'), 'P', $ddv, opis: 'ДДВ обратно '.$this->stapka($r));
                $obvrska += $osnova;
            } else {
                if ($odbivka) {
                    $this->add($this->konto('nabavka', 'ddv'), 'D', $ddv, opis: 'ДДВ '.$this->stapka($r));
                }
                $obvrska += $osnova + $ddv;
            }
            $this->ddv($r, $osnova, $ddv);
        }

        if (! $avansna) {
            $this->add($dobavuvac, 'P', $obvrska, partner: true, prva: true);
            $prva = array_key_first($this->lines);
            if ($obvrska !== 0 && $this->d->currency !== 'MKD') {
                // Точно колку пишува на фактурата: збир од заокружени денари ÷ курс знае да промаши цент.
                $this->lines[$prva]['fc_amount'] = Money::db(-$vo_valuta);
            }
        }
    }

    private function carina(): void
    {
        $vkupno = 0;
        foreach ($this->d->rows as $r) {
            [$osnova, $ddv] = $this->iznosi($r);
            if ($r->code === 'vat_import') {
                $this->add($this->konto('nabavka', 'ddv_uvoz'), 'D', $ddv, opis: 'ДДВ при увоз '.$this->stapka($r));
                $this->ddv($r, $osnova, $ddv);
                $vkupno += $ddv;           // основата е царинската вредност — веќе е на фактурата
            } else {
                $this->add($r->account_id ?? $this->konto('nabavka', 'carina'), 'D', $osnova, cc: $r->cost_center_id, opis: $r->description);
                $vkupno += $osnova;
            }
        }
        $this->add($this->konto('nabavka', 'carinska_obvrska'), 'P', $vkupno, partner: true, prva: true);
    }

    // ── Залиха ──────────────────────────────────────────────────────────────

    private function zaliha(): void
    {
        foreach ($this->d->rows as $r) {
            $cost = $this->c($r->cost);
            $shelf = $this->c($r->shelf);
            $svat = $this->c($r->shelf_vat);

            switch ($this->d->kind) {
                case 'receipt':
                    if ($r->stock === 'retail') {
                        $this->voProdavnica($shelf, $svat, $cost);
                    } else {
                        $this->add($r->account_id ?? $this->konto('zaliha', match ($r->code) { 'material' => 'materijali', 'product' => 'proizvodi', default => 'stoki' }), 'D', $cost, opis: $r->description);
                    }
                    $this->add($this->konto('zaliha', 'presmetka'), 'P', $cost);
                    break;

                case 'transfer':
                    $z = $r->code === 'from_retail' ? -1 : 1;
                    $this->voProdavnica($z * $shelf, $z * $svat, $z * $cost);
                    $this->add($this->konto('zaliha', 'stoki'), 'P', $z * $cost, opis: $r->description);
                    break;

                case 'price_change':
                    $this->voProdavnica($shelf, $svat, 0);
                    break;

                case 'retail_day':
                    [$osnova, $ddv] = $this->iznosi($r);
                    $this->add($r->account_id ?? $this->konto('pazar', 'prihod'), 'P', $osnova, opis: 'Продажба '.$this->stapka($r));
                    $this->add($this->konto('pazar', 'ddv'), 'P', $ddv, opis: 'ДДВ '.$this->stapka($r));
                    $this->ddv($r, $osnova, $ddv);
                    if ($cost !== 0 || $shelf !== 0) {
                        $this->add($this->konto('prodazba', 'nabavna_stoki'), 'D', $cost);
                        $this->odProdavnica($r, $cost);
                    }
                    break;

                case 'stock_count':
                    $this->popis($r, $cost, $shelf, $svat);
                    break;

                case 'work_order':
                    if ($r->code === 'consumed') {
                        $this->add($r->account_id ?? $this->konto('zaliha', 'potrosok'), 'D', $cost, cc: $r->cost_center_id, opis: $r->description);
                        $this->add($this->konto('zaliha', $r->stock === 'material' ? 'materijali' : 'stoki'), 'P', $cost);
                    } else {
                        $this->add($this->konto('zaliha', 'proizvodi'), 'D', $cost, opis: $r->description);
                        $this->add($this->konto('zaliha', 'raspored'), 'P', $cost);
                    }
                    break;

                case 'issue':
                    if ($r->code === 'material') {
                        $this->add($r->account_id ?? $this->konto('zaliha', 'potrosok'), 'D', $cost, cc: $r->cost_center_id, opis: $r->description);
                        $this->add($this->konto('zaliha', 'materijali'), 'P', $cost);
                    } else {
                        $this->razdolzi($r);
                    }
                    break;
            }
        }

        if ($this->d->kind === 'retail_day') {
            $vkupno = $this->d->rows->sum(fn ($r) => array_sum($this->iznosi($r)));
            $kartica = Money::cents($this->d->data['card'] ?? 0);
            $this->add($this->konto('pazar', 'gotovo'), 'D', $vkupno - $kartica, opis: 'Готовина', prva: true);
            $this->add($this->konto('pazar', 'karticki'), 'D', $kartica, opis: 'Картички', prva: true);
        }
    }

    private function voProdavnica(int $shelf, int $vat, int $cost): void
    {
        $this->add($this->konto('zaliha', 'prodavnica'), 'D', $shelf);
        $this->add($this->konto('zaliha', 'vkalk_ddv'), 'P', $vat);
        $this->add($this->konto('zaliha', 'razlika'), 'P', $shelf - $vat - $cost);
    }

    private function popis(DocumentRow $r, int $cost, int $shelf, int $svat): void
    {
        if ($r->code === 'shortage_vat') {
            // Кусок над дозволениот растур се смета за промет — ДДВ на товар на фирмата.
            [$osnova, $ddv] = $this->iznosi($r);
            $this->add($r->account_id ?? $this->konto('zaliha', 'kusok_ddv'), 'D', $ddv, opis: 'ДДВ на кусок '.$this->stapka($r));
            $this->add($this->konto('pazar', 'ddv'), 'P', $ddv, opis: 'ДДВ на кусок '.$this->stapka($r));
            $this->ddv($r, $osnova, $ddv);

            return;
        }
        if ($r->code === 'surplus') {
            $this->add($r->account_id ?? $this->konto('zaliha', 'vishok'), 'P', $cost, opis: $r->description);
            $r->stock === 'retail' ? $this->voProdavnica($shelf, $svat, $cost) : $this->add($this->konto('zaliha', 'stoki'), 'D', $cost);
        } else {
            $this->add($r->account_id ?? $this->konto('zaliha', 'kusok'), 'D', $cost, opis: $r->description);
            $r->stock === 'retail' ? $this->odProdavnica($r, $cost) : $this->add($this->konto('zaliha', 'stoki'), 'P', $cost);
        }
    }

    // ── Компензација, цесија… — страните ги внесува човекот ─────────────────

    private function slobodno(): void
    {
        foreach ($this->d->rows as $r) {
            if (! $r->account_id || ! in_array($r->side, ['D', 'P'], true)) {
                throw ValidationException::withMessages(['rows' => "Ставка {$r->row_no}: внеси конто и страна (должи или побарува)."]);
            }
            $this->lines[] = $this->prazna($r->account_id) + [];
            $i = array_key_last($this->lines);
            $this->lines[$i][$r->side === 'D' ? 'debit' : 'credit'] = Money::cents($r->base);
            $this->lines[$i]['partner_id'] = $r->partner_id ?? $this->d->partner_id;
            $this->lines[$i]['cost_center_id'] = $r->cost_center_id;
            $this->lines[$i]['description'] = $r->description ?: $this->d->description;
            $this->lines[$i]['match_line_id'] = $r->match_line_id;
        }
        $this->vat = Trosoci::ddvZapis($this->d);
    }

    // ── Заедничко ───────────────────────────────────────────────────────────

    /** Износ со знакот на документот, во денари. */
    private function c(mixed $v): int
    {
        return $this->znak * Money::cents($v);
    }

    /** @return array{0: int, 1: int} основа и ДДВ во денари (девизен документ → по курсот) */
    private function iznosi(DocumentRow $r): array
    {
        $kurs = (float) $this->d->rate;
        if ($this->d->currency === 'MKD' || $kurs == 1.0) {
            return [$this->c($r->base), $this->c($r->vat)];
        }

        return [(int) round($this->c($r->base) * $kurs), (int) round($this->c($r->vat) * $kurs)];
    }

    private function stranec(): bool
    {
        return $this->d->partner !== null && ! in_array($this->d->partner->country, ['MK', null, ''], true);
    }

    private function partnerKonto(string $kind, string $slot): int
    {
        if (! $this->d->partner_id) {
            throw ValidationException::withMessages(['partner_id' => 'Документот нема клиент.']);
        }

        return $this->konto($kind, match (true) {
            $this->stranec()                    => $slot.'_stranstvo',
            (bool) $this->d->partner->is_related => $slot.'_povrzan',
            default                             => $slot,
        });
    }

    private function konto(string $kind, string $slot): int
    {
        return Konta::id($this->firm, $kind, $slot);
    }

    private function stapka(DocumentRow $r): string
    {
        return $r->taxCode ? rtrim(rtrim(number_format((float) $r->taxCode->rate, 2, ',', ''), '0'), ',').' %' : '';
    }

    private function ddv(DocumentRow $r, int $osnova, int $ddv): void
    {
        if (! $r->tax_code_id || ($osnova === 0 && $ddv === 0)) {
            return;
        }
        foreach ($this->vat as &$v) {
            if ($v['tax_code_id'] === $r->tax_code_id) {
                $v['_o'] += $osnova;
                $v['_d'] += $ddv;
                $v['base'] = Money::db($v['_o']);
                $v['vat'] = Money::db($v['_d']);

                return;
            }
        }
        unset($v);
        $this->vat[] = [
            'tax_code_id' => $r->tax_code_id, 'tax_code' => $r->taxCode->code, 'partner_id' => $this->d->partner_id,
            'doc_number' => $this->d->number, 'doc_date' => $this->d->date, 'tax_date' => $this->d->tax_date ?: $this->d->date,
            'base' => Money::db($osnova), 'vat' => Money::db($ddv), 'description' => $this->d->description, '_o' => $osnova, '_d' => $ddv,
        ];
    }

    private function prazna(int $konto): array
    {
        return ['account_id' => $konto, 'partner_id' => null, 'cost_center_id' => null, 'doc_number' => $this->d->number,
            'doc_date' => $this->d->date, 'due_date' => null, 'debit' => 0, 'credit' => 0, 'description' => null];
    }

    /** Ист конто + страна + место на трошок + опис = една ставка на налогот. */
    private function add(int $konto, string $strana, int $iznos, bool $partner = false, ?int $cc = null, ?string $opis = null, bool $prva = false): void
    {
        if ($iznos === 0) {
            return;
        }
        $partnerId = $partner ? $this->d->partner_id : null;
        $key = implode('|', [$konto, $strana, $partnerId, $cc, $opis]);
        if (! isset($this->lines[$key])) {
            $l = $this->prazna($konto);
            $l['partner_id'] = $partnerId;
            $l['cost_center_id'] = $cc;
            $l['description'] = $opis ?: $this->d->description;
            if ($partner) {
                $l['due_date'] = $this->d->due_date;
            }
            // Збирната ставка (купувач, добавувач, готовина) прва — така се чита темелница.
            $this->lines = $prva ? [$key => $l] + $this->lines : $this->lines + [$key => $l];
        }
        $this->lines[$key][$strana === 'D' ? 'debit' : 'credit'] += $iznos;
        // Девизната страна на клиентот — за курсни разлики на крај на година.
        if ($partner && $this->d->currency !== 'MKD' && (float) $this->d->rate > 0) {
            $this->lines[$key]['currency'] = $this->d->currency;
            $neto = $this->lines[$key]['debit'] - $this->lines[$key]['credit'];
            $this->lines[$key]['fc_amount'] = Money::db((int) round($neto / (float) $this->d->rate));
        }
    }
}
