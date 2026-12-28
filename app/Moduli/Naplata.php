<?php

namespace App\Moduli;

use App\Models\Account;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\Parameter;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Старосна структура, казнена камата и курсни разлики — сè од отворените ставки. */
final class Naplata
{
    /** Конта на побарувања и обврски кон клиенти. */
    public const STRANI = ['receivable' => ['11', '12'], 'payable' => ['21', '22']];

    public const GRUPI = ['not_due' => 'Недоспеано', 'd30' => 'до 30 дена', 'd60' => '31–60', 'd90' => '61–90', 'd180' => '91–180', 'd365' => '181–365', 'over' => 'над 1 година'];

    /** Отворени ставки на страната, со затвореното. @return list<object> */
    public static function otvoreni(Firm $firm, string $strana, ?int $partner = null): array
    {
        $zat = 'COALESCE((SELECT SUM(m.amount) FROM open_item_matches m WHERE m.line_a_id = l.id), 0) + COALESCE((SELECT SUM(m2.amount) FROM open_item_matches m2 WHERE m2.line_b_id = l.id), 0)';
        $out = [];
        foreach (DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('journal_types as t', 't.id', '=', 'e.journal_type_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->join('partners as p', 'p.id', '=', 'l.partner_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('e.year', '>=', \App\Actions\Ledger\OpenItems::odGodina($firm))
            ->where(fn ($q) => collect(self::STRANI[$strana])->each(fn ($g) => $q->orWhere('a.code', 'like', $g.'%')))
            ->when($partner, fn ($q) => $q->where('l.partner_id', $partner))
            ->orderBy('p.name')->orderBy('e.date')->orderBy('l.id')
            ->selectRaw("l.id, l.partner_id, p.name as partner, p.tax_id, l.account_id, a.code, l.doc_number, l.doc_date, l.due_date, l.debit, l.credit, l.description, e.date, e.number, e.year, t.code as vid, $zat as zat")
            ->get() as $r) {
            $s = Money::cents($r->debit) - Money::cents($r->credit);
            $ost = ($s <=> 0) * (abs($s) - Money::cents($r->zat));
            if ($ost !== 0) {
                $r->iznos = $s;
                $r->ostatok = $ost;
                $r->dospeva = substr((string) ($r->due_date ?: ($r->doc_date ?: $r->date)), 0, 10);
                $out[] = $r;
            }
        }

        return $out;
    }

    public static function grupa(string $dospeva, string $naDen): string
    {
        $d = (int) floor((strtotime($naDen) - strtotime($dospeva)) / 86400);

        return match (true) { $d <= 0 => 'not_due', $d <= 30 => 'd30', $d <= 60 => 'd60', $d <= 90 => 'd90', $d <= 180 => 'd180', $d <= 365 => 'd365', default => 'over' };
    }

    /** @return list<array{partner_id: int, partner: string, total: int, groups: array<string, int>}> стотинки */
    public static function starosna(Firm $firm, string $strana, string $naDen): array
    {
        $z = $strana === 'payable' ? -1 : 1;
        $po = [];
        foreach (self::otvoreni($firm, $strana) as $r) {
            $po[$r->partner_id] ??= ['partner_id' => $r->partner_id, 'partner' => $r->partner, 'tax_id' => $r->tax_id, 'total' => 0, 'groups' => array_fill_keys(array_keys(self::GRUPI), 0)];
            $po[$r->partner_id]['total'] += $z * $r->ostatok;
            $po[$r->partner_id]['groups'][self::grupa($r->dospeva, $naDen)] += $z * $r->ostatok;
        }

        return array_values(array_filter($po, fn ($x) => $x['total'] !== 0 || array_filter($x['groups'])));
    }

    /**
     * Казнена камата, проста, на денови, со стапката што важела во секое полугодие:
     * за ненаплатеното до `$do`, за доцна платеното до денот на уплатата.
     */
    public static function kamata(Firm $firm, int $partner, string $od, string $do): array
    {
        $stapki = Parameter::where('key', 'kamata.kaznena')->where(fn ($q) => $q->whereNull('firm_id')->orWhere('firm_id', $firm->id))->orderBy('valid_from')->get(['valid_from', 'value'])
            ->mapWithKeys(fn ($p) => [substr((string) $p->valid_from, 0, 10) => (float) $p->value])->all();
        $lines = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('l.partner_id', $partner)->where('l.debit', '>', 0)
            ->where('e.year', '>=', \App\Actions\Ledger\OpenItems::odGodina($firm))
            ->where(fn ($q) => $q->where('a.code', 'like', '12%')->orWhere('a.code', 'like', '11%'))->where('a.code', 'not like', '125%')->whereNotNull('l.due_date')
            ->orderBy('l.due_date')->get(['l.id', 'l.doc_number', 'l.due_date', 'l.debit']);
        $rows = [];
        foreach ($lines as $l) {
            $dosp = substr((string) $l->due_date, 0, 10);
            $ost = Money::cents($l->debit);
            $plakanja = DB::table('open_item_matches as m')->join('journal_lines as x', fn ($j) => $j->on('x.id', '=', DB::raw("CASE WHEN m.line_a_id = {$l->id} THEN m.line_b_id ELSE m.line_a_id END")))
                ->join('journal_entries as e', 'e.id', '=', 'x.journal_entry_id')->where(fn ($q) => $q->where('m.line_a_id', $l->id)->orWhere('m.line_b_id', $l->id))
                ->where('m.kind', '!=', 'storno')->get(['m.amount', 'e.date', 'm.kind']);
            if (DB::table('open_item_matches')->where('kind', 'storno')->where(fn ($q) => $q->where('line_a_id', $l->id)->orWhere('line_b_id', $l->id))->exists()) {
                continue;
            }
            foreach ($plakanja as $p) {
                $c = Money::cents($p->amount);
                $ost -= $c;
                self::delKamata($rows, $l, $c, $dosp, min(substr((string) $p->date, 0, 10), $do), $od, $stapki);
            }
            self::delKamata($rows, $l, $ost, $dosp, $do, $od, $stapki);
        }

        return ['rows' => $rows, 'total' => array_sum(array_column($rows, 'interest'))];
    }

    private static function delKamata(array &$rows, object $l, int $glavnina, string $dosp, string $kraj, string $od, array $stapki): void
    {
        $pocetok = max(date('Y-m-d', strtotime("$dosp +1 day")), $od);
        if ($glavnina <= 0 || $pocetok > $kraj) {
            return;
        }
        $kamata = 0.0;
        $denovi = 0;
        $granici = array_keys($stapki);
        foreach ($granici as $i => $g) {
            // Пред првата запишана стапка важи првата — подобро отколку тивко без камата.
            $a = $i === 0 ? $pocetok : max($pocetok, $g);
            $b = isset($granici[$i + 1]) ? min($kraj, date('Y-m-d', strtotime($granici[$i + 1].' -1 day'))) : $kraj;
            if ($a > $b) {
                continue;
            }
            $n = (int) round((strtotime($b) - strtotime($a)) / 86400) + 1;
            $denovi += $n;
            $kamata += $glavnina * $stapki[$g] / 100 * $n / (date('L', strtotime($a)) ? 366 : 365);
        }
        $rows[] = ['doc_number' => $l->doc_number, 'due_date' => $dosp, 'from' => $pocetok, 'to' => $kraj, 'days' => $denovi, 'principal' => $glavnina, 'interest' => (int) round($kamata)];
    }

    // ── Курсни разлики ──────────────────────────────────────────────────────

    /** Девизни салда на денот × среден курс − денарското салдо во книгите. */
    public static function kursniRazliki(Firm $firm, string $naDen): array
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->leftJoin('partners as p', 'p.id', '=', 'l.partner_id')
            ->where('e.firm_id', $firm->id)->where('e.status', 'posted')->where('e.year', (int) substr($naDen, 0, 4))->where('e.date', '<=', $naDen)->whereNotNull('l.currency')
            ->where(fn ($q) => $q->where('a.code', 'like', '0%')->orWhere('a.code', 'like', '1%')->orWhere('a.code', 'like', '2%'))
            ->groupBy('l.account_id', 'a.code', 'a.name', 'l.partner_id', 'p.name', 'p.is_related', 'l.currency')
            ->selectRaw('l.account_id, a.code, a.name, l.partner_id, p.name as partner, p.is_related, l.currency, SUM(l.fc_amount) fc, SUM(l.debit) d, SUM(l.credit) c')->orderBy('a.code')->get();
        $out = [];
        foreach ($rows as $r) {
            $kurs = Kursevi::zaIliPovlechi($r->currency, $naDen) ?? throw ValidationException::withMessages(['date' => "Нема курс за {$r->currency} на {$naDen}. Внеси го во „Курсна листа“."]);
            $den = Money::cents($r->d) - Money::cents($r->c);
            $novo = (int) round(Money::cents($r->fc) * $kurs);
            if ($novo !== $den) {
                $out[] = ['account_id' => $r->account_id, 'code' => $r->code, 'partner_id' => $r->partner_id, 'partner' => $r->partner, 'related' => (bool) $r->is_related, 'currency' => $r->currency,
                    'fc' => Money::cents($r->fc), 'rate' => $kurs, 'book' => $den, 'new' => $novo, 'diff' => $novo - $den];
            }
        }

        return $out;
    }

