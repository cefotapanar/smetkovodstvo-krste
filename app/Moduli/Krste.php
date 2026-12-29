<?php

namespace App\Moduli;

use App\Actions\Journal\StornoEntry;
use App\Exceptions\DocumentLocked;
use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\Document;
use App\Models\ErpConnection;
use App\Models\ErpRecord;
use App\Models\Firm;
use App\Models\Item;
use App\Models\Partner;
use App\Models\PartnerAccount;
use App\Models\User;
use App\Support\KrstePogled;
use App\Support\Money;
use App\Support\Smetka;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Преземање од ЕРП-от „Управник КРСТЕ“: клиенти, артикли и документите означени таму со „Книжи“ (KONEKTOR.md).
 *
 * Сметководството ВЛЕЧЕ, ЕРП-от само нуди — паднат сервер од едната страна не го
 * запира другиот. Два чекора, намерно раздвоени:
 *   освежи  — го прочитува целиот список и бележи што е ново и што е сменето;
 *   увези   — човекот кликнува, и дури тогаш нешто влегува во книгите.
 *
 * ⚠ Измена во ЕРП-от го менува само полето што ТАМУ се сменило. Она што
 * сметководителот го поправил тука не се враќа на старото со секое преземање.
 */
final class Krste
{
    /** вид => [наслов, рута во ЕРП-от, екран во апликацијата, еден запис] */
    public const VIDOVI = [
        'customer' => ['label' => 'Клиенти', 'pat' => 'customers', 'screen' => 'partneri'],
        'item'     => ['label' => 'Артикли', 'pat' => 'items', 'screen' => 'artikli'],
        'sales_invoice' => ['label' => 'Излезни фактури', 'pat' => 'documents/sales_invoice', 'screen' => 'fakturi', 'doc' => true],
        'purchase_invoice' => ['label' => 'Влезни фактури', 'pat' => 'documents/purchase_invoice', 'screen' => 'vlezni', 'doc' => true],
        // Не е „документ“ (своја табела, своја дозвола), а ланецот му е ист од кога ЕРП-от го дава „Книжи“ и за извод — `lanec`.
        KrsteIzvodi::VID => ['label' => 'Изводи', 'pat' => 'bank-statements', 'screen' => 'izvodi', 'dozvola' => 'bank'],
    ];

    /** По колку документи одат во ЕРП-от со едно барање. */
    private const PO_DOKUMENTI = 200;

    /** Дозволата за видот: шифрарниците со клиентите, документите со Сандаче, изводите со банката. */
    public static function dozvola(string $vid): string
    {
        return self::VIDOVI[$vid]['dozvola'] ?? (empty(self::VIDOVI[$vid]['doc']) ? 'partners' : 'inbox');
    }

    /** @return list<string> видовите што се документи (true) или шифрарници (false) */
    public static function vidovi(bool $dokumenti): array
    {
        return array_keys(array_filter(self::VIDOVI, fn ($v) => ! empty($v['doc']) === $dokumenti));
    }

    /**
     * Дали видот оди со „Книжи“ таму: означен → преземен → прокнижен = заклучен. Изводите се додадени подоцна, па
     * додека ЕРП-от не праќа `trial` со нив, се нудат сите и ништо не се заклучува (2.339.0).
     */
    public static function lanec(Firm $f, string $vid): bool
    {
        return ! empty(self::VIDOVI[$vid]['doc']) || ($vid === KrsteIzvodi::VID && Cache::rememberForever(self::kluchLanec($f),
            fn () => ErpRecord::ofFirm($f)->where('kind', $vid)->where('data', 'like', '%"hash":%')->exists()));
    }

    private static function kluchLanec(Firm $f): string
    {
        return "krste.lanec.izvod.{$f->id}";
    }

    /** Нашите записи од видот. */
    private static function nashi(Firm $f, string $vid): Builder
    {
        return $vid === KrsteIzvodi::VID ? BankStatement::where('firm_id', $f->id) : Document::where('firm_id', $f->id)->where('kind', $vid);
    }

    public const ZAGLAVIE = 'X-Smetkovodstvo-Kluc';

    /** Меѓу објавата и „Мигрирај“ табелите ги нема — почетната не смее да падне поради тоа. */
    public static function ima(): bool
    {
        return Schema::hasTable('erp_records');
    }

    // ── врска ───────────────────────────────────────────────────────────────

    public static function povrzi(Firm $f, string $url, ?string $token): ErpConnection
    {
        $url = rtrim(trim($url), '/');
        $del = parse_url($url);
        $lokalno = in_array($del['host'] ?? '', ['localhost', '127.0.0.1'], true);
        if (empty($del['host']) || (($del['scheme'] ?? '') !== 'https' && ! $lokalno) || isset($del['user']) || isset($del['query']) || ! in_array($del['path'] ?? '', ['', '/'], true)) {
            throw ValidationException::withMessages(['url' => 'Адресата мора да е како https://unimer.krste.mk']);
        }
        $c = ErpConnection::ofFirm($f)->first() ?? new ErpConnection(['firm_id' => $f->id]);
        // Зачуваниот клуч оди само на адресата за која е даден — со нова адреса се бара пак.
        if (! $token && $c->exists && $c->url !== $url) {
            throw ValidationException::withMessages(['token' => 'За нова адреса внеси го клучот повторно.']);
        }
        $token = trim((string) $token) ?: ($c->exists ? $c->token : null);
        if (! $token) {
            throw ValidationException::withMessages(['token' => 'Внеси го клучот од Крсте.']);
        }

        $o = self::zemi($url, $token, '');
        $edb = (string) ($o['firm']['tax_id'] ?? '');
        if ($edb !== $f->tax_id) {
            throw ValidationException::withMessages(['url' => 'Во Крсте е „'.($o['firm']['name'] ?? '?').'“ (ЕДБ '.($edb ?: 'не е внесен')."), а ова се книгите на „{$f->name}“ (ЕДБ {$f->tax_id})."]);
        }
        $c->fill(['url' => $url, 'token' => $token, 'last_error' => null])->save();

        return $c;
    }

