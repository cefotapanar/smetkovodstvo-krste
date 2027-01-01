<?php

namespace App\Moduli;

use App\Actions\Ledger\OpenItems;
use App\Exceptions\DocumentLocked;
use App\Models\BankAccount;
use App\Models\BankRule;
use App\Models\BankStatement;
use App\Models\BankStatementFile;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\OpenItemMatch;
use App\Models\Partner;
use App\Models\PartnerAccount;
use App\Models\User;
use App\Support\Money;
use App\Support\Mt940Parser;
use App\Support\Smetka;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Изводи: увоз MT940 со предлог за контирање, проверка на салдото, книжење. */
final class Banka
{
    /** Трезор (ДДВ, данок, придонеси) — една сметка за СИТЕ давачки, никогаш не се учи за клиент. */
    private const TREZOR = '100000000063095';

    /** Полињата на една ставка што се запишуваат. */
    public const RED = ['direction', 'amount', 'account_id', 'partner_id', 'cost_center_id', 'doc_number', 'match_line_id', 'purpose', 'code', 'cp_name', 'cp_account', 'reference', 'netted', 'currency', 'fc_amount'];

    public static function save(Firm $firm, User $user, array $data, ?BankStatement $s = null): BankStatement
    {
        if ($s && $s->status !== 'new') {
            throw new DocumentLocked('Изводот е прокнижен — прво сторнирај го налогот.');
        }

        return DB::transaction(function () use ($firm, $user, $data, $s) {
            $s ??= new BankStatement(['firm_id' => $firm->id, 'created_by' => $user->id]);
            $s->fill(array_intersect_key($data, array_flip(['bank_account_id', 'number', 'date', 'opening', 'closing', 'rate', 'source'])));
            $s->year = (int) substr((string) $s->date, 0, 4);
            $valuta = BankAccount::whereKey($s->bank_account_id)->value('currency') ?: 'MKD';
            if ($valuta === 'MKD') {
                $s->rate = 1;
            } elseif (! $s->rate || (float) $s->rate == 1.0) {
                // Без курс девизниот извод би се книжел 1 : 1 — милион пати поопасно од порака.
                $den = substr((string) $s->date, 0, 10);
                $s->rate = Kursevi::zaIliPovlechi($valuta, $den)
                    ?? throw ValidationException::withMessages(['rate' => "Нема курс за {$valuta} на ".date('d.m.Y', strtotime($den)).' — внеси го рачно.']);
            }
            if (BankStatement::where('bank_account_id', $s->bank_account_id)->where('year', $s->year)->where('number', $s->number)
                ->when($s->id, fn ($q) => $q->where('id', '!=', $s->id))->exists()) {
                throw ValidationException::withMessages(['number' => "Извод {$s->number}/{$s->year} за оваа сметка веќе постои."]);
            }
            $s->save();

            if (array_key_exists('rows', $data)) {
                $s->rows()->delete();
                $rows = $data['rows'] ?? [];
                ksort($rows);
                $no = 0;
                $zadrzano = array_sum(array_map(fn ($r) => empty($r['netted']) ? 0 : ($r['direction'] === 'in' ? 1 : -1) * Money::cents($r['amount']), $rows));
                if ($zadrzano !== 0) {
                    throw ValidationException::withMessages(['rows' => 'Задржаната провизија има две ставки (прилив и одлив) — мора да се со ист износ.']);
                }
                foreach ($rows as $r) {
                    $r['amount'] = Money::db(Money::cents($r['amount']));
                    $s->rows()->create(['line_no' => ++$no] + array_intersect_key($r, array_flip(self::RED)));
                    self::nauci($firm, $r['partner_id'] ?? null, $r['cp_account'] ?? null, $r['cp_name'] ?? null);
                }
                $s->unsetRelation('rows');
            }

            return $s;
        });
    }

    /** Од банката (увоз или Крсте), не внесен рачно: датотеката е оригинал и не се менува. */
    public static function odBanka(BankStatement $s): bool
    {
        return $s->source !== 'manual';
    }