    public static function stavkiKursni(Firm $firm, string $naDen): array
    {
        $lines = [];
        foreach (self::kursniRazliki($firm, $naDen) as $r) {
            $x = $r['diff'];
            $opis = "Курсна разлика {$r['currency']} на ".date('d.m.Y', strtotime($naDen));
            $slot = ($x > 0 ? 'pozitivni' : 'negativni').($r['related'] ? '_povrzani' : '');
            $lines[] = ['account_id' => $r['account_id'], 'partner_id' => $r['partner_id'], 'debit' => Money::db(max($x, 0)), 'credit' => Money::db(max(-$x, 0)), 'description' => $opis, 'currency' => $r['currency'], 'fc_amount' => '0.00'];
            $lines[] = ['account_id' => Konta::id($firm, 'kursni', $slot), 'partner_id' => null, 'debit' => Money::db(max(-$x, 0)), 'credit' => Money::db(max($x, 0)), 'description' => $opis];
        }

        return $lines;
    }

    public static function kniziKursni(Firm $firm, User $user, string $naDen): JournalEntry
    {
        $l = self::stavkiKursni($firm, $naDen);
        if ($l === []) {
            throw ValidationException::withMessages(['date' => 'Нема курсни разлики на тој ден.']);
        }

        return Knizi::nalog($firm, $user, 'КР', $naDen, 'Курсни разлики на '.date('d.m.Y', strtotime($naDen)), $l);
    }
}