    /** @param array|null $telo  null = читање */
    private static function zemi(string $url, string $token, string $pat, array $q = [], ?array $telo = null, bool $mozeNema = false): array
    {
        $ne = fn (string $t) => ValidationException::withMessages(['krste' => $t]);
        try {
            $h = Http::withHeaders([self::ZAGLAVIE => $token])->withUserAgent('SmetkovodstvoKRSTE/'.config('version.number'))
                ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(25);
            $adresa = "{$url}/api/v1/smetkovodstvo".($pat ? "/{$pat}" : '');
            $r = $telo === null ? $h->get($adresa, $q) : $h->post($adresa, $telo);
        } catch (ConnectionException) {
            throw $ne('Крсте не одговара. Пробај повторно подоцна.');
        }
        if ($r->status() === 401) {
            throw $ne('Крсте го одби клучот. Направи нов: Крсте → Подесувања → Сметководство.');
        }
        if ($mozeNema && $r->status() === 404) {
            return ['data' => [], 'next' => null];      // ЕРП-от уште го нема тоа копче „Книжи“
        }
        if (! $r->ok() || ! is_array($r->json())) {
            throw $ne("Крсте врати грешка ({$r->status()}).");
        }

        return $r->json();
    }

    /** Датотека од Крсте, бајт по бајт. */
    public static function fajl(ErpConnection $c, string $pat): string
    {
        $ne = fn (string $t) => ValidationException::withMessages(['krste' => $t]);
        try {
            $r = Http::withHeaders([self::ZAGLAVIE => $c->token])->withUserAgent('SmetkovodstvoKRSTE/'.config('version.number'))->withoutRedirecting()->connectTimeout(5)->timeout(25)
                ->get("{$c->url}/api/v1/smetkovodstvo/{$pat}");
        } catch (ConnectionException) {
            throw $ne('Крсте не одговара. Пробај повторно подоцна.');
        }

        return $r->ok() ? $r->body() : throw $ne($r->status() === 404 ? 'Датотеката ја нема во Крсте.' : "Крсте врати грешка ({$r->status()}).");
    }

    // ── освежи: што нуди ЕРП-от ─────────────────────────────────────────────

    /** @param bool $samoDokumenti  брза проверка (на секои две минути) — шифрарниците се цели списоци */
    public static function osvezi(Firm $f, bool $samoDokumenti = false): void
    {
        $c = ErpConnection::ofFirm($f)->first() ?? throw ValidationException::withMessages(['krste' => 'Врската со Крсте не е поставена.']);
        try {
            // Прво СÈ се прочитува, па се запишува: прекин на половина не смее да
            // ги прогласи останатите за „избришани во Крсте“.
            $site = [];
            $proben = null;
            foreach (self::VIDOVI as $vid => $v) {
                if ($samoDokumenti && ! self::lanec($f, $vid)) {
                    continue;
                }
                $site[$vid] = [];
                $po = 0;
                do {
                    $o = self::zemi($c->url, $c->token, $v['pat'], ['after' => $po], mozeNema: ! empty($v['doc']) || $vid === KrsteIzvodi::VID);
                    if (! isset($o['data']) || ! is_array($o['data'])) {
                        throw ValidationException::withMessages(['krste' => 'Крсте врати неочекуван одговор.']);
                    }
                    foreach ($o['data'] as $r) {
                        $site[$vid][(int) $r['id']] = $r;
                    }
                    $proben = $o['trial'] ?? $proben;
                    if ($vid === KrsteIzvodi::VID && isset($o['trial'])) {
                        Cache::forever(self::kluchLanec($f), true);
                    }
                    $sled = $o['next'] ?? null;
                    if ($sled !== null && (int) $sled <= $po) {
                        throw ValidationException::withMessages(['krste' => 'Крсте врати неочекуван одговор.']);
                    }
                    $po = (int) $sled;
                } while ($sled !== null);
            }
        } catch (ValidationException $e) {
            $c->update(['last_error' => mb_substr($e->validator->errors()->first(), 0, 500)]);
            throw $e;
        }

        DB::transaction(function () use ($f, $c, $site, $samoDokumenti) {
            // Заклучување: почетната на два компјутера знае да освежи во ист миг.
            $c = ErpConnection::whereKey($c->id)->lockForUpdate()->first();
            foreach ($site as $vid => $zapisi) {
                self::zapishi($f, $vid, $zapisi, $c->first_sync_at !== null);
            }
            $c->update(['last_error' => null] + ($samoDokumenti ? [] : ['last_sync_at' => now(), 'first_sync_at' => $c->first_sync_at ?? now()]));
        }, 3);
        if ($proben !== null && $proben !== self::proben($f)) {
            Cache::forever(self::kluchProben($f), (bool) $proben);
        }
        foreach (array_keys($site) as $vid) {
            self::lanec($f, $vid) && self::izramni($f, $vid, $site[$vid]);
        }
    }

    private static function kluchProben(Firm $f): string
    {
        return "krste.proben.{$f->id}";
    }

    /** Прочитан во мигот, за она што не се враќа: страна по последниот ид е празна, а `trial` го носи. */
    public static function probenSega(Firm $f, ErpConnection $c, string $vid): bool
    {
        $da = self::zemi($c->url, $c->token, self::VIDOVI[$vid]['pat'], ['after' => PHP_INT_MAX])['trial'] ?? null;
        if ($da !== null) {
            Cache::forever(self::kluchProben($f), (bool) $da);
        }

        return self::proben($f);
    }

    /** Пробен период: прекинувачот е ЕДЕН и е во Крсте (Подесувања → Сметководство); тука само се памети. */
    public static function proben(Firm $f): bool
    {
        return (bool) Cache::get(self::kluchProben($f), true);
    }

    /**
     * Бравата таму = прокнижен тука. Се разидуваат само кога врската паднала точно меѓу двете
     * (или прокнижено пред да постои `book`) — секоја проверка ги израмнува.
     */
    private static function izramni(Firm $f, string $vid, array $zapisi): void
    {
        $zakluceni = array_keys(array_filter($zapisi, fn ($r) => ($r['state'] ?? '') === 'booked'));
        $e = fn () => ErpRecord::ofFirm($f)->where('kind', $vid)->whereNotNull('local_id')->where('gone', false);
        $statusi = fn ($q, string $op) => $q->whereIn('local_id', self::nashi($f, $vid)->where('status', $op, 'posted')->select('id'));

        $treba = $statusi($e(), '=')->whereNotIn('external_id', $zakluceni)->whereColumn('imported_hash', 'hash')->get();
        if ($treba->isNotEmpty() && ($c = ErpConnection::ofFirm($f)->first())) {
            rescue(fn () => self::prati($c, $vid, 'book', $treba), report: false);
        }
        // ⚠ Не веднаш: налогот што токму сега се книжи е заклучен таму, а тука уште „нов“.
        if ($zakluceni && self::proben($f)) {
            self::otkluci($statusi($e(), '!=')->whereIn('external_id', $zakluceni)->where('updated_at', '<', now()->subMinutes(10))->pluck('local_id')->all(), $vid);
        }
    }

