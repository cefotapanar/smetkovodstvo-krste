<?php

namespace App\Moduli;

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
 * чија е ставката (клиент, фактури, пазар, картички). Таму ништо не се заклучува, па подоцнежна
 * измена таму никогаш не менува ставка што тука веќе има конто.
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
                    $z[] = ($d['currency'] ?? '') === 'MKD' ? 'сметката '.$d['account'].' ќе се додаде сама' : 'сметката '.($d['account'] ?? '—').' ја нема во „Банкарски сметки“';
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
        foreach ($so->take(self::NAEDNASH) as $e) {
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
                    Krste::prezemen($sega, self::eden($f, $u, $sega->data, $bajti));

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

    private static function eden(Firm $f, User $u, array $d, string $bajti): int
    {
        $ne = fn (string $t) => ValidationException::withMessages(['file' => $t]);
        $i = collect((new Mt940Parser)->parse(Banka::tekst($bajti)))->first(fn ($x) => $x['izvod_broj'] === (string) $d['number'] && $x['account'] === ($d['account'] ?? null))
            ?? throw $ne("Во датотеката го нема изводот {$d['number']} на сметката {$d['account']}.");
        $ba = BankAccount::where('firm_id', $f->id)->where('number', $i['account'])->first() ?? self::novaSmetka($f, $d, $i)
            ?? throw $ne("Сметката {$i['account']} ја нема во „Банкарски сметки“. Внеси ја (Пари → Банкарски сметки), па пробај пак.");
        if ($i['currency'] && $i['currency'] !== $ba->currency) {
            throw $ne("Изводот е во {$i['currency']}, а сметката „{$ba->name}“ е внесена во {$ba->currency}.");
        }
        $redovi = [];
        foreach ($i['entries'] as $n => $x) {
            $r = Banka::red($x);
            $redovi[$n] = [$r, self::rasporedi($f, $ba, $r, self::linija($d['lines'] ?? [], $i['entries'], $n), (string) $i['date'])];
        }

        $s = BankStatement::where('bank_account_id', $ba->id)->where('year', (int) substr((string) $i['date'], 0, 4))->where('number', $i['izvod_broj'])->lockForUpdate()->first();
        if ($s === null) {
            $s = Banka::save($f, $u, ['bank_account_id' => $ba->id, 'number' => $i['izvod_broj'], 'date' => $i['date'], 'opening' => $i['opening'] ?? 0, 'closing' => $i['closing'] ?? 0,
                'rate' => null, 'source' => 'erp', 'rows' => array_merge(...array_column($redovi, 1) ?: [[]])]);
        } else {
            if (Money::cents($s->closing) !== Money::cents($i['closing'] ?? 0)) {
                throw $ne("Извод {$s->number}/{$s->year} веќе е внесен, но со друга крајна состојба.");
            }
            $s->status === 'new' && self::dopolni($f, $u, $s, $redovi);
        }
        BankStatementFile::zachuvaj($s, $bajti, $d['file']['name'] ?? null);

        return $s->id;
    }

    /**
     * Сметката е сопствена и позната во Крсте, па првиот извод ја додава сам. Само денарска:
     * кај девизна контото и валутата ги избира човек.
     */
    private static function novaSmetka(Firm $f, array $d, array $i): ?BankAccount
    {
        if (($d['currency'] ?? '') !== 'MKD' || ($i['currency'] ?: 'MKD') !== 'MKD' || strlen((string) $i['account']) !== 15) {
            return null;
        }
        $banka = ['200' => 'Стопанска банка', '210' => 'НЛБ Банка', '300' => 'Комерцијална банка'][substr($i['account'], 0, 3)] ?? null;
        $ba = BankAccount::firstOrCreate(['firm_id' => $f->id, 'number' => $i['account']],
            ['name' => ($banka ?? 'Сметка '.substr($i['account'], 0, 3)).' — денарска', 'bank' => $banka, 'currency' => 'MKD', 'account_id' => Konta::id($f, 'banka', 'smetka')]);
        AuditLog::note('додадена од извод', 'bank-accounts', $ba->id, $ba->name.' '.$ba->number);

        return $ba;
    }

    /** Само нераспределените ставки: што човекот веќе го средил, останува негово. */
    private static function dopolni(Firm $f, User $u, BankStatement $s, array $redovi): void
    {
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
        $slot = ['vat' => 'ddv', 'retail_days' => 'pazar', 'card_payout' => 'karticki', 'bank_fee' => 'provizija'][$l['purpose'] ?? ''] ?? null;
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

        $fakturi = array_filter($l['documents'] ?? [], fn ($d) => in_array($d['kind'], ['sales_invoice', 'purchase_invoice'], true) && Money::cents($d['amount'] ?? 0) > 0);
        if ($partner && $fakturi) {
            $o = [];
            $ost = Money::cents($r['amount']);
            foreach ($fakturi as $d) {
                $c = min($ost, Money::cents($d['amount']));
                if ($c > 0) {
                    // Поврат на купувач е одлив, но пак по неговото конто.
                    $o[] = ['amount' => Money::db($c), 'account_id' => Banka::kontoPartner($f, $partner, $d['kind'] === 'sales_invoice' ? 'in' : 'out'), 'partner_id' => $partner->id,
                        'doc_number' => trim((string) $d['number']) ?: null] + $r;
                    $ost -= $c;
                }
            }
            if ($ost > 0) {
                $o[] = ['amount' => Money::db($ost), 'account_id' => $o[0]['account_id'], 'partner_id' => $partner->id] + $r;
            }

            return $o;
        }

        $p = Banka::predlog($f, $r, $ba->currency, $datum);
        if ($partner && (! $p['account_id'] || $p['partner_id'])) {
            $p = Banka::zaKlient($f, $partner, $r, $ba->currency);
        }

        return [$p + $r];
    }
}