    /**
     * Што го дала банката останува какво што е: сметката, бројот, датумот, салдата и секоја ставка (износ, насока, страна, опис, шифра).
     * Ставка смее само да се подели — збирот останува износот од банката.
     */
    public static function proveriOriginal(BankStatement $s, array $data): void
    {
        if (! self::odBanka($s)) {
            return;
        }
        $isto = ['bank_account_id' => (int) ($data['bank_account_id'] ?? $s->bank_account_id) === (int) $s->bank_account_id, 'number' => trim((string) ($data['number'] ?? $s->number)) === trim((string) $s->number),
            'date' => substr((string) ($data['date'] ?? $s->date), 0, 10) === substr((string) $s->date, 0, 10), 'opening' => Money::cents($data['opening'] ?? $s->opening) === Money::cents($s->opening),
            'closing' => Money::cents($data['closing'] ?? $s->closing) === Money::cents($s->closing)];
        if ($pole = array_search(false, $isto, true)) {
            throw ValidationException::withMessages([$pole => 'Сметката, бројот, датумот и состојбите се од банката и не се менуваат.']);
        }
        if (array_key_exists('rows', $data) && self::poBanka($s, $data['rows'] ?? []) === null) {
            throw ValidationException::withMessages(['rows' => 'Износот, насоката, страната, описот и шифрата се од банката и не се менуваат. Ставка може само да се подели, со ист збир.']);
        }
    }

    /**
     * Валутата на ставка платена од денарска сметка ја дава Крсте, а програмата не ја праќа назад: при измена се презема од
     * постојната ставка кон истиот клиент и документ, а поделена — сразмерно.
     */
    public static function soValuta(BankStatement $s, array $redovi): array
    {
        $stari = $s->rows->filter(fn ($x) => $x->fc_amount !== null)->all();
        foreach ($redovi as $i => $r) {
            foreach ($stari as $k => $x) {
                if ((int) ($r['partner_id'] ?? 0) === (int) $x->partner_id && trim((string) ($r['doc_number'] ?? '')) === (string) $x->doc_number
                    && $r['direction'] === $x->direction && trim((string) ($r['reference'] ?? '')) === (string) $x->reference) {
                    $fc = (int) round(Money::cents($x->fc_amount) * Money::cents($r['amount']) / Money::cents($x->amount));
                    $redovi[$i] = ['currency' => $x->currency, 'fc_amount' => Money::db($fc)] + $r;
                    unset($stari[$k]);
                    break;
                }
            }
        }

        return $redovi;
    }

    /**
     * Која ставка на банката е секој ред (уплата за три фактури е три реда од иста ставка); null = не се тие ставки.
     * Задржаната провизија (`netted`) ја нема на изводот, па и тука е без број.
     *
     * @return array<int|string, int|null>|null
     */
    public static function poBanka(BankStatement $s, iterable $redovi): ?array
    {
        $moi = $s->rows->map(fn ($x) => $x->only(self::RED))->all();
        if (BankStatementFile::ima() && $s->original) {
            $i = (new Mt940Parser)->parse(self::tekst($s->original->bajti()))[0] ?? null;
            $od = self::redovi($i['entries'] ?? []);
            // Изменет пред да се заклучи: тогаш мерка е она што стои, инаку не би можел никогаш да се зачува.
            if (self::raspredeli($od, $moi) !== null) {
                return self::raspredeli($od, $redovi);
            }
        }
        $od = [];
        foreach ($moi as $r) {
            if (! $r['netted']) {
                $k = self::otisok($r);
                $od[$k] = isset($od[$k]) ? ['amount' => Money::db(Money::cents($od[$k]['amount']) + Money::cents($r['amount']))] + $od[$k] : $r;
            }
        }

        return self::raspredeli(array_values($od), $redovi);
    }

    private static function otisok(array $r): string
    {
        return json_encode([$r['direction'], ...array_map(fn ($k) => trim(preg_replace('/\s+/u', ' ', (string) ($r[$k] ?? ''))), ['purpose', 'code', 'cp_name', 'cp_account', 'reference'])], JSON_UNESCAPED_UNICODE);
    }

