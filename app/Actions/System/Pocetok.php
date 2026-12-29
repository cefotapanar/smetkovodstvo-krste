<?php

namespace App\Actions\System;

use App\Exceptions\DocumentLocked;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Firm;
use App\Moduli\Krste;
use App\Support\LedgerGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * „Почни од почеток“: книгите на фирмата се празнат, подесувањата остануваат.
 *
 * Само додека трае пробниот период (прекинувачот е во Крсте) — потоа книгите се чуваат по закон и
 * оваа врата е затворена. Во Крсте сè што било преземено или заклучено се враќа „за книжење“: инаку
 * фактурите таму би останале заклучени поради книжење што веќе го нема.
 */
class Pocetok
{
    /** Зборот што човекот го пишува — „Да“ се притиска и по навика. */
    public const ZBOR = 'ИЗБРИШИ';

    /** Редоследот е важен: врските меѓу табелите се RESTRICT; редовите на документите паѓаат заедно со нив. */
    private const TABELI = [
        'open_item_matches' => null, 'payment_orders' => 'налози за плаќање', 'cash_vouchers' => 'благајнички налози', 'bank_statements' => 'изводи', 'documents' => 'фактури и документи',
        'depreciation_runs' => 'пресметки на амортизација', 'payrolls' => 'плати', 'filings' => 'пријави', 'fixed_assets' => 'основни средства', 'employees' => 'вработени',
        'journal_entries' => 'налози', 'bank_rules' => 'правила за изводи врзани со клиент', 'partners' => 'клиенти', 'items' => 'артикли', 'erp_records' => null,
        'closing_steps' => null, 'period_locks' => 'заклучени месеци', 'statement_values' => null, 'attachments' => 'прилози', 'journal_counters' => null,
    ];

    private static function red(Firm $f, string $t): \Illuminate\Database\Query\Builder
    {
        return DB::table($t)->where('firm_id', $f->id)->when($t === 'bank_rules', fn ($q) => $q->whereNotNull('partner_id'));
    }

    /** @return array{allowed: bool, delete: list<array{label: string, count: int}>, keep: string} */
    public function pregled(Firm $f): array
    {
        $o = [];
        foreach (array_filter(self::TABELI) as $t => $ime) {
            if ($n = self::red($f, $t)->count()) {
                $o[] = ['label' => $ime, 'count' => $n];
            }
        }

        return ['allowed' => Krste::povrzana($f) && Krste::proben($f), 'word' => self::ZBOR, 'delete' => $o,
            'keep' => 'корисници, врската со Крсте, контен план и шеми, банкарски сметки, благајни, места на трошок, курсна листа и одговорените прашања'];
    }

    public function run(Firm $f): array
    {
        if (! Krste::povrzana($f)) {
            throw new DocumentLocked('Книгите се празнат само додека фирмата е поврзана со Крсте и трае пробниот период.');
        }
        @set_time_limit(300);
        $brava = Cache::lock("pocetok.{$f->id}", 300);
        if (! $brava->get()) {
            throw new DocumentLocked('Празнењето веќе тече.');
        }
        try {
            // Прекинувачот се чита сега од Крсте: запаметениот знае да е од пред да заврши пробниот период.
            Krste::osvezi($f, true);
            if (! Krste::proben($f)) {
                throw new DocumentLocked('Пробниот период е завршен — книгите се чуваат и не се празнат.');
            }
            $pateki = Attachment::ofFirm($f)->pluck('path')->unique();
            // ⚠ Тригерите бранат и бришење. DDL во MySQL ја затвора трансакцијата, затоа се вадат пред неа и се враќаат по неа.
            LedgerGuard::uninstall();
            try {
                DB::transaction(function () use ($f) {
                    Krste::zakluci($f);
                    \App\Actions\Ledger\Counters::lock($f, 'chain');
                    DB::table('journal_entries')->where('firm_id', $f->id)->whereNotNull('storno_of_id')->update(['storno_of_id' => null]);
                    foreach (array_keys(self::TABELI) as $t) {
                        // Врските за ослободување се читаат пред записите да исчезнат; ако Крсте одбие, сè се враќа.
                        $t === 'erp_records' && Krste::oslobodi($f);
                        self::red($f, $t)->delete();
                    }
                });
            } finally {
                LedgerGuard::install();
            }
        } finally {
            $brava->release();
        }
        foreach ($pateki as $p) {
            Attachment::where('path', $p)->exists() || Storage::disk('local')->delete($p);
        }
        AuditLog::note('почеток', 'system', $f->id, $f->name);

        return ['message' => 'Книгите се празни. Во Крсте сè означено со „Книжи“ пак чека преземање.', 'guard' => LedgerGuard::isInstalled()];
    }
}
