<?php

namespace App\Moduli;

use App\Actions\Ledger\OpenItems;
use App\Models\Account;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OpenItemMatch;
use App\Models\Partner;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Плаќање во валута: фактурата се затвора по ДЕВИЗНИОТ износ.
 *
 * Фактура од 280 € и уплата од 280 € се исти 280 €, а различни денари — секоја
 * по курсот на својот ден. Затоа обврската се раздолжува по вредноста што стои
 * во книгите, а разликата е курсна разлика (МСС 21) во истиот налог. Без тоа
 * по секоја платена фактура остануваа „отворени“ неколку денари.
 *
 * Износите се во стотинки, со знак (должи +, побарува −).
 */
final class Devizi
{
    /** Отворено на клиентот во валутата: ставка → [денари, девизно]. Девизно 0 = порано прокнижена курсна разлика. */
    public static function otvoreni(Firm $firm, int $partner, int $konto, string $valuta): array
    {
        $out = [];
        foreach (app(OpenItems::class)->list($firm, $partner, $konto) as $o) {
            if ($o['currency'] === $valuta) {
                $out[$o['line_id']] = ['m' => Money::cents($o['remaining']), 'f' => Money::cents($o['fc_remaining'])];
            }
        }

        return $out;
    }

    /**
     * Уплата од $c девизни стотинки по ставката $id: колку денари се раздолжуваат.
     * Ја намалува состојбата $st, за следната ставка во истиот извод.
     *
     * @return array{glavno: int, bazen: array<int, int>} сè со знак на НОВАТА книжба
     */
    public static function zemi(array &$st, int $id, int $c, int $denari, int $znak): ?array
    {
        $t = $st[$id] ?? null;
        if (! $t || $t['f'] * $znak >= 0 || $c <= 0) {
            return null;
        }
        $vkupno = array_sum(array_map(fn ($x) => $x['f'] * $znak < 0 ? abs($x['f']) : 0, $st));
        $z = min($c, abs($t['f']));
        $rel = self::del(abs($t['m']), $z, abs($t['f']));
        $st[$id] = ['m' => $t['m'] + $znak * $rel, 'f' => $t['f'] + $znak * $z];
        // Претплатеното останува отворено, по курсот на уплатата.
        $visok = $denari - (int) round($denari * $z / $c);

        $bazen = [];
        foreach ($st as $i => $x) {
            if ($x['f'] === 0 && $x['m'] !== 0 && $i !== $id) {
                $d = ($x['m'] <=> 0) * self::del(abs($x['m']), $z, $vkupno);
                if ($d !== 0) {
                    $bazen[$i] = -$d;
                    $st[$i]['m'] -= $d;
                }
            }
        }

        return ['glavno' => $znak * ($rel + $visok), 'bazen' => $bazen];
    }

    /** Дел од вредност; кога се затвора сè — точно сè, без остаток од заокружување. */
    private static function del(int $m, int $z, int $od): int
    {
        return $z >= $od ? $m : (int) round($m * $z / $od);
    }

    /** Ставка на конто, со знак. */
    public static function red(int $konto, int $s, ?string $opis, array $jos = []): array
    {
        return $jos + ['account_id' => $konto, 'partner_id' => null, 'debit' => Money::db(max($s, 0)), 'credit' => Money::db(max(-$s, 0)), 'description' => $opis];
    }

    public static function kontoRazlika(Firm $firm, int $s, bool $povrzan = false): int
    {
        return Konta::id($firm, 'kursni', ($s > 0 ? 'negativni' : 'pozitivni').($povrzan ? '_povrzani' : ''));
    }