    private static function raspredeli(array $od, iterable $redovi): ?array
    {
        $cel = array_map(fn ($r) => Money::cents($r['amount']), $od);
        $ost = $cel;
        $kluch = array_map(self::otisok(...), $od);
        $o = [];
        foreach ($redovi as $i => $r) {
            if (! empty($r['netted'])) {
                $o[$i] = null;

                continue;
            }
            $c = Money::cents($r['amount']);
            $moze = array_filter(array_keys($kluch, self::otisok($r), true), fn ($n) => $ost[$n] >= $c);
            // Почната ставка прво се довршува; инаку онаа со точно тој износ (две исти провизии во ист ден).
            usort($moze, fn ($a, $b) => [$ost[$b] < $cel[$b], $ost[$b] === $c] <=> [$ost[$a] < $cel[$a], $ost[$a] === $c] ?: $a <=> $b);
            if ($moze === []) {
                return null;
            }
            $ost[$o[$i] = $moze[0]] -= $c;
        }

        return array_filter($ost) ? null : $o;
    }

    private static function nauci(Firm $firm, ?int $partner, ?string $smetka, ?string $ime): void
    {
        $smetka = Smetka::domashna($smetka);
        if ($partner && strlen($smetka) >= 10 && $smetka !== self::TREZOR && ! self::bankata($firm, $ime, $smetka)) {
            PartnerAccount::firstOrCreate(['firm_id' => $firm->id, 'number' => $smetka], ['partner_id' => $partner]);
        }
    }

    public static function trezor(array $r): bool
    {
        return Smetka::domashna($r['cp_account'] ?? '') === self::TREZOR;
    }

    /** Банката каде што ни е сметката: од нејзините сметки одат провизија, пазар, картички, налози на шалтер — никогаш „клиент по сметка“. */
    private static function bankata(Firm $firm, ?string $ime, ?string $smetka): bool
    {
        return preg_match('/БАНКА|(^|[^\p{L}])(НЛБ|NLB|BANK)/u', mb_strtoupper((string) $ime))
            && BankAccount::where('firm_id', $firm->id)->where('number', 'like', substr(Smetka::domashna($smetka), 0, 3).'%')->exists();
    }

    /** Бајти од банката → текст: UTF-8, а знае да дојде и Windows-1251. */
    public static function tekst(string $bajti): string
    {
        $bajti = str_starts_with($bajti, "\xEF\xBB\xBF") ? substr($bajti, 3) : $bajti;

        return mb_check_encoding($bajti, 'UTF-8') ? $bajti : (string) iconv('CP1251', 'UTF-8//IGNORE', $bajti);
    }

    /** Ставка од парсерот → ставка на изводот. */
    public static function red(array $e): array
    {
        return ['direction' => $e['dc'] === 'C' ? 'in' : 'out', 'amount' => Money::db(Money::cents($e['amount'])), 'purpose' => $e['purpose'],
            'code' => $e['code'], 'cp_name' => $e['cp_name'], 'cp_account' => $e['cp_account'], 'reference' => $e['bank_ref']];
    }

    /** Девизната сметка носи и ставки од 0,00 (известување за налог) — не се промет. */
    private static function redovi(array $entries): array
    {
        return array_values(array_filter(array_map(self::red(...), $entries), fn ($r) => Money::cents($r['amount']) !== 0));
    }

