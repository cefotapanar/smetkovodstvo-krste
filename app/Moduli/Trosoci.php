<?php

namespace App\Moduli;

use App\Actions\Journal\StornoEntry;
use App\Exceptions\DocumentLocked;
use App\Models\BankStatement;
use App\Models\Document;
use App\Models\Firm;
use App\Models\Partner;
use App\Models\TaxCode;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Трошоците од Крсте: затворената листа видови (договорот е во KONEKTOR.md) и трошокот без влезна фактура.
 *
 * Изводот само го плаќа трошокот (Д 259 / П 100). Самиот трошок е СВОЈ налог, со денот кога настанал (Д 4xx / П 259) —
 * струјата за ноември платена во јануари е трошок за ноември. Се книжи со истиот клик како изводот, еднаш по `id`,
 * без разлика на колку изводи е платен. ДДВ се одбива по фискална сметка до 6.000 ден.
 * (чл. 34 ст. 1 т. 2 ЗДДВ), освен за видовите од чл. 35.
 *
 * Документот е `kind` expense, `source` krste (НЕ `erp`: таму нема состојба „Книжи“ за трошок — оди со изводот).
 */
final class Trosoci
{
    public const IZVOR = 'krste';

    public const DRUGO = 'other';

    /**
     * код → [`code` на ставката во влезна фактура, одбивка на ДДВ, услуга од странство]. Називот и контото се во шемата (`Konta`, „trosoci“).
     * Последното: true = обратно оданочување (С18), false = без ДДВ, null = одлучува човек.
     *
     * ⚠ Кодовите се договор со Крсте: само се додаваат, никогаш не се менуваат ни бришат.
     */
    public const VIDOVI = [
        'materials'          => ['expense', true, false],
        'office'             => ['expense', true, false],
        'packaging'          => ['expense', true, false],
        'small_tools'        => ['expense', true, false],
        'asset'              => ['asset', true, false],
        'electricity'        => ['expense', true, null],
        'water_waste'        => ['expense', true, null],
        'phone_internet'     => ['expense', true, true],
        'post'               => ['expense', true, null],
        'delivery'           => ['expense', true, null],
        'purchase_transport' => ['dependent', true, null],
        'customs_duty'       => ['duty', true, false],
        'building'           => ['expense', true, null],
        'repairs'            => ['expense', true, null],
        'fuel_car'           => ['expense', false, false],
        'fuel_van'           => ['expense', true, false],
        'car_costs'          => ['expense', false, false],
        'rent_company'       => ['expense', true, null],
        'software'           => ['service', true, true],
        'advertising'        => ['expense', true, true],
        'accounting_legal'   => ['service', true, true],
        'services'           => ['service', true, true],
        'insurance'          => ['expense', true, false],
        'state_fees'         => ['expense', true, false],
        'travel'             => ['expense', false, false],
        'representation'     => ['expense', false, false],
        'training'           => ['expense', true, null],
        'donation'           => ['expense', true, false],
        'fine'               => ['expense', true, false],
        'interest'           => ['expense', true, false],
        self::DRUGO          => [null, true, null],
    ];

    /** Фискална сметка дава одбивка само до овој вкупен износ (чл. 34 ст. 1 т. 2 ЗДДВ), во стотинки. */
    private const FISKALNA_DO = 600000;

    /** Видовите чие конто е во шемата за набавка: исто е и кога ставката ќе ја распореди човек. */
    private const OD_NABAVKA = ['asset' => ['sredstva', 'Основно средство'], 'purchase_transport' => ['zavisni', 'Превоз и шпедиција при набавка'], 'customs_duty' => ['carina', 'Царина']];

    /** `purpose` на исплата на физичко лице → [улога на трошокот, улога на обврската за нето, назив]. */
    private const LICE = ['rent' => ['kirija_lice', 'kirija', 'Кирија на физичко лице'], 'regres' => ['regres', 'regres', 'Регрес за годишен одмор']];

    public static function ime(?string $vid): ?string
    {
        return self::OD_NABAVKA[$vid][1] ?? (isset(self::VIDOVI[$vid]) ? Konta::DEFAULTS['trosoci'][$vid][1] ?? 'Друго' : null);
    }

