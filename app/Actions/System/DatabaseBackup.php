<?php

namespace App\Actions\System;

use App\Support\KrstePogled;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Бекап во чист PHP (како кај ЕРП-от), со тригерите што ги чуваат книгите. */
class DatabaseBackup
{
    /** Без содржина: сесии и токени не се книги, а во бекап на туѓ диск се ризик. */
    private const PRAZNI = ['sessions', 'cache', 'cache_locks', 'personal_access_tokens', 'password_reset_tokens', 'jobs', 'failed_jobs', 'job_batches'];

    public function download(): StreamedResponse
    {
        $ime = 'smetkovodstvo_backup_'.now()->format('Y-m-d_Hi').'.sql';

        return response()->stream(function () {
            @set_time_limit(0);
            $pdo = DB::connection()->getPdo();
            $e = function (string $s) {
                echo $s;
                @ob_flush();
                @flush();
            };
            // Една слика на сите табели — налог книжен среде дампот не смее да влезе без ставките.
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();
            try {
                $e('-- Сметководство КРСТЕ '.config('version.number').' — '.now()->format('Y-m-d H:i:s')."\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
                foreach (array_map(fn ($r) => array_values((array) $r)[0], DB::select('SHOW TABLES')) as $t) {
                    $sql = DB::select("SHOW CREATE TABLE `$t`")[0]->{'Create Table'} ?? null;
                    if (! $sql) {
                        continue;
                    }
                    $e("DROP TABLE IF EXISTS `$t`;\n$sql;\n\n");
                    if (in_array($t, self::PRAZNI, true)) {
                        continue;
                    }
                    foreach (DB::table($t)->cursor() as $r) {
                        $r = (array) $r;
                        $e("INSERT INTO `$t` (`".implode('`,`', array_keys($r)).'`) VALUES ('.implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($r))).");\n");
                    }
                    $e("\n");
                }
                // Погледот го чита Крсте; без него вратена база би била „нема врска“ (`SHOW CREATE TABLE` го прескокнува).
                foreach (KrstePogled::sql() as $ime => $sql) {
                    $e("DROP VIEW IF EXISTS $ime;\n$sql;\n\n");
                }
                $e("DELIMITER ;;\n");
                foreach (DB::select('SHOW TRIGGERS') as $t) {
                    $e("CREATE TRIGGER `{$t->Trigger}` {$t->Timing} {$t->Event} ON `{$t->Table}` FOR EACH ROW {$t->Statement};;\n");
                }
                $e("DELIMITER ;\nSET FOREIGN_KEY_CHECKS=1;\n-- КРАЈ\n");
            } finally {
                DB::rollBack();
            }
        }, 200, ['Content-Type' => 'application/sql; charset=utf-8', 'Content-Disposition' => 'attachment; filename="'.$ime.'"', 'X-Accel-Buffering' => 'no']);
    }
}