    /** @return array{created: list<int>, skipped: list<string>} */
    public static function uvezi(Firm $firm, User $user, string $raw, ?string $ime = null): array
    {
        $izvodi = (new Mt940Parser)->parse(self::tekst($raw));
        if ($izvodi === []) {
            throw ValidationException::withMessages(['raw' => 'Во датотеката нема ниту еден извод (MT940).']);
        }
        $novi = $preskok = [];
        foreach ($izvodi as $i) {
            $ba = BankAccount::where('firm_id', $firm->id)->where('number', $i['account'])->first();
            $koj = "Извод {$i['izvod_broj']} од {$i['date']}";
            $original = count($izvodi) === 1 ? $raw : $i['raw'];
            if (! $ba) {
                $preskok[] = "$koj: сметката {$i['account']} ја нема во „Банкарски сметки“.";

                continue;
            }
            if ($i['currency'] && $i['currency'] !== $ba->currency) {
                $preskok[] = "$koj: изводот е во {$i['currency']}, а сметката „{$ba->name}“ е внесена во {$ba->currency}.";

                continue;
            }
            $god = (int) substr((string) $i['date'], 0, 4);
            if ($ima = BankStatement::where('bank_account_id', $ba->id)->where('year', $god)->where('number', $i['izvod_broj'])->first()) {
                // Внесен пред да се чуваат оригиналите (или рачно) — датотеката се додава кон него.
                Money::cents($ima->closing) === Money::cents($i['closing'] ?? 0) && BankStatementFile::zachuvaj($ima, $original, $ime);
                $preskok[] = "$koj: веќе е внесен.";

                continue;
            }
            $rows = array_map(fn ($r) => self::predlog($firm, $r, $ba->currency, (string) $i['date']) + $r, self::redovi($i['entries']));
            $novo = self::save($firm, $user, [
                'bank_account_id' => $ba->id, 'number' => $i['izvod_broj'], 'date' => $i['date'], 'opening' => $i['opening'] ?? 0,
                'closing' => $i['closing'] ?? 0, 'rate' => null, 'source' => 'mt940', 'rows' => $rows,
            ]);
            BankStatementFile::zachuvaj($novo, $original, $ime);
            $novi[] = $novo->id;
        }

        return ['created' => $novi, 'skipped' => $preskok];
    }

    /** Конто/клиент/фактура за ставка: правило на фирмата → сметка → име → вграденото. */
    public static function predlog(Firm $firm, array $r, string $valuta = 'MKD', ?string $datum = null): array
    {
        $tekst = mb_strtoupper(($r['purpose'] ?? '').' '.($r['cp_name'] ?? ''));
        foreach (BankRule::where('firm_id', $firm->id)->orderBy('sort')->orderBy('id')->get() as $p) {
            if ($p->direction && $p->direction !== $r['direction']) {
                continue;
            }
            $vo = mb_strtoupper((string) match ($p->field) {
                'name' => $r['cp_name'] ?? '', 'code' => $r['code'] ?? '', 'account' => $r['cp_account'] ?? '', default => $r['purpose'] ?? '' });
            if ($vo !== '' && str_contains($vo, mb_strtoupper($p->contains))) {
                $out = ['account_id' => $p->account_id, 'partner_id' => $p->partner_id];

                return $p->partner_id ? self::faktura($firm, $out, $r, $valuta) : $out;
            }
        }

        $konto = fn (string $slot) => ['account_id' => Konta::id($firm, 'banka', $slot), 'partner_id' => null];
        // Денарите за откуп излегуваат од една сметка, девизите влегуваат на друга.
        if ($r['direction'] === ($valuta === 'MKD' ? 'out' : 'in') && Devizi::jeOtkup($r)) {
            return $konto('otkup');
        }
        if ($r['direction'] === 'out' && (($r['code'] ?? '') === '666' || str_contains($tekst, 'ПРОВИЗИ'))) {
            return $konto('provizija');
        }
        if ($r['direction'] === 'out' && preg_match('/(^|[^\p{L}])ДДВ([^\p{L}]|$)/u', $tekst)) {
            return $konto('ddv');
        }
        if ($r['direction'] === 'in' && preg_match('/ПОС ТЕРМИНАЛ|ПОС УРЕД/u', $tekst)) {
            return $konto('karticki');
        }
        if ($r['direction'] === 'in' && (in_array($r['code'] ?? '', ['800', 'CASH'], true) || preg_match('/ДНЕВЕН ПРОМЕТ|ДНЕВЕН ПАЗАР|NLBSF|ЦДС/u', $tekst))) {
            return $konto('pazar');
        }

        if ($r['direction'] === 'out' && $valuta === 'MKD' && ($slot = self::plata($r))) {
            return ['account_id' => Konta::id($firm, 'plata', $slot), 'partner_id' => null];
        }

        if (self::bankata($firm, $r['cp_name'] ?? null, $r['cp_account'] ?? null)) {
            return ['account_id' => null, 'partner_id' => null];
        }

        $p = PartnerAccount::where('firm_id', $firm->id)->where('number', Smetka::domashna($r['cp_account'] ?? ''))->value('partner_id')
            ?? self::poIme($firm, $r['cp_name'] ?? null);
        if (! $p) {
            // Прилив на девизна сметка без познат клиент, а денарите за откуп веќе излегле.
            if ($valuta !== 'MKD' && $r['direction'] === 'in' && $datum && ($kurs = Kursevi::zaIliPovlechi($valuta, $datum))
                && Devizi::drugaStrana($firm, Konta::id($firm, 'banka', 'otkup'), -1, (int) round(Money::cents($r['amount']) * $kurs), $datum)) {
                return $konto('otkup');
            }

            return ['account_id' => null, 'partner_id' => null];
        }

        return self::zaKlient($firm, Partner::findOrFail($p), $r, $valuta);
    }