    /** Контото на видот; null = „Друго“ или код што не го знаеме — одлучува човек. */
    public static function konto(Firm $f, ?string $vid): ?int
    {
        return match (true) {
            ! isset(self::VIDOVI[$vid]) || $vid === self::DRUGO => null,
            isset(self::OD_NABAVKA[$vid])                       => Konta::id($f, 'nabavka', self::OD_NABAVKA[$vid][0]),
            default                                             => Konta::id($f, 'trosoci', $vid),
        };
    }

    /** Трошоците во ставка од извод што носат доволно за налог (до 2.353.0 во Крсте немаше износ и датум на целиот трошок). */
    public static function vo(?array $l): array
    {
        return in_array($l['purpose'] ?? null, [null, 'expense', 'rent', 'regres'], true)
            ? array_values(array_filter($l['documents'] ?? [], fn ($d) => $d['kind'] === 'expense' && ! empty($d['id']) && isset($d['gross'], $d['date']))) : [];
    }

    // ── од изводот ──────────────────────────────────────────────────────────

    /**
     * Трошоците што ги плаќа изводот → документи. Ист `id` на два извода е ЕДЕН документ; `delovi` памти што рекол секој извод.
     *
     * @param  list<array{0: array, 1: ?array}>  $stavki  ставката од банката и што знае Крсте за неа
     * @param  bool  $drugi  прокнижен извод, а во Крсте дел од ставките сега плаќаат друго: што недостига, само се обележува
     */
    public static function odIzvod(Firm $f, User $u, BankStatement $s, array $stavki, bool $drugi = false): void
    {
        $novi = [];
        foreach ($stavki as $red => [$r, $l]) {
            foreach (self::vo($l) as $x) {
                $c = ($r['direction'] === 'out' ? 1 : -1) * Money::cents($x['amount'] ?? 0);
                $d = $novi[$x['id']] ?? ['purpose' => $l['purpose'] === null ? 'expense' : $l['purpose'], 'neto' => 0, 'danok' => 0, 'partner' => null];
                $d['x'] = $x + ($d['x'] ?? []);
                $kaj = $d['purpose'] !== 'expense' && Banka::trezor($r) ? 'danok' : 'neto';
                $d[$kaj] += $c;
                $d['redovi'][] = $red;
                // Закуподавачот е на ставката со нето; кај регресот имињата не одат во книгата.
                $d['partner'] ??= $d['purpose'] === 'rent' && $kaj === 'neto' ? (int) ($l['partner']['id'] ?? 0) ?: null : null;
                $d['koj'] ??= $d['purpose'] === 'expense' ? $r['cp_name'] : null;
                $novi[$x['id']] = $d;
            }
        }
        $k = 'i'.$s->id;
        foreach (self::na($f, $s->id) as $d) {
            if (! isset($novi[(int) $d->external_id])) {
                // Прокнижениот останува додека човек не го раскнижи; тивко тргнат би се книжел двапати, со новиот што го заменил.
                $drugi || $d->status === 'posted' ? $d->update(['data' => array_replace_recursive($d->data, ['delovi' => [$k => ['nema' => $drugi ? 'drugo' : 'da']]])]) : self::trgni($d, $k);
            }
        }
        foreach ($novi as $id => $n) {
            self::zapishi($f, $u, $id, $n, $k, substr((string) $s->date, 0, 10));
        }
    }

