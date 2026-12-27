<?php

namespace App\Moduli;

use App\Actions\Journal\SaveEntry;
use App\Actions\Ledger\OpenItems;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\JournalType;
use App\Models\User;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Книжење од модул (документ, извод, плата, амортизација…) — една врата:
 * налог преку `SaveEntry` (значи истите правила, броеви, синџир и заклучени
 * периоди како рачниот), ознака од каде е, и затворање на отворени ставки.
 */
final class Knizi
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $vat
     */
    public static function nalog(Firm $firm, User $user, string $vid, string $datum, string $opis, array $lines, array $vat = [], ?string $source = null, ?int $sourceId = null): JournalEntry
    {
        $type = JournalType::where('firm_id', $firm->id)->where('code', $vid)->value('id')
            ?? throw ValidationException::withMessages(['type' => "Нема вид налог „{$vid}“."]);

        $e = app(SaveEntry::class)->run($firm, $user, [
            'journal_type_id' => $type, 'date' => $datum, 'description' => mb_substr($opis, 0, 500), 'post' => true,
            'lines' => $lines, 'vat' => $vat, 'source_type' => $source, 'source_id' => $sourceId,
        ]);

        self::zatvori($firm, $user, $e, $lines);

        return $e;
    }

    /** Ставки со `match_line_id` ја затвораат отворената ставка (уплата ↔ фактура), колку што има. */
    private static function zatvori(Firm $firm, User $user, JournalEntry $e, array $lines): void
    {
        $saved = $e->lines->values();
        foreach (array_values($lines) as $i => $l) {
            $druga = $l['match_line_id'] ?? null;
            $moja = $saved[$i] ?? null;
            if (! $druga || ! $moja) {
                continue;
            }
            $target = JournalLine::whereKey($druga)->whereHas('entry', fn ($q) => $q->where('firm_id', $firm->id)->where('status', JournalEntry::POSTED))->first();
            // Во меѓувреме сторнирана или на друго конто/партнер — книжењето е точно и без врската.
            if (! $target || $target->account_id !== $moja->account_id || $target->partner_id !== $moja->partner_id) {
                continue;
            }
            try {
                app(OpenItems::class)->match($firm, $user, $moja->id, $target->id, null);
            } catch (ValidationException) {
                // Веќе затворена — останува отворена уплата, се гледа во „Отворени ставки“.
            }
        }
    }

    /** @param list<array<string, mixed>> $lines — за преглед пред книжење */
    public static function pregled(Firm $firm, array $lines, array $vat = []): array
    {
        $konta = \App\Models\Account::where('firm_id', $firm->id)->whereIn('id', array_column($lines, 'account_id'))->get()->keyBy('id');
        $partneri = \App\Models\Partner::where('firm_id', $firm->id)->whereIn('id', array_filter(array_column($lines, 'partner_id')))->pluck('name', 'id');
        $d = array_sum(array_map(fn ($l) => Money::cents($l['debit']), $lines));
        $c = array_sum(array_map(fn ($l) => Money::cents($l['credit']), $lines));

        return [
            'lines' => array_map(fn ($l) => [
                'account' => ($konta[$l['account_id']] ?? null)?->code, 'account_name' => ($konta[$l['account_id']] ?? null)?->name,
                'partner' => $partneri[$l['partner_id'] ?? 0] ?? null, 'description' => $l['description'] ?? null,
                'debit' => (float) $l['debit'], 'credit' => (float) $l['credit'],
            ], $lines),
            'vat' => array_map(fn ($v) => ['code' => $v['tax_code'] ?? '', 'base' => (float) $v['base'], 'vat' => (float) $v['vat']], $vat),
            'total_debit' => Money::out($d), 'total_credit' => Money::out($c), 'balanced' => $d === $c && $d !== 0,
        ];
    }
}
