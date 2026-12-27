<?php

namespace App\Moduli;

use App\Models\Firm;
use App\Models\Parameter;
use Illuminate\Validation\ValidationException;

/** Вредност на параметар што важи на даден ДЕН — стара пресметка пуштена пак дава исто. */
final class Params
{
    public static function find(string $key, string $date, ?Firm $firm = null): ?Parameter
    {
        return Parameter::where('key', $key)
            ->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('firm_id')->when($firm, fn ($w) => $w->orWhere('firm_id', $firm->id)))
            // Сопствената вредност на фирмата е пред законската; потоа најновата.
            ->orderByRaw('CASE WHEN firm_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->first();
    }

    public static function num(string $key, string $date, ?Firm $firm = null): float
    {
        $p = self::find($key, $date, $firm);
        if ($p === null || ! is_numeric($p->value)) {
            throw ValidationException::withMessages(['parametar' => "Нема вредност за „{$key}“ на {$date} — Поставки → Параметри."]);
        }

        return (float) $p->value;
    }
}