    // ── книжење: бравата во Крсте ───────────────────────────────────────────

    /** @return array<int, array> ид во ЕРП-от → одговорот; `book` носи отисок на преземената верзија, `take` на понудената */
    public static function prati(ErpConnection $c, string $vid, string $sto, \Illuminate\Support\Collection $zapisi): array
    {
        $o = [];
        foreach ($zapisi->chunk(self::PO_DOKUMENTI) as $del) {
            ErpRecord::whereIn('id', $del->pluck('id'))->update(['updated_at' => now()]);
            $telo = in_array($sto, ['unbook', 'release'], true) ? ['ids' => $del->pluck('external_id')->values()->all()]
                : ['documents' => $del->map(fn ($e) => ['id' => $e->external_id, 'hash' => ($sto === 'take' ? $e->data : $e->imported_data)['hash'] ?? ''])->values()->all()];
            $o += collect(self::zemi($c->url, $c->token, self::VIDOVI[$vid]['pat'].'/'.$sto, telo: $telo)['data'] ?? [])->keyBy('id')->all();
        }

        return $o;
    }

    /**
     * Пред налогот: секој преземен документ се потврдува и се заклучува во Крсте. Сменет таму, тргнат
     * или Крсте не одговара → не се книжи (нема од каде да се знае дали е ист). Другите не прашуваат ништо.
     *
     * @param  iterable<Document|BankStatement>  $dokumenti  од ист модел
     * @return array<int, DocumentLocked>  ид на документот → зошто не смее
     */
    public static function proknizi(iterable $dokumenti): array
    {
        $ne = [];
        // Изводот може да е и увезен од датотека, па подоцна врзан со оној од Крсте — затоа таму изворот не се гледа.
        $grupi = collect($dokumenti)->filter(fn ($d) => in_array($d->status, ['new', 'checked'], true) && ($d instanceof BankStatement
            ? self::lanec(Firm::findOrFail($d->firm_id), KrsteIzvodi::VID) : $d->source === 'erp' && ! empty(self::VIDOVI[$d->kind]['doc'])))
            ->groupBy(fn ($d) => "{$d->firm_id}|".($d instanceof BankStatement ? KrsteIzvodi::VID : $d->kind));
        foreach (self::ima() ? $grupi : [] as $kluch => $del) {
            [$firma, $vid] = explode('|', $kluch);
            $zapisi = ErpRecord::where('firm_id', $firma)->where('kind', $vid)->whereIn('local_id', $del->pluck('id'))->get();
            if ($zapisi->isEmpty()) {
                continue;       // увезен од датотека
            }
            $c = ErpConnection::where('firm_id', $firma)->first();
            // ⚠ Пред прашањето и веќе запишано: Крсте состојбата ја чита од нас. Кој таму менува по овој миг, гледа
            // „прокнижена“; кој почнал порано, ја држи бравата додека `book` не го види новиот отисок.
            self::seKnizi($zapisi->pluck('id')->all(), true);
            foreach ($zapisi->chunk(self::PO_DOKUMENTI) as $x) {
                try {
                    $o = $c ? self::prati($c, $vid, 'book', $x) : [];
                    $zosto = $c ? 'Крсте не го потврди документот.' : 'Врската со Крсте не е поставена.';
                } catch (ValidationException $e) {
                    $o = [];
                    $zosto = $e->validator->errors()->first();
                }
                foreach ($x as $e) {
                    if (empty($o[$e->external_id]['ok'])) {
                        $ne[$e->local_id] = new DocumentLocked('Не е прокнижен: '.(($o[$e->external_id]['message'] ?? null) ?: $zosto));
                        self::seKnizi([$e->id], false);
                    }
                }
            }
        }

        return $ne;
    }

    /** @param list<int> $zapisi  ид на `erp_records`; часот е на базата — со него го споредува и погледот (`KrstePogled`) */
    private static function seKnizi(array $zapisi, bool $da): void
    {
        if (self::imaPogled()) {
            ErpRecord::whereIn('id', $zapisi)->toBase()->update(['booking_at' => $da ? DB::raw('CURRENT_TIMESTAMP') : null]);
        }
    }

    /** @param array<int> $ids  наши документи, или изводи со `$vid` */
    private static function poNashi(array $ids, ?string $vid): Builder
    {
        return ErpRecord::whereIn('kind', $vid ? [$vid] : self::vidovi(true))->whereIn('local_id', $ids);
    }

    /** Паднат налог: документот пак е само преземен. @param array<int> $ids */
    public static function neSeKnizi(array $ids, ?string $vid = null): void
    {
        if ($ids && self::ima()) {
            self::seKnizi(self::poNashi($ids, $vid)->pluck('id')->all(), false);
        }
    }

    /**
     * Во трансакцијата на налогот, под брава: согласноста од Крсте уште ли важи. Истечена (бавно книжење, друг го откажал
     * во меѓувреме) → таму документот веќе смеел да се смени. Ознаката се трга во ИСТИОТ commit со „прокнижен“.
     */
    public static function potvrdi(Document|BankStatement $d): void
    {
        $izvod = $d instanceof BankStatement;
        if (! self::ima() || ! self::imaPogled() || ($izvod ? ! self::lanec(Firm::findOrFail($d->firm_id), KrsteIzvodi::VID) : $d->source !== 'erp')) {
            return;
        }
        $e = self::poNashi([$d->id], $izvod ? KrsteIzvodi::VID : $d->kind)->lockForUpdate()->selectRaw('id, CASE WHEN '.KrstePogled::vazi('booking_at').' THEN 1 ELSE 0 END AS vazi')->toBase()->get();
        if ($e->contains(fn ($x) => ! $x->vazi)) {
            throw new DocumentLocked('Не е прокнижен: потврдата од Крсте истече — пробај пак.');
        }
        self::seKnizi($e->pluck('id')->all(), false);
    }

