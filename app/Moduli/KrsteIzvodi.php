<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankStatementFile;
use App\Models\ErpConnection;
use App\Models\ErpRecord;
use App\Models\Firm;
use App\Models\User;
use App\Support\Money;
use App\Support\Mt940Parser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Банкарските изводи од Крсте. Износите се од ОРИГИНАЛОТ на банката, прочитан тука; од Крсте е само
 * чија е ставката (клиент, фактури, пазар, картички). Освежувањето ја менува само ставката што се сменила ТАМУ;
 * што човекот средил тука, а таму е исто, останува негово.
 *
 * Ланецот е како кај фактурите (`Krste::lanec`): „Книжи“ таму → преземен → прокнижен = заклучен таму. Врзување уплата со
 * фактура НЕ е дел од `hash`: уплатите се врзуваат и по книжењето, и тоа не смее да ја запре работата во Крсте.
 */
final class KrsteIzvodi
{
    public const VID = 'bank_statement';

    /** По извод оди и едно барање за датотеката — повеќе од ова не стига пред серверот да го прекине. */
    private const NAEDNASH = 25;

    /** Наши изводи на кои Крсте уште може да им помогне. */
    public static function nedovrsheni(Firm $f): Collection
    {
        return BankStatement::where('firm_id', $f->id)->where('status', 'new')->whereHas('rows', fn ($q) => $q->whereNull('account_id'))->pluck('id');
    }