    private static function zapishi(Firm $f, User $u, int $id, array $n, string $k, string $izvodDen): void
    {
        $x = $n['x'];
        $d = Document::where('firm_id', $f->id)->where('source', self::IZVOR)->where('kind', 'expense')->where('external_id', (string) $id)->lockForUpdate()->first();
        $data = $d->data ?? ['delovi' => []];
        $data['delovi'][$k] = ['bruto' => Money::cents($x['gross']), 'danok' => isset($x['tax']) ? Money::cents($x['tax']) : null, 'platen_danok' => $n['danok'], 'neto' => $n['neto'], 'redovi' => $n['redovi'] ?? []];
        $partner = $n['partner'] ? Krste::partner($f, $n['partner']) : null;
        $sega = ['purpose' => $n['purpose'], 'vid' => $x['expense_type'] ?? null, 'datum' => substr((string) $x['date'], 0, 10), 'partner' => $partner?->id ?? $data['trosok']['partner'] ?? null,
            'bruto' => Money::cents($x['gross']), 'danok' => self::danok($data['delovi'])];
        if ($n['purpose'] === 'expense' && isset($x['vat']) && Money::cents($x['vat']) > 0) {
            $sega['ddv'] = ['iznos' => Money::cents($x['vat']), 'stapka' => (int) ($x['vat_rate'] ?? 0), 'broj' => mb_substr(trim((string) ($x['receipt_number'] ?? '')), 0, 50) ?: null,
                'datum' => substr((string) ($x['receipt_date'] ?? $x['date']), 0, 10), 'prodavac' => mb_substr(implode(' · ', array_filter([$x['seller']['name'] ?? $n['koj'] ?? null, $x['seller']['tax_id'] ?? null])), 0, 250) ?: null];
        }

        unset($data['novo']);
        $bese = $data['trosok'] ?? null;
        if ($d && ($d->status === 'posted' || $d->status === 'ignored' || ($bese && self::isti($bese, $sega)) || self::nesoglasni($data['delovi']))) {
            // Прокнижен, прескокнат или ист: само се памети што рекол изводот. Разлика — ја кажува `cheka`, а се презема кога ќе се раскнижи.
            if ($d->status === 'posted' && $bese && ! self::isti(self::zaKnigi($bese), self::zaKnigi($sega))) {
                $data['novo'] = ['n' => $n, 'k' => $k, 'den' => $izvodDen, 'trosok' => $sega];
            }
            $d->update(['data' => $data]);

            return;
        }
        $data['trosok'] = $sega;
        $ime = self::LICE[$n['purpose']][2] ?? (($sega['vid'] === self::DRUGO ? ($x['type'] ?? null) : null) ?: (self::ime($sega['vid']) ?? $x['type'] ?? null)) ?: 'Трошок';
        $rows = self::redovi($f, $sega, $ime);
        if ($d && $bese && $bese['purpose'] === $sega['purpose'] && $bese['vid'] === $sega['vid']) {
            // Видот е ист → контото што тука го избрал човек останува негово.
            $rows[0] = array_filter($d->rows->first()?->only(['account_id', 'cost_center_id']) ?? []) + $rows[0];
        }
        // Задоцнет трошок за веќе пријавен период: правото не се губи, се одбива во периодот на изводот.
        $den = $sega['ddv']['datum'] ?? null;
        $den = $den && Ddv::podnesena($f, $den) ? $izvodDen : $den;
        // Сменет е само бројот или датумот на сметката → ставките, што човек можеби ги средил, остануваат какви што се.
        $bezRedovi = $d && $bese && self::isti(['datum' => null, 'ddv' => self::odbivka($bese)] + $bese, ['datum' => null, 'ddv' => self::odbivka($sega)] + $sega);
        Dokumenti::save($f, $u, ['tax_date' => $den, 'kind' => 'expense', 'source' => self::IZVOR, 'external_id' => (string) $id, 'number' => $x['number'] ?? null, 'date' => $sega['datum'],
            'description' => mb_substr($ime.(! empty($n['koj']) ? ' · '.$n['koj'] : ''), 0, 500), 'data' => $data] + ($bezRedovi ? [] : ['rows' => $rows]), $d);
    }

    /** Иста содржина, без оглед на редоследот на клучевите (базата знае да го смени). */
    private static function isti(array $a, array $b): bool
    {
        $red = function (array $x) use (&$red) {
            ksort($x);

            return array_map(fn ($v) => is_array($v) ? $red($v) : $v, $x);
        };

        return json_encode($red($a)) === json_encode($red($b));
    }

    /** Делот од трошокот што се гледа во налогот или во ДДВ: број на сметка без одбивка не менува ништо. */
    private static function zaKnigi(array $t): array
    {
        return ['ddv' => self::odbivka($t) ? $t['ddv'] : null] + $t;
    }

    /** Раскнижен трошок: го зема она што Крсте го сменило додека бил прокнижен; што таму го нема, го нема ни тука. */
    public static function poRasknizen(array $ids, User $u): void
    {
        foreach (Document::whereIn('id', $ids)->where('source', self::IZVOR)->where('kind', 'expense')->get() as $d) {
            foreach ($d->data['delovi'] ?? [] as $k => $x) {
                if (($x['nema'] ?? null) === 'da') {
                    self::trgni($d, $k);
                }
            }
            if ($d->exists && $x = $d->data['novo'] ?? null) {
                self::zapishi(Firm::findOrFail($d->firm_id), $u, (int) $d->external_id, $x['n'], $x['k'], $x['den']);
            }
        }
    }