    /** Сторниран налог е факт што го гледа Крсте; дали тоа го отклучува документот, одлучува тој. @param array<int> $ids */
    public static function storniran(array $ids, ?string $vid = null): void
    {
        if (self::ima() && self::imaPogled()) {
            self::poNashi($ids, $vid)->update(['reversed' => true]);
        }
    }

    /** Меѓу објавата и „Мигрирај“ колоните ги нема, а книжењето мора да работи. */
    public static function imaPogled(): bool
    {
        return self::$pogled = self::$pogled || Schema::hasColumn('erp_records', 'booking_at');
    }

    private static bool $pogled = false;

    /**
     * Непрокнижен документ не смее да остане заклучен во Крсте (сторно, паднат налог). Не фрла:
     * што не поминало сега, го дофаќа `izramni`. Во живо Крсте одбива — таму останува заклучен.
     *
     * @param  list<int>|array<int, int>  $ids  наши документи (или изводи, со `$vid`)
     */
    public static function otkluci(array $ids, ?string $vid = null): void
    {
        if ($ids === [] || ! self::ima()) {
            return;
        }
        $zapisi = $vid === KrsteIzvodi::VID
            ? ErpRecord::where('kind', $vid)->whereIn('local_id', BankStatement::whereIn('id', $ids)->where('status', '!=', 'posted')->select('id'))->get()
                ->filter(fn ($e) => self::lanec(Firm::findOrFail($e->firm_id), $vid))
            : ErpRecord::whereIn('kind', self::vidovi(true))->whereIn('local_id', Document::whereIn('id', $ids)->where('source', 'erp')->where('status', '!=', 'posted')->select('id'))->get();
        foreach ($zapisi->groupBy(fn ($e) => "{$e->firm_id}|{$e->kind}") as $kluch => $del) {
            [$firma, $vid] = explode('|', $kluch);
            if ($c = ErpConnection::where('firm_id', $firma)->first()) {
                rescue(fn () => self::prati($c, $vid, 'unbook', $del), report: false);
            }
        }
    }

    /** Што се случило со документот во Крсте по преземањето. По книжењето не би смеело — освен кај книжените пред да постои бравата. */
    public static function zabeleshka(Document $d): ?string
    {
        $e = $d->status !== 'withdrawn' && self::ima() ? $d->erpRecord : null;

        return match (true) {
            $e === null                  => null,
            $e->gone                     => 'тргнат во Крсте',
            $e->hash !== $e->imported_hash => $d->status === 'posted' ? 'сменет во Крсте по книжењето' : 'сменет во Крсте',
            default                      => null,
        };
    }

    private static function zapishi(Firm $f, string $vid, array $zapisi, bool $vekje): void
    {
        $ima = ErpRecord::ofFirm($f)->where('kind', $vid)->get()->keyBy('external_id');
        $novi = [];
        $dok = ! empty(self::VIDOVI[$vid]['doc']);
        $izvod = $vid === KrsteIzvodi::VID;
        $knizeni = $dok || $izvod ? self::nashi($f, $vid)->when($dok, fn ($q) => $q->where('source', 'erp'))->where('status', 'posted')->pluck('id')->flip() : collect();
        $chekaat = $izvod ? KrsteIzvodi::nedovrsheni($f)->flip() : collect();
        foreach ($zapisi as $id => $r) {
            $brava = $dok && ($r['state'] ?? '') === 'booked';
            $koristen = $dok || $izvod || ($r['used'] ?? false);
            // Не се податок за записот: прва фактура не го прави клиентот „сменет“, состојбата таму — документот.
            unset($r['used'], $r['state']);
            $ime = $izvod ? "Извод {$r['number']} од ".date('d.m.Y', strtotime((string) $r['date'])) : mb_substr($dok ? trim(($r['number'] ?? $r['own_number'] ?? '').' '.($r['partner']['name'] ?? '')) : (string) $r['name'], 0, 255);
            // Курсот на влезната во Крсте се дотерува по плаќањето, а кај нас оди НБРСМ — затоа не ја прави „сменета“.
            $h = hash('sha256', json_encode($vid === 'purchase_invoice' ? array_diff_key($r, ['rate' => 1]) : $r, JSON_UNESCAPED_UNICODE));
            $e = $ima->get($id);
            if ($e === null) {
                $novi[] = ['firm_id' => $f->id, 'kind' => $vid, 'external_id' => $id, 'label' => $ime, 'data' => json_encode($r, JSON_UNESCAPED_UNICODE),
                    'search' => ErpRecord::tekst($ime, $r), 'hash' => $h, 'offered' => $koristen || $vekje, 'created_at' => now(), 'updated_at' => now()];
                continue;
            }
            // Прокнижена, а во Крсте му ја смениле адресата на клиентот: отисокот е друг, износите се исти — не е „сменета“.
            $samoKlient = $e->local_id !== null && $e->imported_hash !== $h && ($brava || $knizeni->has($e->local_id)) && self::istaBezKlient($e->imported_data, $r);
            if ($izvod && $e->local_id !== null && $e->imported_hash !== $h) {
                $samoKlient = KrsteIzvodi::neMenuva($e->imported_data, $r, $knizeni->has($e->local_id), $chekaat->has($e->local_id));
            }
            if ($samoKlient || $e->hash !== $h || $e->gone || ($koristen && ! $e->offered)) {
                $e->update(['data' => $r, 'hash' => $h, 'label' => $ime, 'gone' => false, 'offered' => $e->offered || $koristen]
                    + ($samoKlient ? ['imported_hash' => $h, 'imported_data' => $r] : []));
            }
        }
        foreach (array_chunk($novi, 200) as $d) {
            ErpRecord::insert($d);
        }
        $nema = $ima->reject(fn ($e) => isset($zapisi[$e->external_id]) || $e->gone)->pluck('id');
        foreach ($nema->chunk(500) as $d) {
            ErpRecord::whereIn('id', $d)->update(['gone' => true]);
        }
    }

    private static function istaBezKlient(?array $a, array $b): bool
    {
        $bez = fn (array $d) => ['partner' => $d['partner']['id'] ?? null, 'hash' => null] + $d;

        return $a !== null && $bez($a) == $bez($b);
    }

    // ── прегледи ────────────────────────────────────────────────────────────