    /**
     * Плата кога Крсте рекло дека е плата (`purpose` payroll): тогаш и „Danok“ е од платата, а секое друго име е вработен.
     */
    public static function plataOdKrste(array $r): string
    {
        return self::plata(['code' => null] + $r) ?? (str_starts_with(mb_strtolower(trim((string) ($r['cp_name'] ?? ''))), 'danok') ? 'danok' : 'neto');
    }

    /**
     * Плата (101) и придонесите од МПИН: имињата на сметките на фондовите ги пишува банката.
     * ⚠ „Danok“ намерно НЕ: ист назив има и данокот на кирија, а тој е друга обврска — го бира човекот.
     */
    private static function plata(array $r): ?string
    {
        $ime = mb_strtolower(trim((string) ($r['cp_name'] ?? '')));

        return match (true) {
            ($r['code'] ?? '') === '101'         => 'neto',
            str_starts_with($ime, 'penzisk')     => 'pio',
            str_starts_with($ime, 'zdravstvo')   => 'zdravstvo',
            str_starts_with($ime, '0.5% dodatn') => 'dop_zdravstvo',
            str_starts_with($ime, 'vrabotuvanj') => 'vrabotuvanje',
            default                              => null,
        };
    }

    /** Познат клиент: неговото конто, и фактурата ако се препознава. */
    public static function zaKlient(Firm $firm, Partner $p, array $r, string $valuta = 'MKD'): array
    {
        return self::faktura($firm, ['account_id' => self::kontoPartner($firm, $p, $r['direction']), 'partner_id' => $p->id], $r, $valuta);
    }

    /** Истото конто на кое се книжи неговата фактура — инаку уплатата не ја затвора. */
    public static function kontoPartner(Firm $firm, Partner $p, string $nasoka): int
    {
        [$vid, $slot] = $nasoka === 'in' ? ['prodazba', 'kupuvac'] : ['nabavka', 'dobavuvac'];

        return match (true) {
            ! in_array($p->country, ['MK', null, ''], true) => Konta::id($firm, $vid, $slot.'_stranstvo'),
            (bool) $p->is_related => Konta::id($firm, $vid, $slot.'_povrzan'),
            default => Konta::id($firm, 'banka', $slot),
        };
    }

    private static function poIme(Firm $firm, ?string $ime): ?int
    {
        $cisto = function ($s) {
            $s = preg_replace('/[^\p{L}\d]+/u', ' ', preg_replace('/\b(ДООЕЛ|ДОО|АД|ТП|ДПТУ|ДТУ|СКОПЈЕ|ЕКСПОРТ|ИМПОРТ|УВОЗ|ИЗВОЗ)\b/u', ' ', mb_strtoupper((string) $s)));

            return trim(preg_replace('/ +/', ' ', preg_replace('/\b(CO LTD|LTD|LIMITED|GMBH|INC|LLC|SP Z O O|S R O|SRO|D O O|DOO|SRL|KFT|EOOD|OOD)\b/u', ' ', $s)));
        };
        $n = $cisto($ime);
        if (mb_strlen($n) < 4) {
            return null;
        }
        // Само точно едно совпаѓање — „АГРО“ што одговара на тројца не е предлог туку грешка.
        $najdeni = Partner::where('firm_id', $firm->id)->where('is_active', true)->get(['id', 'name'])->filter(fn ($p) => $cisto($p->name) === $n);

        return $najdeni->count() === 1 ? $najdeni->first()->id : null;
    }