    /** Д трошок (бруто) / П обврска што ја затвора изводот. */
    private static function redovi(Firm $f, array $t, string $ime): array
    {
        $red = fn (string $strana, ?int $konto, int $c, ?int $partner = null) => ['code' => 'free', 'side' => $strana, 'account_id' => $konto, 'base' => Money::db($c), 'partner_id' => $partner, 'description' => $ime];
        if ($t['purpose'] === 'expense') {
            $ddv = self::odbivka($t);

            return [$red('D', self::konto($f, $t['vid']), $t['bruto'] - $ddv), ...($ddv ? [['description' => "ДДВ {$t['ddv']['stapka']} %"] + $red('D', Konta::id($f, 'nabavka', 'ddv'), $ddv)] : []), $red('P', Konta::id($f, 'trosoci', 'obvrska'), $t['bruto'])];
        }
        [$trosok, $neto] = self::LICE[$t['purpose']];
        $danok = $t['danok'] ?? 0;

        return array_merge([$red('D', Konta::id($f, 'trosoci', $trosok), $t['bruto']), $red('P', Konta::id($f, 'banka', $neto), $t['bruto'] - $danok, $t['partner'])],
            $danok ? [$red('P', Konta::id($f, 'banka', 'danok_lice'), $danok)] : []);
    }

    /** ДДВ од фискалната што се одбива, во стотинки. Патничко возило, пат, репрезентација (чл. 35) и сметка над 6.000: 0, сè е трошок. */
    private static function odbivka(array $t): int
    {
        return isset($t['ddv']) && $t['bruto'] <= self::FISKALNA_DO && (self::VIDOVI[$t['vid']][1] ?? true) ? $t['ddv']['iznos'] : 0;
    }

    /**
     * Записот за КУФ и ДДВ-04. Го следи налогот: ако човекот го тргнал ДДВ-то од ставките, нема ни запис.
     *
     * @return list<array<string, mixed>>
     */
    public static function ddvZapis(Document $d): array
    {
        $t = $d->source === self::IZVOR ? ($d->data['trosok'] ?? null) : null;
        if (! $t || ! ($ddv = self::odbivka($t))) {
            return [];
        }
        $konto = Konta::id(Firm::findOrFail($d->firm_id), 'nabavka', 'ddv');
        $vo = $d->rows->where('account_id', $konto)->sum(fn ($r) => ($r->side === 'D' ? 1 : -1) * Money::cents($r->base));
        if ($vo === 0) {
            return [];
        }
        if ($vo !== $ddv) {
            throw ValidationException::withMessages(['rows' => 'ДДВ-то во ставките не е исто како на фискалната сметка ('.number_format($ddv / 100, 2, ',', '.').').']);
        }
        $s = TaxCode::where('code', sprintf('В%02d', $t['ddv']['stapka']))->firstOrFail();

        return [['tax_code_id' => $s->id, 'tax_code' => $s->code, 'partner_id' => null, 'doc_number' => $t['ddv']['broj'], 'doc_date' => $t['ddv']['datum'], 'tax_date' => $d->tax_date ?: $d->date,
            'base' => Money::db($t['bruto'] - $ddv), 'vat' => Money::db($ddv), 'description' => $t['ddv']['prodavac']]];
    }

    private static function danok(array $delovi): ?int
    {
        return collect($delovi)->pluck('danok')->first(fn ($x) => $x !== null);
    }

    private static function nesoglasni(array $delovi): bool
    {
        return collect($delovi)->pluck('bruto')->unique()->count() > 1 || collect($delovi)->pluck('danok')->reject(fn ($x) => $x === null)->unique()->count() > 1;
    }