    public static function sostojba(Firm $f): array
    {
        $c = self::ima() ? ErpConnection::ofFirm($f)->first() : null;
        $o = ['connected' => $c !== null, 'url' => $c?->url, 'last_sync_at' => $c?->last_sync_at?->toIso8601String(), 'last_error' => $c?->last_error,
            'trial' => $c !== null && self::proben($f), 'kinds' => []];
        foreach ($c ? self::VIDOVI : [] as $k => $v) {
            $red = ['key' => $k, 'label' => $v['label'], 'screen' => $v['screen'], 'doc' => ! empty($v['doc']), 'chain' => self::lanec($f, $k), 'permission' => self::dozvola($k)];
            foreach (array_keys(ErpRecord::SOSTOJBI) as $s) {
                $red[$s] = ErpRecord::ofFirm($f)->where('kind', $k)->voSostojba($s)->count();
            }
            $o['kinds'][] = $red;
        }

        return $o;
    }

    /** Забелешки до редовите: што ќе се случи и што фали — пред кликот, не по него. */
    public static function redovi(Firm $f, string $vid, iterable $zapisi): array
    {
        $zapisi = collect($zapisi);
        if (! empty(self::VIDOVI[$vid]['doc'])) {
            return self::redoviDokumenti($f, $vid, $zapisi);
        }
        if ($vid === KrsteIzvodi::VID) {
            return KrsteIzvodi::redovi($f, $zapisi);
        }
        $edb = $vid === 'customer' ? $zapisi->map(fn ($e) => self::edb($e->data['tax_id'] ?? null))->filter()->unique()->values() : collect();
        $isti = $edb->isEmpty() ? collect() : Partner::ofFirm($f)->whereIn('tax_id', $edb)->get()->keyBy('tax_id');

        return $zapisi->map(function (ErpRecord $e) use ($vid, $isti) {
            $d = $e->data;
            $z = [];
            if ($vid === 'customer') {
                $b = self::edb($d['tax_id'] ?? null);
                if ($e->local_id === null && $b && $isti->has($b)) {
                    $z[] = "ист ЕДБ како „{$isti[$b]->name}“ — се врзува за него";
                }
                if (! empty($d['is_foreign']) && empty($d['country'])) {
                    $z[] = 'странски, земјата не е внесена';
                } elseif (! $b && empty($d['is_person']) && empty($d['is_foreign'])) {
                    $z[] = empty($d['tax_id']) ? 'без ЕДБ' : "ЕДБ „{$d['tax_id']}“ нема 13 цифри";
                }
            }
            if ($e->imported_data && $e->hash !== $e->imported_hash) {
                $z[] = 'сменето: '.implode(', ', array_map(fn ($k) => self::POLINJA[$k] ?? $k, array_keys(self::razlika($e->imported_data, $d))));
            }

            return ['id' => $e->id, 'external_id' => $e->external_id, 'local_id' => $e->local_id, 'data' => $d, 'note' => implode(' · ', $z), 'gone' => $e->gone,
                'imported_at' => $e->imported_at?->toIso8601String()];
        })->all();
    }

    private const POLINJA = ['name' => 'назив', 'full_name' => 'полн назив', 'tax_id' => 'ЕДБ', 'address' => 'адреса', 'city' => 'град', 'country' => 'земја', 'phone' => 'телефон',
        'email' => 'е-пошта', 'contact' => 'лице за контакт', 'account_no' => 'жиро сметка', 'is_person' => 'вид лице', 'is_foreign' => 'странски', 'code' => 'шифра', 'unit' => 'мерка',
        'vat_rate' => 'ДДВ', 'kind' => 'вид', 'category' => 'категорија', 'barcode' => 'баркод', 'is_active' => 'активен'];

    private static function razlika(array $staro, array $novo): array
    {
        return array_filter($novo, fn ($v, $k) => ! array_key_exists($k, $staro) || $staro[$k] !== $v, ARRAY_FILTER_USE_BOTH);
    }

    // ── увоз ────────────────────────────────────────────────────────────────

    /**
     * @param  list<int>|null  $ids  null = сите во состојбата
     * @return array{imported: int, errors: list<array{id: int, label: string, message: string}>}
     */
    public static function uvezi(Firm $f, string $vid, string $sostojba, ?array $ids, ?User $u = null): array
    {
        $q = ErpRecord::ofFirm($f)->where('kind', $vid)->voSostojba($sostojba)->when($ids !== null, fn ($b) => $b->whereIn('id', $ids))->orderBy('external_id');
        $n = 0;
        $greshki = [];
        if (! empty(self::VIDOVI[$vid]['doc'])) {
            return self::uveziDokumenti($f, $vid, $sostojba, $q->pluck('id')->all(), $u ?? throw new \LogicException('Документ се презема со корисник.'));
        }
        if ($vid === KrsteIzvodi::VID) {
            return KrsteIzvodi::uvezi($f, $sostojba, $q->pluck('id')->all(), $u ?? throw new \LogicException('Извод се презема со корисник.'));
        }
        foreach ($q->pluck('id') as $id) {
            try {
                $n += DB::transaction(function () use ($f, $vid, $id, $sostojba) {
                    // Под брава и пак проверен: двоен клик или втор компјутер не прави двапати.
                    $e = ErpRecord::ofFirm($f)->voSostojba($sostojba)->lockForUpdate()->find($id);
                    if ($e === null) {
                        return 0;
                    }
                    self::prezemen($e, $vid === 'customer' ? self::klient($f, $e) : self::artikl($f, $e));

                    return 1;
                }, 3);
            } catch (ValidationException $x) {
                $greshki[] = ['id' => (int) $id, 'label' => (string) ErpRecord::whereKey($id)->value('label'), 'message' => $x->validator->errors()->first()];
            }
        }
        if ($n) {
            AuditLog::note('преземање од Крсте', $vid === 'customer' ? 'partners' : 'items', null, self::VIDOVI[$vid]['label'].": {$n}");
        }

        return ['imported' => $n, 'errors' => $greshki];
    }

    public static function prezemen(ErpRecord $e, int $lokalen): void
    {
        $e->update(['local_id' => $lokalen, 'imported_hash' => $e->hash, 'imported_data' => $e->data, 'imported_at' => now(), 'skipped_at' => null]);
    }

    // ── документи ───────────────────────────────────────────────────────────

