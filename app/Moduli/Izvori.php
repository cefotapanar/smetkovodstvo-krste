<?php

namespace App\Moduli;

use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

/**
 * Од каде настанал налогот — и враќање на изворот по сторно.
 *
 * Документ, извод, плата и сл. се „прокнижени“ сè додека нивниот налог важи.
 * Кога тој ќе се сторнира (од која било страна), изворот се отвора сам и смее
 * да се поправи и прокнижи одново. Едно место, по `journal_entry_id` — модул
 * што сам го прави ова порано или подоцна го заборава.
 */
final class Izvori
{
    /** source_type → [табела, натпис, состојба по сторно] */
    public const TABELI = [
        'document'     => ['documents', 'Документ', 'new'],
        'statement'    => ['bank_statements', 'Извод', 'new'],
        'cash'         => ['cash_vouchers', 'Благајна', 'new'],
        'depreciation' => ['depreciation_runs', 'Амортизација', 'new'],
        'asset'        => ['fixed_assets', 'Отуѓување средство', 'active'],
        'payroll'      => ['payrolls', 'Плата', 'new'],
        'filing'       => ['filings', 'Пријава', 'storno'],
    ];

    public static function afterStorno(JournalEntry $original): void
    {
        $t = self::TABELI[$original->source_type] ?? null;
        if ($t === null) {
            return;
        }
        $set = ['status' => $t[2], 'journal_entry_id' => null, 'updated_at' => now()];
        if ($original->source_type === 'asset') {
            $set += ['disposed_at' => null, 'disposal_kind' => null, 'disposal_amount' => null];
            // Остатокот амортизација книжен со отуѓувањето паѓа заедно со него.
            \App\Models\DepreciationRun::where('journal_entry_id', $original->id)->where('status', 'disposal')->get()->each->delete();
        }
        $ids = in_array($original->source_type, ['document', 'statement'], true) ? DB::table($t[0])->where('journal_entry_id', $original->id)->pluck('id')->all() : [];
        DB::table($t[0])->where('journal_entry_id', $original->id)->update($set);
        if ($ids) {
            Krste::storniran($ids, $original->source_type === 'statement' ? KrsteIzvodi::VID : null);
            // По commit: ЕРП-от што не одговара не смее да запре сторно.
            DB::afterCommit(fn () => Krste::otkluci($ids, $original->source_type === 'statement' ? KrsteIzvodi::VID : null));
        }
    }

    public static function label(?string $type): ?string
    {
        return $type === null ? null : (self::TABELI[$type][1] ?? null);
    }
}
