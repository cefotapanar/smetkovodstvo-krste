<?php

namespace App\Moduli;

use App\Models\AuditLog;
use App\Models\ErpConnection;
use App\Models\ErpRecord;
use App\Models\Firm;
use App\Models\Item;
use App\Models\Partner;
use App\Models\PartnerAccount;
use App\Support\Smetka;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Преземање од ЕРП-от „Управник КРСТЕ“: клиенти и артикли (документите одат низ `Sandace`).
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
    ];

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

    private static function zemi(string $url, string $token, string $pat, array $q = []): array
    {
        $ne = fn (string $t) => ValidationException::withMessages(['krste' => $t]);
        try {
            $r = Http::withHeaders([self::ZAGLAVIE => $token])->withUserAgent('SmetkovodstvoKRSTE/'.config('version.number'))
                ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(25)->get("{$url}/api/v1/smetkovodstvo".($pat ? "/{$pat}" : ''), $q);
        } catch (ConnectionException) {
            throw $ne('Крсте не одговара. Пробај повторно подоцна.');
        }
        if ($r->status() === 401) {
            throw $ne('Крсте го одби клучот. Направи нов: Крсте → Подесувања → Сметководство.');
        }
        if (! $r->ok() || ! is_array($r->json())) {
            throw $ne("Крсте врати грешка ({$r->status()}).");
        }

        return $r->json();
    }

    // ── освежи: што нуди ЕРП-от ─────────────────────────────────────────────

    public static function osvezi(Firm $f): void
    {
        $c = ErpConnection::ofFirm($f)->first() ?? throw ValidationException::withMessages(['krste' => 'Врската со Крсте не е поставена.']);
        try {
            // Прво СÈ се прочитува, па се запишува: прекин на половина не смее да
            // ги прогласи останатите за „избришани во Крсте“.
            $site = [];
            foreach (self::VIDOVI as $vid => $v) {
                $site[$vid] = [];
                $po = 0;
                do {
                    $o = self::zemi($c->url, $c->token, $v['pat'], ['after' => $po]);
                    if (! isset($o['data']) || ! is_array($o['data'])) {
                        throw ValidationException::withMessages(['krste' => 'Крсте врати неочекуван одговор.']);
                    }
                    foreach ($o['data'] as $r) {
                        $site[$vid][(int) $r['id']] = $r;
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

        DB::transaction(function () use ($f, $c, $site) {
            // Заклучување: почетната на два компјутера знае да освежи во ист миг.
            $c = ErpConnection::whereKey($c->id)->lockForUpdate()->first();
            foreach ($site as $vid => $zapisi) {
                self::zapishi($f, $vid, $zapisi, $c->first_sync_at !== null);
            }
            $c->update(['last_sync_at' => now(), 'first_sync_at' => $c->first_sync_at ?? now(), 'last_error' => null]);
        }, 3);
    }

    private static function zapishi(Firm $f, string $vid, array $zapisi, bool $vekje): void
    {
        $ima = ErpRecord::ofFirm($f)->where('kind', $vid)->get()->keyBy('external_id');
        $novi = [];
        foreach ($zapisi as $id => $r) {
            $koristen = (bool) ($r['used'] ?? false);
            unset($r['used']);     // не е податок за записот: прва фактура не го прави „сменет“
            $h = hash('sha256', json_encode($r, JSON_UNESCAPED_UNICODE));
            $e = $ima->get($id);
            if ($e === null) {
                $novi[] = ['firm_id' => $f->id, 'kind' => $vid, 'external_id' => $id, 'label' => mb_substr((string) $r['name'], 0, 255), 'data' => json_encode($r, JSON_UNESCAPED_UNICODE),
                    'search' => ErpRecord::tekst((string) $r['name'], $r), 'hash' => $h, 'offered' => $koristen || $vekje, 'created_at' => now(), 'updated_at' => now()];
            } elseif ($e->hash !== $h || $e->gone || ($koristen && ! $e->offered)) {
                $e->update(['data' => $r, 'hash' => $h, 'label' => mb_substr((string) $r['name'], 0, 255), 'gone' => false, 'offered' => $e->offered || $koristen]);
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

    // ── прегледи ────────────────────────────────────────────────────────────

    public static function sostojba(Firm $f): array
    {
        $c = self::ima() ? ErpConnection::ofFirm($f)->first() : null;
        $o = ['connected' => $c !== null, 'url' => $c?->url, 'last_sync_at' => $c?->last_sync_at?->toIso8601String(), 'last_error' => $c?->last_error, 'kinds' => []];
        foreach ($c ? self::VIDOVI : [] as $k => $v) {
            $red = ['key' => $k, 'label' => $v['label'], 'screen' => $v['screen']];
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
    public static function uvezi(Firm $f, string $vid, string $sostojba, ?array $ids): array
    {
        $q = ErpRecord::ofFirm($f)->where('kind', $vid)->voSostojba($sostojba)->when($ids !== null, fn ($b) => $b->whereIn('id', $ids))->orderBy('external_id');
        $n = 0;
        $greshki = [];
        foreach ($q->pluck('id') as $id) {
            try {
                $n += DB::transaction(function () use ($f, $vid, $id, $sostojba) {
                    // Под брава и пак проверен: двоен клик или втор компјутер не прави двапати.
                    $e = ErpRecord::ofFirm($f)->voSostojba($sostojba)->lockForUpdate()->find($id);
                    if ($e === null) {
                        return 0;
                    }
                    $lokalen = $vid === 'customer' ? self::klient($f, $e) : self::artikl($f, $e);
                    $e->update(['local_id' => $lokalen, 'imported_hash' => $e->hash, 'imported_data' => $e->data, 'imported_at' => now(), 'skipped_at' => null]);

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

    public static function preskokni(Firm $f, string $vid, array $ids, bool $da): int
    {
        return ErpRecord::ofFirm($f)->where('kind', $vid)->whereNull('local_id')->whereIn('id', $ids)->update(['skipped_at' => $da ? now() : null]);
    }

    /** Избришан кај нас → да не се понуди веднаш пак како „нов“. */
    public static function izbrishan(Firm $f, string $vid, int $localId): void
    {
        if (self::ima()) {
            ErpRecord::ofFirm($f)->where('kind', $vid)->where('local_id', $localId)
                ->update(['local_id' => null, 'imported_hash' => null, 'imported_data' => null, 'imported_at' => null, 'skipped_at' => now()]);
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