    private static function redoviDokumenti(Firm $f, string $vid, \Illuminate\Support\Collection $zapisi): array
    {
        // Кај влезните бројот е на добавувачот: „12/2026“ го имаат многумина, па се гледа и од кого е.
        $vlezni = Vidovi::grupa($vid) === 'nabavka';
        $kluch = fn ($broj, $partner) => $vlezni ? "{$broj}|{$partner}" : (string) $broj;
        $rachni = Document::with('partner')->where('firm_id', $f->id)->whereIn('kind', Vidovi::vo(Vidovi::grupa($vid)))->when(! $vlezni, fn ($q) => $q->where('source', '!=', 'erp'))
            ->whereNotIn('status', ['withdrawn', 'ignored'])->whereIn('number', $zapisi->map(fn ($e) => $e->data['number'] ?? null)->filter())->get()
            ->mapWithKeys(fn ($d) => [$kluch($d->number, $d->partner?->erp_customer_id) => $d->id]);
        $nashi = Document::where('firm_id', $f->id)->whereIn('id', $zapisi->pluck('local_id')->filter())->get()->keyBy('id');

        return $zapisi->map(function (ErpRecord $e) use ($rachni, $nashi, $kluch, $vlezni) {
            $z = [];
            if ($e->local_id === null && $rachni->has($kluch($e->data['number'] ?? '', $e->data['partner']['id'] ?? null))) {
                $z[] = $vlezni ? 'веќе има фактура со ист број од истиот добавувач' : 'веќе има рачно внесен документ со ист број';
            }
            if ($g = self::neispraven($e->data)) {
                $z[] = $g;
            }
            if ($d = $nashi->get($e->local_id)) {
                $z[] = mb_strtolower(\App\Resursi\Dokument::SOSTOJBI[$d->status] ?? $d->status);
            }

            return ['id' => $e->id, 'external_id' => $e->external_id, 'local_id' => $e->local_id, 'data' => $e->data, 'note' => implode(' · ', $z), 'gone' => $e->gone,
                'imported_at' => $e->imported_at?->toIso8601String()];
        })->all();
    }

    /** Зошто документот не смее во книгите (договорот е во KONEKTOR.md) — null кога е исправен. */
    private static function neispraven(array $d): ?string
    {
        $zbir = 0;
        foreach ($d['rows'] ?? [] as $r) {
            $red = Money::cents($r['base'] ?? 0) + Money::cents($r['vat'] ?? 0);
            $zbir += $red;
            if (($r['code'] ?? '') === 'rounding') {
                if (abs($red) > 100) {
                    return 'заокружувањето е поголемо од 1 денар';
                }
            } elseif (empty($r['tax_code'])) {
                return 'ставка без даночна шифра (0 % ДДВ — зошто?)';
            }
        }
        if (empty($d['rows'])) {
            return 'нема ставки';
        }
        if (($d['kind'] ?? '') === 'purchase_invoice') {
            if (trim((string) ($d['number'] ?? '')) === '') {
                return 'нема број од добавувачот — внеси го во Крсте';
            }
            if (($d['currency'] ?? 'MKD') !== 'MKD' && ($d['partner']['country'] ?? '') === 'MK') {
                return "фактурата е во {$d['currency']}, а добавувачот стои како домашен — во Крсте означи го „Странски“";
            }
        }
        if (! preg_match('/^([A-Z]{2})?$/', (string) ($d['partner']['country'] ?? ''))) {
            return 'земјата на клиентот не е код од две букви';
        }

        return $zbir === Money::cents($d['total'] ?? 0) ? null : 'збирот на ставките не е вкупното на документот';
    }

    /**
     * Прво ЕРП-от ги означува како преземени (таму уште се менуваат), па влегуваат тука. Прекин меѓу
     * двете не прави штета: таков документ и понатаму се нуди како нов, а повторувањето е безбедно.
     *
     * @param  list<int>  $ids
     */
    private static function uveziDokumenti(Firm $f, string $vid, string $sostojba, array $ids, User $u): array
    {
        $c = ErpConnection::ofFirm($f)->first() ?? throw ValidationException::withMessages(['krste' => 'Врската со Крсте не е поставена.']);
        $pat = self::VIDOVI[$vid]['pat'];
        $n = 0;
        $greshki = [];
        $ne = function (ErpRecord $e, string $t) use (&$greshki) {
            $greshki[] = ['id' => $e->id, 'label' => $e->label, 'message' => $t];
        };
        foreach (array_chunk($ids, self::PO_DOKUMENTI) as $del) {
            $zapisi = ErpRecord::ofFirm($f)->whereIn('id', $del)->orderBy('external_id')->get()->filter(function ($e) use ($ne) {
                $g = self::neispraven($e->data);
                $g && $ne($e, $g);

                return $g === null;
            });
            if ($zapisi->isEmpty()) {
                continue;
            }
            try {
                $o = self::zemi($c->url, $c->token, "{$pat}/take", telo: ['documents' => $zapisi->map(fn ($e) => ['id' => $e->external_id, 'hash' => $e->data['hash'] ?? ''])->values()->all()]);
            } catch (ValidationException $x) {
                if ($n === 0 && $greshki === []) {
                    throw $x;
                }
                $zapisi->each(fn ($e) => $ne($e, $x->validator->errors()->first()));
                break;
            }
            $po = collect($o['data'] ?? [])->keyBy('id');
            $pusti = [];
            if ($vid === 'purchase_invoice') {
                Kursevi::pripremi($zapisi->filter(fn ($e) => ($e->data['currency'] ?? 'MKD') !== 'MKD')->map(fn ($e) => $e->data['date'])->all());
            }
            foreach ($zapisi as $e) {
                if (empty($po[$e->external_id]['ok'])) {
                    $ne($e, ($po[$e->external_id]['message'] ?? null) ?: 'Крсте не го даде документот — провери повторно.');

                    continue;
                }
                try {
                    $telo = self::telo($vid, $e);
                    $n += DB::transaction(function () use ($f, $vid, $e, $sostojba, $u, $telo) {
                        $sega = ErpRecord::ofFirm($f)->voSostojba($sostojba)->lockForUpdate()->find($e->id);
                        if ($sega === null) {
                            return 0;       // двоен клик или втор компјутер
                        }
                        if ($sega->hash !== $e->hash) {
                            throw ValidationException::withMessages(['krste' => 'Сменет во меѓувреме — преземи го пак.']);
                        }
                        self::soKlient($f, (int) ($e->data['partner']['id'] ?? 0));
                        $r = Sandace::primi($f, $u, $telo);
                        self::prezemen($sega, $r['id']);

                        return 1;
                    }, 3);
                } catch (ValidationException|DocumentLocked $x) {
                    $ne($e, $x instanceof ValidationException ? $x->validator->errors()->first() : $x->getMessage());
                    if ($e->local_id === null) {
                        $pusti[] = $e->external_id;
                    }
                }
            }
            if ($pusti) {
                rescue(fn () => self::zemi($c->url, $c->token, "{$pat}/release", telo: ['ids' => $pusti]));
            }
        }
        if ($n) {
            AuditLog::note('преземање од Крсте', 'documents', null, self::VIDOVI[$vid]['label'].": {$n}");
        }

        return ['imported' => $n, 'errors' => $greshki];
    }

