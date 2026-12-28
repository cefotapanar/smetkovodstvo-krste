<?php

namespace App\Resursi;

use App\Models\ExchangeRate;
use App\Models\User;
use App\Moduli\Kursevi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Kurs extends Resurs
{
    public string $permission = 'bank';

    public string $model = ExchangeRate::class;

    public bool $firmScoped = false;

    public array $collectionActions = ['fetch'];

    public function filter(Builder $q, Request $r): Builder
    {
        return $this->period($q, $r)->when($r->query('currency'), fn ($b, $v) => $v === 'main' ? $b->whereIn('currency', ['EUR', 'USD', 'GBP', 'CHF']) : $b->where('currency', strtoupper($v)))->orderByDesc('date')
            ->orderByRaw("CASE currency WHEN 'EUR' THEN 0 WHEN 'USD' THEN 1 WHEN 'GBP' THEN 2 WHEN 'CHF' THEN 3 ELSE 4 END")->orderBy('currency');
    }

    public function rules(Request $r, ?Model $m): array
    {
        return ['date' => $this->date(true), 'currency' => ['required', 'string', 'size:3', 'alpha'], 'rate' => ['required', 'numeric', 'gt:0']];
    }

    public function attributes(): array
    {
        return ['date' => 'датум', 'currency' => 'валута', 'rate' => 'курс'];
    }

    public function save(array $data, User $u, ?Model $m): Model
    {
        // Курсната листа е заедничка за сите фирми, а за еден ден има само еден курс.
        return ExchangeRate::updateOrCreate(['date' => $data['date'], 'currency' => strtoupper($data['currency'])], ['rate' => $data['rate'], 'source' => 'manual']);
    }

    public function row(Model $m): array
    {
        return ['id' => $m->id, 'date' => self::d($m->date), 'currency' => $m->currency, 'rate' => (float) $m->rate, 'source' => $m->source === 'nbrm' ? 'НБРСМ' : 'Рачно'];
    }

    public function name(Model $m): string
    {
        return $m->currency.' '.self::d($m->date);
    }

    public function allFetch(Request $r): array
    {
        $d = $r->validate(['from' => $this->date(true), 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        try {
            $n = Kursevi::povlechi($d['from'], $d['to']);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            $n = 0;
        }

        return ['message' => $n > 0 ? "Повлечени курсеви: {$n}." : 'НБРСМ не одговори или нема листа за тој период. Курсот може и рачно да се внесе.', 'count' => $n];
    }
}
