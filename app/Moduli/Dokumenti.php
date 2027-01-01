<?php

namespace App\Moduli;

use App\Actions\Ledger\OpenItems;
use App\Exceptions\DocumentLocked;
use App\Models\Document;
use App\Models\Firm;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Документи: запис, книжење, игнорирање. Ист пат за рачен внес и за Сандачето. */
final class Dokumenti
{
    private const RED = ['code', 'description', 'account_id', 'partner_id', 'cost_center_id', 'tax_code_id', 'side', 'stock', 'match_line_id'];

    private const PARI = ['base', 'vat', 'cost', 'shelf', 'shelf_vat'];

    /**
     * Денот чиј курс важи: кај влезна е датумот на ФАКТУРАТА (МСС 21) — периодот за ДДВ знае да е подоцна,
     * кога фактурата е примена. Кај издадена е денот на даночниот долг (чл. 20 и 31 ЗДДВ).
     */
    public static function denZaKurs(Document $d): string
    {
        return substr((string) (Vidovi::grupa($d->kind) === 'nabavka' ? $d->date : ($d->tax_date ?: $d->date)), 0, 10);
    }

    public static function save(Firm $firm, User $user, array $data, ?Document $d = null): Document
    {
        if ($d && ! in_array($d->status, ['new', 'checked'], true)) {
            throw new DocumentLocked($d->status === 'posted'
                ? 'Документот е прокнижен — прво сторнирај го налогот.' : 'Документот е повлечен или игнориран.');
        }

        return DB::transaction(function () use ($firm, $user, $data, $d) {
            $d?->refresh();
            $d ??= new Document(['firm_id' => $firm->id, 'created_by' => $user->id, 'status' => 'new']);
            foreach (['kind', 'number', 'date', 'tax_date', 'due_date', 'partner_id', 'currency', 'rate', 'description', 'data',
                'source', 'external_id', 'version', 'content_hash', 'partner_data'] as $k) {
                if (array_key_exists($k, $data)) {
                    $d->{$k} = $data[$k];
                }
            }
            $d->currency = $d->currency ?: 'MKD';
            $d->rate = $d->currency === 'MKD' ? 1 : ($d->rate ?: 1);
            if ($d->currency !== 'MKD' && (float) $d->rate == 1.0) {
                $den = self::denZaKurs($d);
                $d->rate = Kursevi::zaIliPovlechi($d->currency, $den)
                    ?? throw ValidationException::withMessages(['rate' => "Нема курс за {$d->currency} на ".date('d.m.Y', strtotime($den)).' — внеси го рачно.']);
            }
            // Изменет по проверката → пак чека проверка.
            $d->status = 'new';
            $d->checked_by = $d->checked_at = null;
            $d->total = 0;
            $d->save();

            if (array_key_exists('rows', $data)) {
                $d->rows()->delete();
                $rows = $data['rows'] ?? [];
                ksort($rows);
                $no = 0;
                foreach ($rows as $r) {
                    $d->rows()->create(['row_no' => ++$no]
                        + array_map(fn ($k) => $k === '' ? null : $k, array_intersect_key($r, array_flip(self::RED)))
                        + array_map(fn ($v) => Money::db(Money::cents($v)), array_intersect_key($r, array_flip(self::PARI))));
                }
                $d->unsetRelation('rows');
            }

            $d->total = self::vkupno($d);
            $d->save();

            return $d;
        }, 3);
    }

    public static function vkupno(Document $d): string
    {
        $polinja = match (Vidovi::grupa($d->kind)) {
            'zaliha'    => $d->kind === 'retail_day' ? ['base', 'vat'] : ($d->kind === 'price_change' ? ['shelf'] : ['cost']),
            'presmetki' => ['base'],
            default     => ['base', 'vat'],
        };
        $c = 0;
        $d->loadMissing('rows.taxCode');
        foreach ($d->rows as $r) {
            if ($d->rows->first()->side && $r->side === 'P') {
                continue;       // компензација: износот е едната страна
            }
            foreach ($polinja as $p) {
                if ($p === 'vat' && $r->taxCode?->direction === 'rev') {
                    continue;       // данокот го пресметуваме ние — добавувачот не го бара
                }
                $c += Money::cents($r->{$p});
            }
        }

        return Money::db($c);
    }

    public static function post(Document $d, User $user): JournalEntry
    {
        $r = self::postSite([$d], $user);

        return $r['greshki'][$d->id] ?? null ? throw $r['greshki'][$d->id] : $r['nalozi'][$d->id];
    }

    /**
     * Единствениот пат до налогот: прво Крсте се согласува и ја заклучува фактурата (сите одеднаш —
     * нивниот бројач е по барање), па секој документ во своја трансакција.
     *
     * @param  iterable<Document>  $dokumenti
     * @return array{nalozi: array<int, JournalEntry>, greshki: array<int, ValidationException|DocumentLocked>}
     */
    public static function postSite(iterable $dokumenti, User $user): array
    {
        $nalozi = [];
        // Нераспределена не оди ни до Крсте: таму би стоела „се книжи“ без причина.
        $greshki = self::nerasporedeni($dokumenti);
        $greshki += Krste::proknizi(collect($dokumenti)->reject(fn ($d) => isset($greshki[$d->id])));
        $pagja = [];
        try {
            foreach ($dokumenti as $d) {
                if (isset($greshki[$d->id])) {
                    continue;
                }
                $pagja[$d->id] = $d->id;
                try {
                    $nalozi[$d->id] = self::knizi($d, $user);
                    unset($pagja[$d->id]);
                } catch (ValidationException|DocumentLocked $e) {
                    $greshki[$d->id] = $e;
                }
            }
        } finally {
            Krste::neSeKnizi($pagja);     // паднат налог не смее да ја остави фактурата заклучена
        }

        return ['nalozi' => $nalozi, 'greshki' => $greshki];
    }

