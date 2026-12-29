<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Она што Крсте го чита директно од оваа база (KONEKTOR.md): до каде е кај нас неговиот документ. Кај него состојбата
 * не се запишува, па раскнижен документ, празна или вратена база тука се гледаат таму веднаш.
 *
 *   krste_vrska     — еден ред = фирмата е тука и е поврзана. Без него „нема ред“ во другиот не значи „слободен“.
 *   krste_sostojbi  — taken · booking (се книжи во овој миг) · booked · reversed (налогот е сторниран).
 *
 * ⚠ Погледите се ДОГОВОР: колони само се додаваат. Носат факти, не правила — дали сторниран документ е заклучен,
 *   одлучува Крсте („Пробен период“ е кај него). Само поврзани фирми: туѓите не смее да ги гледа.
 * ⚠ „Се книжи“ се споредува со часовникот на базата, затоа и се запишува со него. Истекува само — програма што
 *   паднала среде книжење не смее да ја остави фактурата заклучена.
 */
final class KrstePogled
{
    public const MINUTI = 10;

    public static function postavi(): void
    {
        self::trgni();
        foreach (self::sql() as $sql) {
            DB::statement($sql);
        }
    }

    public static function trgni(): void
    {
        foreach (array_keys(self::sql()) as $ime) {
            DB::statement("DROP VIEW IF EXISTS $ime");
        }
    }

    /** Услов „ознаката уште важи“ — ист во погледот и пред налогот. */
    public static function vazi(string $kolona): string
    {
        return self::sqlite() ? "$kolona > datetime('now', '-".self::MINUTI." minutes')" : "$kolona > (CURRENT_TIMESTAMP - INTERVAL ".self::MINUTI.' MINUTE)';
    }

    /**
     * И за бекапот: `SHOW CREATE VIEW` ја носи сметката на базата од овој сервер, а на друг ја нема.
     *
     * @return array<string, string>  име → SQL
     */
    public static function sql(): array
    {
        $create = self::sqlite() ? 'CREATE VIEW' : 'CREATE ALGORITHM=MERGE VIEW';
        $nalog = self::sqlite() ? "t.code || '-' || j.number || '/' || j.year" : "CONCAT(t.code, '-', j.number, '/', j.year)";

        return [
            'krste_vrska' => "$create krste_vrska AS SELECT f.tax_id AS firm_tax_id FROM firms f JOIN erp_connections c ON c.firm_id = f.id",
            'krste_sostojbi' => "$create krste_sostojbi AS
SELECT f.tax_id AS firm_tax_id, e.kind AS kind, e.external_id AS external_id,
    CASE WHEN COALESCE(d.status, b.status) = 'posted' THEN 'booked' WHEN ".self::vazi('e.booking_at')." THEN 'booking' WHEN e.reversed = 1 THEN 'reversed' ELSE 'taken' END AS state,
    e.taken_hash AS hash, e.taken_number AS number, $nalog AS entry_number, j.date AS entry_date
FROM erp_records e
JOIN firms f ON f.id = e.firm_id
JOIN erp_connections c ON c.firm_id = e.firm_id
LEFT JOIN documents d ON d.id = e.local_id AND e.kind <> 'bank_statement'
LEFT JOIN bank_statements b ON b.id = e.local_id AND e.kind = 'bank_statement'
LEFT JOIN journal_entries j ON j.id = COALESCE(d.journal_entry_id, b.journal_entry_id)
LEFT JOIN journal_types t ON t.id = j.journal_type_id
WHERE e.kind NOT IN ('customer', 'item') AND (e.reversed = 1 OR COALESCE(d.status, b.status) <> 'withdrawn')",
        ];
    }

    private static function sqlite(): bool
    {
        return DB::getDriverName() === 'sqlite';
    }
}