    /** Документот како што влегува кај нас. */
    private static function telo(string $vid, ErpRecord $e): array
    {
        $vlezna = $vid === 'purchase_invoice';
        $d = ['kind' => $vid, 'external_id' => (string) $e->external_id, 'rows' => array_map(
            fn ($x) => ($x['code'] ?? '') === 'rounding' ? ['code' => $vlezna ? 'rounding' : 'other', 'description' => 'Заокружување'] + $x : $x, $e->data['rows'])] + $e->data;
        if ($vlezna) {
            $d['data'] = ['own_number' => $e->data['own_number'] ?? null];
            if (($d['currency'] ?? 'MKD') !== 'MKD') {
                // Среден курс на НБРСМ (чл. 20 ЗДДВ, МСС 21). Курсот по кој се купени девизите е од плаќањето — разликата е курсна.
                $d['data']['erp_rate'] = $e->data['rate'] ?? null;
                $datum = $e->data['date'];
                $d['rate'] = Kursevi::naDen($d['currency'], $datum)
                    ?? throw ValidationException::withMessages(['rate' => "Нема курс за {$d['currency']} на ".date('d.m.Y', strtotime($datum)).' — внеси го во „Курсна листа“.']);
            }
        }

        return $d;
    }

    /** Клиентот на документот што уште не е преземен влегува со сите податоци, не само со оние од фактурата. */
    public static function soKlient(Firm $f, int $erpId): void
    {
        $e = $erpId && self::partner($f, $erpId) === null ? ErpRecord::ofFirm($f)->where('kind', 'customer')->where('external_id', $erpId)->whereNull('local_id')->first() : null;
        if ($e) {
            self::prezemen($e, self::klient($f, $e));
        }
    }