    /** Отворена фактура: бројот да е во описот, или точно една со ист износ. */
    private static function faktura(Firm $firm, array $out, array $r, string $valuta = 'MKD'): array
    {
        if (! $out['account_id']) {
            return $out;
        }
        $znak = $r['direction'] === 'in' ? 1 : -1;
        $iznos = Money::cents($r['amount']);
        $otvoreni = app(OpenItems::class)->list($firm, $out['partner_id'], $out['account_id'])->filter(fn ($o) => ($valuta === 'MKD' ? $o['remaining'] : ($o['currency'] === $valuta ? $o['fc_remaining'] : 0)) * $znak > 0);
        $broj = $otvoreni->first(fn ($o) => $o['doc_number'] && mb_strlen($o['doc_number']) >= 3 && str_contains(mb_strtoupper((string) $r['purpose']), mb_strtoupper($o['doc_number'])));
        $isti = $otvoreni->filter(fn ($o) => abs(Money::cents($valuta === 'MKD' ? $o['remaining'] : $o['fc_remaining'])) === $iznos);
        $o = $broj ?? ($isti->count() === 1 ? $isti->first() : null);

        return $o ? $out + ['match_line_id' => $o['line_id'], 'doc_number' => $o['doc_number']] : $out;
    }

    /** Почетна + уплати − исплати треба да е крајна; разликата значи дека фали ставка. */
    public static function razlika(BankStatement $s): int
    {
        $c = Money::cents($s->opening);
        foreach ($s->rows as $r) {
            $c += ($r->direction === 'in' ? 1 : -1) * Money::cents($r->amount);
        }

        return Money::cents($s->closing) - $c;
    }

    /**
     * Фактурата прокнижена ПО внесувањето на изводот: ставката го носи нејзиниот број, а врска уште нема.
     * Се врзува по точно ист број кај истиот клиент и конто, дури сега — пред книжење.
     */
    private static function vrzi(Firm $firm, BankStatement $s): void
    {
        $otvoreni = [];
        foreach ($s->rows as $r) {
            if ($r->match_line_id || ! $r->partner_id || ! $r->account_id || ! $r->doc_number) {
                continue;
            }
            $znak = $r->direction === 'in' ? 1 : -1;
            $isti = ($otvoreni["{$r->partner_id}|{$r->account_id}"] ??= app(OpenItems::class)->list($firm, $r->partner_id, $r->account_id))
                ->filter(fn ($o) => $o['doc_number'] === $r->doc_number && $o['remaining'] * $znak > 0 && (($v = $s->bankAccount->currency === 'MKD' ? $r->currency : $s->bankAccount->currency) === null || $o['currency'] === $v));
            if ($isti->count() === 1) {
                $r->match_line_id = $isti->first()['line_id'];
            }
        }
    }