    /** Зошто трошокот не се книжи; null = може (или е прокнижен и сè е како што треба). */
    public static function cheka(Document $d): ?string
    {
        $t = $d->source === self::IZVOR ? ($d->data['trosok'] ?? null) : null;
        if ($t === null) {
            return null;
        }
        $pari = fn (int $c) => number_format($c / 100, 2, ',', '.');
        $del = collect($d->data['delovi']);
        $knizen = $d->status === 'posted';
        if (self::nesoglasni($d->data['delovi']) || ($knizen && $del->contains(fn ($x) => $x['bruto'] !== $t['bruto']))) {
            return 'износот во Крсте не е ист на сите изводи ('.$del->pluck('bruto')->push($t['bruto'])->unique()->map($pari)->implode(' и ').')';
        }
        if ($del->contains(fn ($x) => ($x['nema'] ?? null) === 'drugo')) {
            return 'во Крсте ставката од изводот по книжењето е врзана за друго — врати го изводот во Крсте и преземи го пак';
        }
        if ($knizen) {
            $razlika = isset($d->data['novo']) ? self::razlika($t, $d->data['novo']['trosok']) : '';

            return match (true) {
                $del->contains(fn ($x) => isset($x['nema'])) => 'во Крсте го нема веќе на изводот — раскнижи го',
                $razlika !== ''                              => "во Крсте е сменето по книжењето: {$razlika} — раскнижи го и прокнижи го пак",
                default                                      => null,
            };
        }
        // Заменет во Крсте (на пр. сметка поделена на две стапки): додека стариот е во книгите, новиот би бил втор пат ист трошок.
        foreach ($d->data['delovi'] as $k => $x) {
            foreach (Document::where('firm_id', $d->firm_id)->where('source', self::IZVOR)->where('kind', 'expense')->where('status', 'posted')->whereNotNull("data->delovi->{$k}->nema")->get() as $star) {
                if (array_intersect($x['redovi'] ?? [], $star->data['delovi'][$k]['redovi'] ?? [])) {
                    return "го заменува {$star->number} — прво раскнижи го него";
                }
            }
        }
        $plateno = $del->sum('neto') + $del->sum('platen_danok');
        if ($t['purpose'] !== 'expense') {
            if ($t['danok'] === null) {
                return 'чека данок од извод';
            }
            if ($plateno !== $t['bruto'] || $del->sum('platen_danok') !== $t['danok']) {
                return "платено е {$pari($plateno)} (од тоа данок {$pari($del->sum('platen_danok'))}), а бруто е {$pari($t['bruto'])} со данок {$pari($t['danok'])}";
            }
        } elseif (abs($plateno) > abs($t['bruto'])) {
            return "платено е {$pari($plateno)}, а трошокот е {$pari($t['bruto'])}";
        }
        if (self::odbivka($t)) {
            $s = $t['ddv']['stapka'];
            if (! in_array($s, [5, 10, 18], true) || abs($t['ddv']['iznos'] - $t['bruto'] * $s / (100 + $s)) > 100) {
                return "ДДВ {$pari($t['ddv']['iznos'])} не е {$s} % од {$pari($t['bruto'])}";
            }
            if (! $t['ddv']['broj']) {
                return 'нема број на фискалната сметка, а има ДДВ за одбивка';
            }
        }

        return $d->rows()->whereNull('account_id')->exists() ? 'избери конто' : null;
    }

    private static function razlika(array $a, array $b): string
    {
        $pari = fn (?int $c) => $c === null ? '—' : number_format($c / 100, 2, ',', '.');
        $den = fn (?string $d) => $d ? date('d.m.Y', strtotime($d)) : '—';
        [$x, $y] = [self::zaKnigi($a)['ddv'], self::zaKnigi($b)['ddv']];
        $o = [];
        foreach (['вид' => [self::ime($a['vid']) ?? '—', self::ime($b['vid']) ?? '—'], 'износ' => [$pari($a['bruto']), $pari($b['bruto'])], 'датум' => [$den($a['datum']), $den($b['datum'])],
            'данок' => [$pari($a['danok']), $pari($b['danok'])], 'ДДВ за одбивка' => [$pari($x['iznos'] ?? 0), $pari($y['iznos'] ?? 0)], 'сметка број' => [$x['broj'] ?? '—', $y['broj'] ?? '—'],
            'датум на сметката' => [$den($x['datum'] ?? null), $den($y['datum'] ?? null)]] as $sto => [$p, $q]) {
            if ($p !== $q) {
                $o[] = "{$sto} {$p} → {$q}";
            }
        }

        return $o ? implode(', ', $o) : 'податоците';
    }

