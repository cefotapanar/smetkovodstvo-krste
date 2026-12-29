<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** Оригиналниот MT940 на еден извод (непроменет). */
class BankStatementFile extends Model
{
    protected $guarded = [];

    /** Меѓу објавата и „Мигрирај“ табелата ја нема, а прегледите мора да работат. */
    public static function ima(): bool
    {
        return Schema::hasTable('bank_statement_files');
    }

    public static function zachuvaj(BankStatement $s, string $bajti, ?string $ime): void
    {
        self::firstOrCreate(['bank_statement_id' => $s->id], ['name' => $ime ? mb_substr(basename($ime), 0, 255) : null, 'sha256' => hash('sha256', $bajti), 'content' => base64_encode($bajti)]);
    }

    public function bajti(): string
    {
        return (string) base64_decode($this->content);
    }
}