    /**
     * Рачно врзување (уплата пред фактурата, на пр. по профактура). Во иста валута
     * се врзува по девизниот износ, а разликата во денари се книжи како курсна.
     *
     * @return array{0: OpenItemMatch, 1: ?JournalEntry}
     */
    public static function vrzi(Firm $firm, User $user, int $a, int $b, ?string $iznos): array
    {
        return DB::transaction(function () use ($firm, $user, $a, $b, $iznos) {
            $oi = app(OpenItems::class);
            $l = JournalLine::with('entry')->whereIn('id', [$a, $b])->whereHas('entry', fn ($q) => $q->where('firm_id', $firm->id))->lockForUpdate()->get()->keyBy('id');
            [$x, $y] = [$l[$a] ?? null, $l[$b] ?? null];
            if (! $x || ! $y || ! $x->currency || $x->currency !== $y->currency || ! $x->partner_id || $x->partner_id !== $y->partner_id || $x->account_id !== $y->account_id) {
                return [$oi->match($firm, $user, $a, $b, $iznos), null];
            }
            $st = self::otvoreni($firm, $x->partner_id, $x->account_id, $x->currency);
            [$p, $q] = [$st[$a] ?? null, $st[$b] ?? null];
            if (! $p || ! $q || $p['f'] * $q['f'] >= 0) {
                return [$oi->match($firm, $user, $a, $b, $iznos), null];
            }
            $z = min(abs($p['f']), abs($q['f']));
            $ra = self::del(abs($p['m']), $z, abs($p['f']));
            $rb = self::del(abs($q['m']), $z, abs($q['f']));
            $m = $oi->match($firm, $user, $a, $b, Money::db(min($ra, $rb)));

            $s = ($p['f'] <=> 0) * $ra + ($q['f'] <=> 0) * $rb;
            $zatvori = $s === 0 ? [] : [(($s <=> 0) === ($p['f'] <=> 0) ? $a : $b) => $s];
            $st[$a]['f'] -= ($p['f'] <=> 0) * $z;
            $st[$b]['f'] -= ($q['f'] <=> 0) * $z;
            // Кога нема повеќе девизно салдо, и порано книжените разлики се затвораат.
            if (array_filter(array_column($st, 'f')) === []) {
                foreach ($st as $i => $r) {
                    if ($i !== $a && $i !== $b && $r['m'] !== 0) {
                        $zatvori[$i] = $r['m'];
                    }
                }
            }
            if ($zatvori === []) {
                return [$m, null];
            }
            $datum = max(substr((string) $x->entry->date, 0, 10), substr((string) $y->entry->date, 0, 10));
            $dok = $x->doc_number ?: $y->doc_number;
            $opis = trim("Курсна разлика {$x->currency} {$dok}");
            $lines = [];
            foreach ($zatvori as $i => $r) {
                $lines[] = self::red($x->account_id, -$r, $opis, ['partner_id' => $x->partner_id, 'doc_number' => $dok, 'currency' => $x->currency, 'fc_amount' => '0.00', 'match_line_id' => $i]);
            }
            if (($vk = array_sum($zatvori)) !== 0) {
                $lines[] = self::red(self::kontoRazlika($firm, $vk, (bool) Partner::whereKey($x->partner_id)->value('is_related')), $vk, $opis);
            }

            return [$m, Knizi::nalog($firm, $user, 'КР', $datum, $opis, $lines)];
        }, 3);
    }

    // ── Откуп на девизи ─────────────────────────────────────────────────────

    /**
     * Другата страна на откупот: денарите излегле во еден извод, девизите влегле
     * во друг. Се наоѓа по износ (до 3 % од средниот курс) и датум (до 10 дена).
     * Од повеќе можни — најблиската по износ, па по датум, па постарата.
     */
    public static function drugaStrana(Firm $firm, int $konto, int $znak, int $denari, string $datum, array $bez = []): ?JournalLine
    {
        return JournalLine::query()->join('journal_entries as e', 'e.id', '=', 'journal_lines.journal_entry_id')
            ->where('e.firm_id', $firm->id)->where('e.status', JournalEntry::POSTED)->whereNull('e.storno_of_id')->where('e.source_type', 'statement')
            ->whereBetween('e.date', [date('Y-m-d', strtotime("$datum -10 days")), date('Y-m-d', strtotime("$datum +10 days"))])
            ->where('journal_lines.account_id', $konto)->whereNotIn('journal_lines.id', $bez)
            ->whereNotExists(fn ($q) => $q->from('journal_entries as s')->whereColumn('s.storno_of_id', 'e.id'))
            ->whereNotExists(fn ($q) => $q->from('open_item_matches as m')->where(fn ($w) => $w->whereColumn('m.line_a_id', 'journal_lines.id')->orWhereColumn('m.line_b_id', 'journal_lines.id')))
            ->orderBy('e.date')->orderBy('journal_lines.id')->get(['journal_lines.*', 'e.date as datum'])
            ->filter(fn ($l) => ($s = Money::cents($l->debit) - Money::cents($l->credit)) * $znak < 0 && abs(abs($s) - $denari) <= $denari * 0.03)
            ->sortBy(fn ($l) => [abs(abs(Money::cents($l->debit) - Money::cents($l->credit)) - $denari), abs(strtotime($l->datum) - strtotime($datum))])
            ->first();
    }

    public static function jeOtkup(array $r): bool
    {
        return in_array($r['code'] ?? '', ['479', 'FREX'], true)
            || (bool) preg_match('/(КУПОПРОДАЖБА|ОТКУП|КУПУВАЊЕ|ПРОДАЖБА) НА ДЕВИЗ|KUPOPRODAZBA NA DEVIZ|OTKUP NA DEVIZ/u', mb_strtoupper((string) ($r['purpose'] ?? '')));
    }
}