    /** @return list<array<string, mixed>> */
    public static function stavki(BankStatement $s): array
    {
        $s->loadMissing('rows.account', 'rows.partner', 'bankAccount');
        $firm = Firm::findOrFail($s->firm_id);
        self::vrzi($firm, $s);
        $valuta = $s->bankAccount->currency;
        $kurs = $valuta === 'MKD' ? 1.0 : (float) $s->rate;
        $den = fn (int $c) => (int) round($c * $kurs);
        $lines = [];
        $vkupno = ['in' => 0, 'out' => 0];
        $fc = ['in' => 0, 'out' => 0];
        $otkup = Konta::id($firm, 'banka', 'otkup');
        $datum = substr((string) $s->date, 0, 10);
        $sostojba = $zemeni = [];
        foreach ($s->rows as $r) {
            if (! $r->account_id) {
                throw ValidationException::withMessages(['rows' => "Ставка {$r->line_no} ({$r->cp_name}) нема конто."]);
            }
            $c = Money::cents($r->amount);
            $m = $den($c);
            if (! $r->netted) {
                $vkupno[$r->direction] += $m;
                $fc[$r->direction] += $c;
            }
            $znak = $r->direction === 'out' ? 1 : -1;
            $l = ['account_id' => $r->account_id, 'partner_id' => $r->partner_id, 'cost_center_id' => $r->cost_center_id, 'doc_number' => $r->doc_number,
                'debit' => Money::db($r->direction === 'out' ? $m : 0), 'credit' => Money::db($r->direction === 'in' ? $m : 0),
                'description' => trim(($r->cp_name && ! $r->partner_id ? $r->cp_name.' · ' : '').$r->purpose)
                    // Девизниот извод нема ни страна ни опис.
                    ?: ($r->account_id === $otkup ? 'Купопродажба на девизи' : ($r->doc_number ? "Плаќање {$r->doc_number}" : null)), 'match_line_id' => $r->match_line_id];
            if ($r->account_id === $otkup) {
                // Двете страни на откупот се затвораат точно; разликата до средниот курс е расход/приход.
                $para = Devizi::drugaStrana($firm, $otkup, $znak, $m, $datum, $zemeni);
                $d = $para ? $znak * $m + Money::cents($para->debit) - Money::cents($para->credit) : 0;
                $lines[] = ['debit' => Money::db($znak > 0 ? $m - $d : 0), 'credit' => Money::db($znak < 0 ? $m + $d : 0), '_otkup' => $para?->id] + $l;
                $zemeni[] = $para?->id ?? 0;
                if ($d !== 0) {
                    $lines[] = Devizi::red(Konta::id($firm, 'banka', $d > 0 ? 'otkup_rashod' : 'otkup_prihod'), $d, 'Откуп на девизи — разлика до средниот курс');
                }

                continue;
            }
            // Валутата е само на побарувања, обврски и пари: провизија во евра е трошок во денари, не се преценува.
            // Фактура во валута платена со картичка од денарска сметка: денарите се од банката, валутата од Крсте.
            [$val, $cf] = $valuta !== 'MKD' ? [$valuta, $c] : ($r->partner_id && $r->fc_amount !== null ? [$r->currency, Money::cents($r->fc_amount)] : [null, 0]);
            if ($val && in_array($r->account->code[0], ['0', '1', '2'], true)) {
                $l += ['currency' => $val, 'fc_amount' => Money::db($znak * $cf)];
                $z = null;
                if ($r->match_line_id && $r->partner_id) {
                    $k = $r->partner_id.'|'.$r->account_id.'|'.$val;
                    $sostojba[$k] ??= Devizi::otvoreni($firm, $r->partner_id, $r->account_id, $val);
                    $z = Devizi::zemi($sostojba[$k], $r->match_line_id, $cf, $m, $znak);
                }
                if ($z) {
                    $l = ['debit' => Money::db(max($z['glavno'], 0)), 'credit' => Money::db(max(-$z['glavno'], 0))] + $l;
                    $lines[] = $l;
                    $opis = trim("Курсна разлика $val {$r->doc_number}");
                    foreach ($z['bazen'] as $id => $iznos) {
                        $lines[] = Devizi::red($r->account_id, $iznos, $opis, ['partner_id' => $r->partner_id, 'doc_number' => $r->doc_number, 'currency' => $val, 'fc_amount' => '0.00', 'match_line_id' => $id]);
                    }
                    if (($d = $znak * $m - $z['glavno'] - array_sum($z['bazen'])) !== 0) {
                        $lines[] = Devizi::red(Devizi::kontoRazlika($firm, $d, (bool) $r->partner?->is_related), $d, $opis);
                    }

                    continue;
                }
            }
            $lines[] = $l;
        }
        $konto = $s->bankAccount->account_id;
        foreach (['out' => 'credit', 'in' => 'debit'] as $n => $strana) {
            if ($vkupno[$n] !== 0) {
                $l = ['account_id' => $konto, 'partner_id' => null, 'debit' => '0', 'credit' => '0', 'doc_number' => $s->number,
                    'description' => ($n === 'in' ? 'Уплати' : 'Исплати')." по извод {$s->number}"];
                $l[$strana] = Money::db($vkupno[$n]);
                if ($valuta !== 'MKD') {
                    $l += ['currency' => $valuta, 'fc_amount' => Money::db($n === 'in' ? $fc[$n] : -$fc[$n])];
                }
                array_unshift($lines, $l);
            }
        }

        return $lines;
    }