    /** @return Collection<int, Document> трошоците што ги плаќа овој извод */
    public static function na(Firm|int $f, int $izvod): Collection
    {
        return Document::where('firm_id', $f instanceof Firm ? $f->id : $f)->where('source', self::IZVOR)->where('kind', 'expense')->whereNotNull("data->delovi->i{$izvod}")->orderBy('id')->get();
    }

    // ── книжење, заедно со изводот ──────────────────────────────────────────

    /**
     * По книжењето на изводот. Паднат трошок не го враќа изводот: банката е точна, а трошокот чека со причина
     * (обврската 259 стои отворена, па ништо не се губи).
     *
     * @return list<string> што чека
     */
    public static function proknizi(BankStatement $s, User $u): array
    {
        $cheka = [];
        foreach (self::na($s->firm_id, $s->id) as $d) {
            if (! in_array($d->status, ['new', 'checked'], true)) {
                continue;
            }
            if ($z = self::cheka($d)) {
                $cheka[] = ($d->number ?: 'Трошок').': '.$z;

                continue;
            }
            try {
                Dokumenti::post($d, $u);
            } catch (ValidationException|DocumentLocked $e) {
                $cheka[] = ($d->number ?: 'Трошок').': '.($e instanceof ValidationException ? $e->validator->errors()->first() : $e->getMessage());
            }
        }

        return $cheka;
    }

    /** Раскнижен извод: и трошокот се враќа, освен ако го плаќа и друг прокнижен извод или месецот му е заклучен. */
    public static function poStorno(array $izvodi, User $u): void
    {
        foreach (BankStatement::whereIn('id', $izvodi)->get() as $s) {
            foreach (self::na($s->firm_id, $s->id) as $d) {
                $drugi = array_map(fn ($k) => (int) substr($k, 1), array_keys($d->data['delovi']));
                if ($d->status !== 'posted' || BankStatement::whereIn('id', $drugi)->where('status', 'posted')->exists()) {
                    continue;
                }
                try {
                    app(StornoEntry::class)->run($d->entry, $u, null, mb_substr("Раскнижен со извод {$s->number}/{$s->year}: {$d->number}", 0, 500));
                } catch (ValidationException|DocumentLocked) {
                    // Останува прокнижен; следното книжење на изводот го наоѓа и не го повторува.
                }
            }
        }
    }

    /** Изводот се брише (или се враќа во Крсте): трошокот што само тој го плаќал оди со него. */
    public static function bezIzvod(BankStatement $s): void
    {
        foreach (self::na($s->firm_id, $s->id) as $d) {
            self::trgni($d, 'i'.$s->id);
        }
    }

    private static function trgni(Document $d, string $k): void
    {
        $data = $d->data;
        unset($data['delovi'][$k]);
        $data['delovi'] || $d->status === 'posted' ? $d->update(['data' => $data]) : $d->delete();
    }

    // ── влезна фактура ──────────────────────────────────────────────────────

    /**
     * Ставка со `expense_type` → `code`, конто и ДДВ. Null = не се знае доволно (друго, нов код, услуга од странство што
     * не мора да е обратно оданочување) — оди по историјата на добавувачот, па на „🏷 Распореди“.
     *
     * @param  array<string, mixed>  $r
     */
    public static function stavka(Firm $f, ?Partner $p, array $r, Collection $shifri): ?array
    {
        $vid = $r['expense_type'] ?? null;
        $v = self::VIDOVI[$vid] ?? null;
        $ddv = Money::cents($r['vat'] ?? 0);
        $stranska = $p && ! in_array($p->country, ['MK', null, ''], true) && $ddv === 0;
        if ($v === null || $vid === self::DRUGO || ($stranska && $v[2] === null)) {
            return null;
        }
        $r = ['code' => $v[0], 'account_id' => isset(self::OD_NABAVKA[$vid]) ? null : self::konto($f, $vid)] + $r;
        if ($ddv !== 0 && ! $v[1]) {
            $r['tax_code_id'] = $shifri->firstWhere('code', 'ВБО')->id;
        } elseif ($stranska && $v[2]) {
            $t = $shifri->firstWhere('code', 'С18');
            $r = ['tax_code_id' => $t->id, 'vat' => Raspored::obratno($r['base'] ?? 0, $t)] + $r;
        }

        return $r;
    }
}