    /** @return array<int, ValidationException> */
    private static function nerasporedeni(iterable $dokumenti): array
    {
        return \App\Models\DocumentRow::whereIn('document_id', collect($dokumenti)->pluck('id'))->where('code', Raspored::NEMA)->selectRaw('document_id, count(*) as n')->groupBy('document_id')
            ->pluck('n', 'document_id')->map(fn ($n) => self::nerasporedena((int) $n))->all();
    }

    public static function nerasporedena(int $n): ValidationException
    {
        return ValidationException::withMessages(['rows' => ($n === 1 ? 'Една ставка чека' : "{$n} ставки чекаат").' „🏷 Распореди“ — кажи што е: стока, зависен трошок, услуга…']);
    }

    private static function knizi(Document $d, User $user): JournalEntry
    {
        return DB::transaction(function () use ($d, $user) {
            // Бројачот на фирмата секогаш ПРВ — инаку две истовремени книжења се заклучуваат меѓусебно.
            \App\Actions\Ledger\Counters::lock(Firm::findOrFail($d->firm_id), 'chain');
            $d = Document::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->status === 'posted') {
                throw new DocumentLocked('Документот е веќе прокнижен.');
            }
            if (in_array($d->status, ['withdrawn', 'ignored'], true)) {
                throw new DocumentLocked('Документот е повлечен или игнориран — не се книжи.');
            }
            Krste::potvrdi($d);
            if ($z = Trosoci::cheka($d)) {
                throw ValidationException::withMessages(['rows' => 'Трошокот чека: '.$z.'.']);
            }
            $k = Kontiranje::za($d);
            if ($k['lines'] === []) {
                throw ValidationException::withMessages(['rows' => 'Документот нема износи за книжење.']);
            }
            $firm = Firm::findOrFail($d->firm_id);
            $opis = trim(Vidovi::ime($d).' '.$d->number.($d->partner ? ' — '.$d->partner->name : '').($d->description ? ' · '.$d->description : ''));
            $e = Knizi::nalog($firm, $user, Vidovi::SITE[$d->kind][2], substr((string) $d->date, 0, 10), $opis, $k['lines'], $k['vat'], 'document', $d->id);
            $d->update(['status' => 'posted', 'journal_entry_id' => $e->id]);
            self::zatvoriStorno($firm, $d, $user);

            return $e;
        }, 3);
    }

    /**
     * Сторно фактурата од Крсте е СВОЈ документ (исти конта, минус), не сторно на налогот — па двете
     * би останале „отворени“: оригиналот со доспеан рок и камата. Се затвораат меѓусебно, која и да се
     * книжи втора. Врската е описот „Сторно на <број>“ (KONEKTOR.md); нема ли пар — остануваат отворени.
     */
    private static function zatvoriStorno(Firm $firm, Document $d, User $user): void
    {
        if (! in_array($d->kind, ['sales_invoice', 'purchase_invoice'], true) || ! $d->number || ! $d->partner_id) {
            return;
        }
        $storno = Money::cents($d->total) < 0;
        if ($storno && ! preg_match('/^Сторно на (\S+)$/u', trim((string) $d->description), $m)) {
            return;
        }
        $par = Document::where('firm_id', $firm->id)->where('kind', $d->kind)->where('partner_id', $d->partner_id)->where('status', 'posted')
            ->when($storno, fn ($q) => $q->where('number', $m[1])->where('total', '>', 0), fn ($q) => $q->where('description', "Сторно на {$d->number}")->where('total', '<', 0))
            ->first();
        if (! $par?->journal_entry_id) {
            return;
        }
        $strana = fn (int $nalog) => JournalLine::where('journal_entry_id', $nalog)->where('partner_id', $d->partner_id)
            ->whereHas('account', fn ($q) => $q->where('needs_partner', true))->orderBy('line_no')->first();
        [$a, $b] = [$strana($d->journal_entry_id), $strana($par->journal_entry_id)];
        try {
            $a && $b && app(OpenItems::class)->match($firm, $user, $a->id, $b->id, null, 'storno');
        } catch (ValidationException) {
            // Оригиналот е веќе платен: сторното останува отворено — толку му се враќа на купувачот.
        }
    }

    /** Ист број од ист клиент — најчестата причина за двојно книжена фактура. */
    public static function dvojnik(Firm $firm, string $kind, ?string $number, ?int $partnerId, ?int $bez = null): ?Document
    {
        if (! $number || ! in_array(Vidovi::grupa($kind), ['prodazba', 'nabavka'], true)) {
            return null;
        }

        return Document::where('firm_id', $firm->id)->where('number', $number)
            ->whereIn('kind', Vidovi::vo(Vidovi::grupa($kind)))
            ->when(Vidovi::grupa($kind) === 'nabavka', fn ($q) => $q->where('partner_id', $partnerId))
            ->whereNotIn('status', ['withdrawn', 'ignored'])
            ->when($bez, fn ($q) => $q->where('id', '!=', $bez))->first();
    }
}