    public static function redovi(Firm $f, Collection $zapisi): array
    {
        $smetki = BankAccount::where('firm_id', $f->id)->get()->keyBy('number');
        $nashi = BankStatement::where('firm_id', $f->id)->get(['id', 'bank_account_id', 'year', 'number', 'status']);
        $poId = $nashi->keyBy('id');
        $poBroj = $nashi->keyBy(fn ($s) => "{$s->bank_account_id}|{$s->year}|{$s->number}");

        return $zapisi->map(function (ErpRecord $e) use ($smetki, $poId, $poBroj) {
            $d = $e->data;
            $ba = $smetki->get($d['account'] ?? '');
            $z = [];
            if ($e->local_id === null) {
                if (empty($d['file'])) {
                    $z[] = 'оригиналот од банката го нема — прикачи го во Крсте';
                }
                if ($ba === null) {
                    $z[] = 'сметката '.($d['account'] ?? '—').' ќе се додаде сама';
                } elseif ($poBroj->has("{$ba->id}|".substr((string) $d['date'], 0, 4)."|{$d['number']}")) {
                    $z[] = 'веќе е внесен — се дополнува';
                }
            } elseif ($s = $poId->get($e->local_id)) {
                $z[] = $s->status === 'posted' ? 'прокнижен' : 'непрокнижен';
            }
            $zbir = fn (string $k) => Money::out(array_sum(array_map(fn ($l) => Money::cents($l[$k] ?? 0), $d['lines'] ?? [])));

            return ['id' => $e->id, 'external_id' => $e->external_id, 'local_id' => $e->local_id, 'note' => implode(' · ', $z), 'gone' => $e->gone, 'imported_at' => $e->imported_at?->toIso8601String(),
                'data' => ['in' => $zbir('in'), 'out' => $zbir('out'), 'count' => count($d['lines'] ?? []), 'bank_account' => $ba?->name] + array_diff_key($d, ['lines' => 1])];
        })->values()->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array{imported: int, errors: list<array{id: int, label: string, message: string}>, remaining: int}
     */
    public static function uvezi(Firm $f, string $sostojba, array $ids, User $u): array
    {
        $c = ErpConnection::ofFirm($f)->first() ?? throw ValidationException::withMessages(['krste' => 'Врската со Крсте не е поставена.']);
        $n = 0;
        $greshki = [];
        // Без оригинал нема што да се влече; се кажуваат еднаш, на крајот, а не во секој дел.
        [$so, $bez] = ErpRecord::ofFirm($f)->whereIn('id', $ids)->orderBy('external_id')->get()->partition(fn ($e) => ! empty($e->data['file']));
        $ostanati = max(0, $so->count() - self::NAEDNASH);
        foreach ($ostanati ? [] : $bez as $e) {
            $greshki[] = ['id' => $e->id, 'label' => $e->label, 'message' => 'Оригиналот од банката го нема во Крсте — прикачи го таму, па провери повторно.'];
        }
        $del = $so->take(self::NAEDNASH);
        $dal = Krste::lanec($f, self::VID) && $del->isNotEmpty() ? Krste::prati($c, self::VID, 'take', $del) : null;
        foreach ($del as $e) {
            if ($dal !== null && empty($dal[$e->external_id]['ok'])) {
                $greshki[] = ['id' => $e->id, 'label' => $e->label, 'message' => ($dal[$e->external_id]['message'] ?? null) ?: 'Крсте не го даде изводот — провери повторно.'];

                continue;
            }
            try {
                $bajti = Krste::fajl($c, "bank-statements/{$e->external_id}/file");
                if (! hash_equals((string) $e->data['file']['sha256'], hash('sha256', $bajti))) {
                    throw ValidationException::withMessages(['file' => 'Датотеката не стигна цела — пробај пак.']);
                }
                $n += DB::transaction(function () use ($f, $u, $e, $sostojba, $bajti) {
                    $sega = ErpRecord::ofFirm($f)->voSostojba($sostojba)->lockForUpdate()->find($e->id);
                    if ($sega === null) {
                        return 0;       // двоен клик или втор компјутер
                    }
                    if ($sega->hash !== $e->hash) {
                        throw ValidationException::withMessages(['krste' => 'Сменет во меѓувреме — преземи го пак.']);
                    }
                    Krste::prezemen($sega, self::eden($f, $u, $sega->data, $bajti, $sega->local_id ? $sega->imported_data : null));

                    return 1;
                }, 3);
            } catch (ValidationException $x) {
                $greshki[] = ['id' => $e->id, 'label' => $e->label, 'message' => $x->validator->errors()->first()];
            }
        }
        if ($n) {
            AuditLog::note('преземање од Крсте', 'bank-statements', null, "Изводи: {$n}");
        }

        return ['imported' => $n, 'errors' => $greshki, 'remaining' => $ostanati];
    }

    private static function eden(Firm $f, User $u, array $d, string $bajti, ?array $staro = null): int
    {
        $ne = fn (string $t) => ValidationException::withMessages(['file' => $t]);
        $i = self::procitaj($bajti, $d) ?? throw $ne("Во датотеката го нема изводот {$d['number']} на сметката {$d['account']}.");
        $ba = BankAccount::where('firm_id', $f->id)->where('number', $i['account'])->first() ?? self::novaSmetka($f, $d, $i)
            ?? throw $ne("Сметката {$i['account']} ја нема во „Банкарски сметки“. Внеси ја (Пари → Банкарски сметки), па пробај пак.");
        if ($i['currency'] && $i['currency'] !== $ba->currency) {
            throw $ne("Изводот е во {$i['currency']}, а сметката „{$ba->name}“ е внесена во {$ba->currency}.");
        }
        $redovi = $stavki = [];
        foreach ($i['entries'] as $n => $x) {
            $r = Banka::red($x);
            $l = self::linija($d['lines'] ?? [], $i['entries'], $n);
            $stavki[$n] = [$r, $l];
            // Девизната сметка носи и ставки од 0,00 — се бројат, но не се промет.
            $redovi[$n] = [$r, Money::cents($r['amount']) === 0 ? [] : self::rasporedi($f, $ba, $r, $l, (string) $i['date'])];
        }

        $s = BankStatement::where('bank_account_id', $ba->id)->where('year', (int) substr((string) $i['date'], 0, 4))->where('number', $i['izvod_broj'])->lockForUpdate()->first();
        if ($s === null) {
            $s = Banka::save($f, $u, ['bank_account_id' => $ba->id, 'number' => $i['izvod_broj'], 'date' => $i['date'], 'opening' => $i['opening'] ?? 0, 'closing' => $i['closing'] ?? 0,
                'rate' => null, 'source' => 'erp', 'rows' => array_merge(...array_column($redovi, 1) ?: [[]])]);
        } else {
            if (Money::cents($s->closing) !== Money::cents($i['closing'] ?? 0)) {
                throw $ne("Извод {$s->number}/{$s->year} веќе е внесен, но со друга крајна состојба.");
            }
            $s->status === 'new' && self::dopolni($f, $u, $s, $redovi, self::smeneti($staro, $d, $i['entries']));
        }
        Trosoci::odIzvod($f, $u, $s, $stavki);
        BankStatementFile::zachuvaj($s, $bajti, $d['file']['name'] ?? null);

        return $s->id;
    }

    private static function procitaj(string $bajti, array $d): ?array
    {
        return collect((new Mt940Parser)->parse(Banka::tekst($bajti)))->first(fn ($x) => $x['izvod_broj'] === Mt940Parser::broj((string) $d['number']) && $x['account'] === ($d['account'] ?? null));
    }

    /**
     * Видот, ДДВ и бројот на фискалната во Крсте се средуваат и откако изводот е прокнижен (не се во `hash`). Изводот не се
     * допира — само трошоците, и само на ставките што и понатаму плаќаат ист износ трошоци колку што е прокнижено на обврската.
     */
    public static function osveziTrosoci(Firm $f, int $id, array $d): void
    {
        $s = BankStatementFile::ima() ? BankStatement::where('firm_id', $f->id)->where('status', 'posted')->with('original', 'rows')->find($id) : null;
        $u = auth()->user();
        $i = $s?->original && $u ? self::procitaj($s->original->bajti(), $d) : null;
        $po = $i ? Banka::poBanka($s, $s->rows->map(fn ($x) => $x->only(Banka::RED))->all()) : null;
        if ($po === null) {
            return;
        }
        $obvrska = Konta::id($f, 'trosoci', 'obvrska');
        $knizeno = [];
        foreach ($s->rows->values() as $n => $x) {
            if ($po[$n] !== null && $x->account_id === $obvrska) {
                $knizeno[$po[$n]] = ($knizeno[$po[$n]] ?? 0) + Money::cents($x->amount);
            }
        }
        $stavki = [];
        $drugi = false;
        foreach ($i['entries'] as $n => $x) {
            $l = self::linija($d['lines'] ?? [], $i['entries'], $n);
            $trosoci = array_sum(array_map(fn ($t) => Money::cents($t['amount'] ?? 0), Trosoci::vo($l)));
            if (in_array($l['purpose'] ?? null, ['rent', 'regres'], true) || $trosoci === ($knizeno[$n] ?? 0)) {
                $stavki[$n] = [Banka::red($x), $l];
            } elseif (isset($knizeno[$n])) {
                $drugi = true;
            }
        }
        try {
            Trosoci::odIzvod($f, $u, $s, $stavki, $drugi);
        } catch (ValidationException|DocumentLocked $e) {
            report($e);     // освежувањето на сè друго не смее да падне поради еден трошок
        }
    }

    /**
     * Сметката е сопствена и позната во Крсте, па првиот извод ја додава сам: денарската на 100, девизната на 103.
     */
    private static function novaSmetka(Firm $f, array $d, array $i): ?BankAccount
    {
        $valuta = (string) ($d['currency'] ?? '');
        if (($i['currency'] ?: 'MKD') !== $valuta || ! preg_match('/^[A-Z]{3}$/', $valuta) || ($valuta === 'MKD' && strlen((string) $i['account']) !== 15)) {
            return null;
        }
        $banka = ['200' => 'Стопанска банка', '210' => 'НЛБ Банка', '300' => 'Комерцијална банка'][substr($i['account'], 0, 3)] ?? null;
        $ba = BankAccount::firstOrCreate(['firm_id' => $f->id, 'number' => $i['account']],
            $valuta === 'MKD' ? ['name' => ($banka ?? 'Сметка '.substr($i['account'], 0, 3)).' — денарска', 'bank' => $banka, 'currency' => 'MKD', 'account_id' => Konta::id($f, 'banka', 'smetka')]
                : ['name' => "Девизна сметка {$valuta}", 'currency' => $valuta, 'account_id' => Konta::id($f, 'banka', 'smetka_devizna')]);
        AuditLog::note('додадена од извод', 'bank-accounts', $ba->id, $ba->name.' '.$ba->number);

        return $ba;
    }

    /** Што од Крсте значи нешто за книгите; остатокот (адреса на клиент, белешка) не го прави изводот „сменет“. */
    private static function kluch(?array $l): string
    {
        return json_encode([$l['partner']['id'] ?? null, $l['purpose'] ?? null, Money::cents($l['fee'] ?? 0),
            array_map(fn ($d) => [$d['kind'], $d['number'] ?? null, Money::cents($d['amount'] ?? 0), $d['currency'] ?? null, Money::cents($d['currency_amount'] ?? 0),
                // Трошокот се книжи од изводот, па и видот, датумот и целиот износ се дел од него.
                ...($d['kind'] === 'expense' && isset($d['gross']) ? [$d['expense_type'] ?? null, $d['date'] ?? null, Money::cents($d['gross']), isset($d['tax']) ? Money::cents($d['tax']) : null,
                    ...(isset($d['vat']) ? [Money::cents($d['vat']), $d['vat_rate'] ?? null, $d['receipt_number'] ?? null, $d['receipt_date'] ?? null, $d['seller'] ?? null] : [])] : [])],
                $l['documents'] ?? [])], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Дали промената таму нема што да смени тука. Без ланец (`hash`) — само ако тука уште нешто чека конто. Со ланец:
     * кај прокнижен важи `hash` (таму е заклучен, но уплатите и понатаму се врзуваат), кај непрокнижен — секоја разлика по ставка.
     */
    public static function neMenuva(?array $staro, array $novo, bool $knizen, bool $cheka): bool
    {
        if (! isset($novo['hash'], $staro['hash'])) {
            return ! $cheka;
        }

        return $novo['hash'] === $staro['hash'] && ($knizen || array_map(self::kluch(...), $novo['lines'] ?? []) === array_map(self::kluch(...), $staro['lines'] ?? []));
    }

    /** @return array<int, list<string>|null> ставките од банката што Крсте ги сменило: null = чија е, инаку само врските (броевите какви што беа) */
    private static function smeneti(?array $staro, array $novo, array $stavki): array
    {
        if (! isset($novo['hash'], $staro['hash'])) {
            return [];
        }

        $o = [];
        foreach (array_keys($stavki) as $n) {
            [$a, $b] = [self::linija($staro['lines'] ?? [], $stavki, $n), self::linija($novo['lines'] ?? [], $stavki, $n)];
            if (self::kluch($a) !== self::kluch($b)) {
                $o[$n] = self::kluch(['documents' => []] + ($a ?? [])) === self::kluch(['documents' => []] + ($b ?? [])) ? self::broevi($a['documents'] ?? []) : null;
            }
        }

        return $o;
    }

    private static function broevi(iterable $x, string $k = 'number'): array
    {
        return collect($x)->pluck($k)->map(fn ($b) => trim((string) $b))->filter()->sort()->values()->all();
    }

    /** Нашите редови по ставка од банката (една уплата знае да е три реда); null = човекот ги прередил. */
    private static function poStavka(BankStatement $s, array $redovi): ?array
    {
        $ost = $s->rows->values()->all();
        $o = [];
        foreach ($redovi as $n => [$r]) {
            $c = Money::cents($r['amount']);
            while ($c > 0 && $ost && ! $ost[0]->netted && $ost[0]->direction === $r['direction']) {
                $o[$n][] = $x = array_shift($ost);
                $c -= Money::cents($x->amount);
            }
            if ($c !== 0) {
                return null;
            }
            while ($ost && $ost[0]->netted) {
                $o[$n][] = array_shift($ost);
            }
        }

        return $ost ? null : $o;
    }

    /** Нераспределените ставки, и оние што ги сменило Крсте: што човекот веќе го средил, останува негово. */
    private static function dopolni(Firm $f, User $u, BankStatement $s, array $redovi, array $smeneti): void
    {
        if ($smeneti) {
            $po = self::poStavka($s, $redovi) ?? throw ValidationException::withMessages(['rows' => 'Изводот е сменет во Крсте, а ставките тука се прередени рачно — избриши го и преземи го пак.']);
            foreach ($smeneti as $n => $broevi) {
                // Само врската е друга, а човекот тука веќе ја врзал поинаку → неговото останува.
                if ($broevi === null || self::broevi($po[$n] ?? [], 'doc_number') === $broevi) {
                    $po[$n] = $redovi[$n][1];
                }
            }
            Banka::save($f, $u, ['rows' => array_merge(...array_map(fn ($g) => array_map(fn ($x) => is_array($x) ? $x : $x->only(Banka::RED), $g), $po))], $s);
            $s->load('rows');
        }
        $rows = [];
        $smeneto = false;
        foreach ($s->rows as $x) {
            $r = $x->only(Banka::RED);
            $n = $x->account_id ? null : collect($redovi)->search(fn ($y) => $y[0]['direction'] === $x->direction && Money::cents($y[0]['amount']) === Money::cents($x->amount)
                && (string) $y[0]['reference'] === (string) $x->reference && (string) $y[0]['purpose'] === (string) $x->purpose);
            if ($n === null || $n === false || ! array_filter(array_column($redovi[$n][1], 'account_id'))) {
                $rows[] = $r;

                continue;
            }
            array_push($rows, ...$redovi[$n][1]);
            unset($redovi[$n]);
            $smeneto = true;
        }
        $smeneto && Banka::save($f, $u, ['rows' => $rows], $s);
    }

    /** Што знае Крсте за n-тата ставка; без реден број — само ако износот е единствен од двете страни. */
    private static function linija(array $linii, array $stavki, int $n): ?array
    {
        foreach ($linii as $l) {
            if (($l['n'] ?? null) === $n) {
                return $l;
            }
        }
        $kluch = fn (bool $priliv, $iznos) => ($priliv ? '+' : '-').Money::cents($iznos);
        $moj = $kluch($stavki[$n]['dc'] === 'C', $stavki[$n]['amount']);
        $isti = array_filter($linii, fn ($l) => ($l['n'] ?? null) === null && $kluch(($l['in'] ?? 0) > 0, ($l['in'] ?? 0) ?: ($l['out'] ?? 0)) === $moj);

        return count($isti) === 1 && count(array_filter($stavki, fn ($x) => $kluch($x['dc'] === 'C', $x['amount']) === $moj)) === 1 ? reset($isti) : null;
    }

    /** @return list<array> една ставка од банката → нашите ставки (уплата за три фактури е три) */
    private static function rasporedi(Firm $f, BankAccount $ba, array $r, ?array $l, string $datum): array
    {
        $partner = null;
        if ($erp = (int) ($l['partner']['id'] ?? 0)) {
            Krste::soKlient($f, $erp);
            $partner = Krste::partner($f, $erp);
        }
        $slot = ['vat' => 'ddv', 'retail_days' => 'pazar', 'card_payout' => 'karticki', 'bank_fee' => 'provizija', 'fx_purchase' => 'otkup'][$l['purpose'] ?? ''] ?? null;
        // Од 2027 девизната сметка се води во двете програми: добавувачот го затвора нејзиниот извод, а откупот само
        // преминува преку 101. До 2026 неа ја нема, па откупот врзан со фактура е самото плаќање.
        if ($slot === null && $datum >= '2027-01-01' && empty($l['purpose']) && Devizi::jeOtkup($r)) {
            $slot = 'otkup';
        }
        if ($slot) {
            $o = [['account_id' => Konta::id($f, 'banka', $slot), 'partner_id' => null] + $r];
            $fee = Money::cents($l['fee'] ?? 0);
            if ($slot === 'karticki' && isset($l['fee']) && ($fee <= 0 || $fee * 20 > Money::cents($r['amount']) + $fee)) {
                // Провизијата е околу 2 %. Нула или над 5 % значи дека исплатата во Крсте е врзана за погрешен ден:
                // останува без конто, а штом таму се поправи, сама се дополнува.
                return [['account_id' => null, 'partner_id' => null] + $r];
            }
            if ($slot === 'karticki' && $r['direction'] === 'in' && $fee > 0) {
                // Банката легнува нето. Побарувањето од картички се затвора цело, а разликата е провизија.
                $o[] = ['account_id' => $o[0]['account_id'], 'amount' => Money::db($fee), 'netted' => true, 'purpose' => 'Картички: задржана провизија'] + $o[0];
                $o[] = ['account_id' => Konta::id($f, 'banka', 'provizija'), 'direction' => 'out'] + $o[1];
            }

            return $o;
        }

        $lice = self::lice($f, $r, $l, $partner?->id);
        if ($lice !== null) {
            return [$lice + $r];
        }

        $trosoci = Trosoci::vo($l);
        $fakturi = array_filter($l['documents'] ?? [], fn ($d) => in_array($d['kind'], ['sales_invoice', 'purchase_invoice'], true) && Money::cents($d['amount'] ?? 0) > 0);
        $o = [];
        $ost = Money::cents($r['amount']);
        foreach ($trosoci as $d) {
            // Изводот само го плаќа трошокот; самиот трошок е свој налог (`Trosoci`).
            $c = min($ost, Money::cents($d['amount'] ?? 0));
            if ($c > 0) {
                $o[] = ['amount' => Money::db($c), 'account_id' => Konta::id($f, 'trosoci', 'obvrska'), 'partner_id' => null, 'doc_number' => trim((string) ($d['number'] ?? '')) ?: null] + $r;
                $ost -= $c;
            }
        }
        if ($o && ! ($partner && $fakturi)) {
            return $ost > 0 ? [...$o, ['amount' => Money::db($ost), 'account_id' => null, 'partner_id' => null] + $r] : $o;
        }
        if ($partner && $fakturi) {
            $prva = count($o);
            $deviza = null;
            foreach ($fakturi as $d) {
                $c = min($ost, $cel = Money::cents($d['amount']));
                if ($c > 0) {
                    $valuta = $d['currency'] ?? 'MKD';
                    $fc = $ba->currency === 'MKD' && $valuta !== 'MKD' ? (int) round(Money::cents($d['currency_amount'] ?? 0) * $c / $cel) : 0;
                    $fc > 0 && $deviza = [count($o), $c];
                    // Поврат на купувач е одлив, но пак по неговото конто.
                    $o[] = ($fc > 0 ? ['currency' => $valuta, 'fc_amount' => Money::db($fc)] : []) + ['amount' => Money::db($c), 'account_id' => Banka::kontoPartner($f, $partner, $d['kind'] === 'sales_invoice' ? 'in' : 'out'), 'partner_id' => $partner->id,
                        'doc_number' => trim((string) $d['number']) ?: null] + $r;
                    $ost -= $c;
                }
            }
            if ($deviza && $ost > 0 && $ost <= $deviza[1] * 0.03) {
                // Банката наплатила по свој курс: остатокот до нејзиниот износ е дел од плаќањето (курсна разлика), не аванс.
                $o[$deviza[0]]['amount'] = Money::db($deviza[1] + $ost);
                $ost = 0;
            }
            if ($ost > 0) {
                $o[] = ['amount' => Money::db($ost), 'account_id' => $o[$prva]['account_id'] ?? null, 'partner_id' => $partner->id] + $r;
            }

            return $o;
        }

        if (! in_array($l['purpose'] ?? null, [null, 'expense'], true)) {
            // Вид што тука уште не го знаеме: подобро без конто отколку погодено.
            return [['account_id' => null, 'partner_id' => null] + $r];
        }
        $p = Banka::predlog($f, $r, $ba->currency, $datum);
        if ($partner && (! $p['account_id'] || $p['partner_id'])) {
            $p = Banka::zaKlient($f, $partner, $r, $ba->currency);
        }

        return [$p + $r];
    }

    /**
     * Исплата преку УЈП (плата, кирија, регрес) и прилив што не е од купувач. Null = не е таква ставка.
     * Кога бројот на налогот во описот го побива видот од Крсте, ставката останува без конто: бројот го пишува УЈП, видот — човек.
     */
    private static function lice(Firm $f, array $r, ?array $l, ?int $partner): ?array
    {
        $vid = $l['purpose'] ?? null;
        if (! in_array($vid, ['payroll', 'rent', 'regres', 'other_income'], true)) {
            return null;
        }
        $tekst = ($r['purpose'] ?? '').' '.($r['cp_name'] ?? '').' '.($r['reference'] ?? '');
        $eLice = (bool) preg_match('/(?<!\d)910970\d{6}(?!\d)/', $tekst);                            // 910970 + ДДММГГ
        $ePlata = (bool) preg_match('/(?<!\d)910(?:20\d{2})(?:0[1-9]|1[0-2])(?!\d)/', $tekst);        // 910 + ГГГГММ
        $trezor = Banka::trezor($r);
        [$konto, $p] = match (true) {
            $vid === 'other_income' || ($vid === 'payroll' ? $eLice : $ePlata) => [null, null],
            $vid === 'payroll' => [Konta::id($f, 'plata', Banka::plataOdKrste($r)), null],
            $trezor            => [Konta::id($f, 'banka', 'danok_lice'), null],
            $vid === 'regres'  => [Konta::id($f, 'banka', 'regres'), null],
            // Кирија без закуподавач не се знае кому му се должела.
            default            => [$partner ? Konta::id($f, 'banka', 'kirija') : null, $partner],
        };
        $broj = collect(Trosoci::vo($l))->pluck('number')->filter()->unique();

        return ['account_id' => $konto, 'partner_id' => $p, 'doc_number' => $broj->count() === 1 ? $broj->first() : null];
    }
}