    /** Преземен документ назад во ЕРП-от: прокнижениот се сторнира, таму се отклучува, и пак се нуди. */
    public static function vrati(Document|BankStatement $d, User $u): void
    {
        $f = Firm::findOrFail($d->firm_id);
        $izvod = $d instanceof BankStatement;
        $vid = $izvod ? KrsteIzvodi::VID : $d->kind;
        $e = ($izvod || $d->source === 'erp') && isset(self::VIDOVI[$vid]) && self::lanec($f, $vid) ? ErpRecord::ofFirm($f)->where('kind', $vid)->where('local_id', $d->id)->first() : null;
        if ($e === null) {
            throw new DocumentLocked($izvod ? 'Изводот не е означен со „Книжи“ во Крсте — нема што да се врати.' : 'Документот не е преземен од Крсте.');
        }
        $c = ErpConnection::ofFirm($f)->first() ?? throw ValidationException::withMessages(['krste' => 'Врската со Крсте не е поставена.']);
        if (($d->status === 'posted' || $e->reversed) && ! self::probenSega($f, $c, $vid)) {
            throw new DocumentLocked('Пробниот период е завршен — прокнижен документ не се враќа. Исправката оди со сторно или книжно одобрение.');
        }

        DB::transaction(function () use ($d, $u, $e, $c, $izvod, $vid) {
            $d = $d->newQuery()->with('entry')->whereKey($d->id)->firstOrFail();
            if ($d->status === 'posted') {
                app(StornoEntry::class)->run($d->entry, $u, null, "Вратен во Крсте: {$d->number}");
            }
            $d = $d->newQuery()->whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->journal_entry_id !== null) {
                throw new DocumentLocked('Документот штотуку е прокнижен — пробај пак.');
            }
            // Изводот се чита одново од оригиналот, а бројот му е единствен по сметка — затоа не останува „повлечен“.
            $izvod ? $d->delete() : $d->update(['status' => 'withdrawn']);
            $e->update(['local_id' => null, 'imported_hash' => null, 'imported_data' => null, 'imported_at' => null, 'skipped_at' => null] + (self::imaPogled() ? ['reversed' => false] : []));
            // Последно: ако Крсте не одговори или одбие, сè погоре се враќа.
            $r = self::prati($c, $vid, 'release', collect([$e]))[$e->external_id] ?? null;
            if (empty($r['ok'])) {
                throw new DocumentLocked(($r['message'] ?? null) ?: 'Крсте не го отклучи документот.');
            }
        });
    }

    public static function preskokni(Firm $f, string $vid, array $ids, bool $da): int
    {
        return ErpRecord::ofFirm($f)->where('kind', $vid)->whereNull('local_id')->whereIn('id', $ids)->update(['skipped_at' => $da ? now() : null]);
    }

    public static function povrzana(Firm $f): bool
    {
        return self::ima() && ErpConnection::ofFirm($f)->exists();
    }

    /** Освежување од друг компјутер не смее да влезе среде празнењето. Првото преземање потоа е пак „прво“. */
    public static function zakluci(Firm $f): void
    {
        ErpConnection::ofFirm($f)->lockForUpdate()->firstOrFail()->update(['first_sync_at' => null, 'last_sync_at' => null]);
    }

    /** Сè означено таму → пак „за книжење“ (`Pocetok`). Едно одбиено запира сè: заклучена фактура без книжење тука никој не би ја отклучил. */
    public static function oslobodi(Firm $f): void
    {
        $c = ErpConnection::ofFirm($f)->firstOrFail();
        foreach (array_keys(self::VIDOVI) as $vid) {
            if (! self::lanec($f, $vid)) {
                continue;
            }
            $zapisi = ErpRecord::ofFirm($f)->where('kind', $vid)->where('gone', false)->get(['id', 'external_id']);
            $o = self::prati($c, $vid, 'release', $zapisi);
            if ($e = $zapisi->first(fn ($e) => empty($o[$e->external_id]['ok']))) {
                throw new DocumentLocked(($o[$e->external_id]['message'] ?? null) ?: 'Крсте не ги отклучи документите — ништо не е избришано.');
            }
        }
    }

    /** Избришан кај нас → да не се понуди веднаш пак како „нов“. */
    public static function izbrishan(Firm $f, string $vid, int $localId): void
    {
        if (self::ima()) {
            ErpRecord::ofFirm($f)->where('kind', $vid)->where('local_id', $localId)
                ->update(['local_id' => null, 'imported_hash' => null, 'imported_data' => null, 'imported_at' => null, 'skipped_at' => now()]
                    // Во живо избришан сторниран документ таму и понатаму е заклучен.
                    + (self::imaPogled() && self::proben($f) ? ['reversed' => false] : []));
        }
    }

    /** Нашиот клиент за ид од ЕРП-от — и кога таму е внесен двапати. */
    public static function partner(Firm $f, int $erpId): ?Partner
    {
        $id = self::ima() ? ErpRecord::ofFirm($f)->where('kind', 'customer')->where('external_id', $erpId)->value('local_id') : null;

        return ($id ? Partner::ofFirm($f)->find($id) : null) ?? Partner::ofFirm($f)->where('erp_customer_id', $erpId)->first();
    }

    public static function edb(?string $t): ?string
    {
        $c = preg_replace('/\D/', '', preg_replace('/^\s*MK/iu', '', (string) $t));

        return strlen($c) === 13 && preg_match('/^\s*(MK)?[\d\s]+$/iu', (string) $t) ? $c : null;
    }

    private static function klient(Firm $f, ErpRecord $e): int
    {
        $d = $e->data;
        $edb = self::edb($d['tax_id'] ?? null);
        $p = self::partner($f, $e->external_id);
        $poEdb = false;
        if ($p === null && $edb !== null && ($p = Partner::ofFirm($f)->where('tax_id', $edb)->first())) {
            $poEdb = true;
        }
        $vred = fn (array $x) => [
            'name' => mb_substr((string) $x['name'], 0, 255), 'full_name' => $x['full_name'] ?? null, 'tax_id' => self::edb($x['tax_id'] ?? null),
            'address' => self::sece($x['address'] ?? null, 255), 'city' => self::sece($x['city'] ?? null, 100),
            // „XX“ = не се знае. Не смее да остане MK: би се книжел со домашен ДДВ.
            'country' => $x['country'] ?? (empty($x['is_foreign']) && ! array_key_exists('country', $x) ? 'MK' : 'XX'),
            'phone' => self::sece($x['phone'] ?? null, 60), 'email' => filter_var($x['email'] ?? '', FILTER_VALIDATE_EMAIL) ? self::sece($x['email'], 150) : null,
            'contact' => self::sece($x['contact'] ?? null, 255), 'is_person' => (bool) ($x['is_person'] ?? false),
        ];
        if ($p === null) {
            $p = new Partner(['firm_id' => $f->id, 'is_active' => true]);
        }
        $p->fill(self::sto($p, $vred($d), $e->imported_data ? $vred($e->imported_data) : null, $poEdb || ($p->exists && $p->erp_customer_id && $p->erp_customer_id !== $e->external_id)));
        if (! $p->erp_customer_id) {
            $p->erp_customer_id = $e->external_id;
        }
        if ($p->tax_id && Partner::ofFirm($f)->where('tax_id', $p->tax_id)->when($p->exists, fn ($q) => $q->whereKeyNot($p->id))->exists()) {
            throw ValidationException::withMessages(['tax_id' => "ЕДБ {$p->tax_id} веќе го има друг клиент."]);
        }
        $p->save();

        $s = Smetka::domashna($d['account_no'] ?? null);
        if ($s !== '' && strlen($s) <= 34) {
            // Туѓа сметка не се презема: изводот по неа би го препознал погрешниот клиент.
            PartnerAccount::firstOrCreate(['firm_id' => $f->id, 'number' => $s], ['partner_id' => $p->id]);
        }

        return $p->id;
    }

    private static function artikl(Firm $f, ErpRecord $e): int
    {
        $vred = fn (array $x) => ['code' => mb_substr((string) $x['code'], 0, 60), 'name' => mb_substr((string) $x['name'], 0, 255), 'unit' => self::sece($x['unit'] ?? null, 20), 'vat_rate' => (float) ($x['vat_rate'] ?? 0),
            'kind' => isset(Item::KINDS[$x['kind'] ?? '']) ? $x['kind'] : 'goods', 'category' => self::sece($x['category'] ?? null, 255), 'barcode' => self::sece($x['barcode'] ?? null, 60), 'is_active' => (bool) ($x['is_active'] ?? true)];
        $n = $vred($e->data);
        $a = Item::ofFirm($f)->where('erp_item_id', $e->external_id)->first();
        $isti = Item::ofFirm($f)->where('code', $n['code'])->first();
        if ($isti && $isti->id !== $a?->id && ($a !== null || $isti->erp_item_id !== null)) {
            throw ValidationException::withMessages(['code' => "Шифрата {$n['code']} веќе ја има „{$isti->name}“."]);
        }
        $postoecki = $a === null && $isti !== null;
        $a ??= $isti ?? new Item(['firm_id' => $f->id]);
        $a->fill(self::sto($a, $n, $e->imported_data ? $vred($e->imported_data) : null, $postoecki));
        $a->erp_item_id = $e->external_id;
        $a->save();

        return $a->id;
    }

    /** Кои полиња да се запишат: нов → сите; веќе преземен → само сменетите во ЕРП-от; туѓ/рачно внесен → само празните. */
    private static function sto(\Illuminate\Database\Eloquent\Model $m, array $novo, ?array $staro, bool $samoPrazni): array
    {
        if (! $m->exists) {
            return $novo;
        }
        if ($samoPrazni) {
            return array_filter($novo, fn ($v, $k) => $v !== null && ($m->{$k} === null || $m->{$k} === ''), ARRAY_FILTER_USE_BOTH);
        }

        return $staro === null ? array_filter($novo, fn ($v) => $v !== null) : self::razlika($staro, $novo);
    }

    private static function sece(?string $s, int $n): ?string
    {
        $s = trim((string) $s);

        return $s === '' ? null : mb_substr($s, 0, $n);
    }
}