    public static function post(BankStatement $s, User $user): JournalEntry
    {
        $r = self::postSite([$s], $user);

        return $r['greshki'][$s->id] ?? null ? throw $r['greshki'][$s->id] : $r['nalozi'][$s->id];
    }

    /**
     * Единствениот пат до налогот, како `Dokumenti::postSite`: прво се гледа дали изводот е средосан, па Крсте се
     * согласува и го заклучува, па секој во своја трансакција.
     *
     * @param  iterable<BankStatement>  $izvodi
     * @return array{nalozi: array<int, JournalEntry>, greshki: array<int, ValidationException|DocumentLocked>, cheka: list<string>}  `cheka` = трошоци од прокнижен извод што остануваат непрокнижени
     */
    public static function postSite(iterable $izvodi, User $user): array
    {
        $nalozi = $greshki = $pagja = $cheka = [];
        foreach ($izvodi as $s) {
            if ($s->status === 'new' && ($x = $s->rows->firstWhere('account_id', null))) {
                $greshki[$s->id] = ValidationException::withMessages(['rows' => "Ставка {$x->line_no}".($x->cp_name ? " ({$x->cp_name})" : '').' нема конто.']);
            }
        }
        $greshki += Krste::proknizi(collect($izvodi)->reject(fn ($s) => isset($greshki[$s->id])));
        try {
            foreach ($izvodi as $s) {
                if (isset($greshki[$s->id])) {
                    continue;
                }
                $pagja[$s->id] = $s->id;
                try {
                    $nalozi[$s->id] = self::knizi($s, $user);
                    unset($pagja[$s->id]);
                    array_push($cheka, ...Trosoci::proknizi($s, $user));
                } catch (ValidationException|DocumentLocked $e) {
                    $greshki[$s->id] = $e;
                }
            }
        } finally {
            Krste::neSeKnizi($pagja, KrsteIzvodi::VID);
        }

        return ['nalozi' => $nalozi, 'greshki' => $greshki, 'cheka' => $cheka];
    }

    private static function knizi(BankStatement $s, User $user): JournalEntry
    {
        return DB::transaction(function () use ($s, $user) {
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($s->firm_id), 'chain');
            $s = BankStatement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'new') {
                throw new DocumentLocked('Изводот е веќе прокнижен.');
            }
            Krste::potvrdi($s);
            if (($r = self::razlika($s)) !== 0) {
                throw ValidationException::withMessages(['closing' => 'Салдото не се совпаѓа: почетна + уплати − исплати се разликува од крајната за '.number_format($r / 100, 2, ',', '.').'.']);
            }
            $firm = Firm::findOrFail($s->firm_id);
            $e = Knizi::nalog($firm, $user, 'ИЗ', substr((string) $s->date, 0, 10), "Извод {$s->number} — {$s->bankAccount->name}", $lines = self::stavki($s), [], 'statement', $s->id);
            foreach ($e->lines->values() as $i => $l) {
                if ($para = $lines[$i]['_otkup'] ?? null) {
                    OpenItemMatch::create(['firm_id' => $firm->id, 'line_a_id' => $l->id, 'line_b_id' => $para, 'amount' => Money::db(abs(Money::cents($l->debit) - Money::cents($l->credit))), 'kind' => 'auto', 'created_by' => $user->id]);
                }
            }
            $s->rows->filter->isDirty('match_line_id')->each->save();
            $s->update(['status' => 'posted', 'journal_entry_id' => $e->id]);

            return $e;
        }, 3);
    }
}
