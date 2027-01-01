<?php

namespace App\Moduli;

use App\Exceptions\DocumentLocked;
use App\Models\Account;
use App\Models\Document;
use App\Models\Firm;
use App\Models\Partner;
use App\Models\TaxCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Прием на документ од ЕРП-от во каноничен облик — договорот е во KONEKTOR.md.
 *
 * Ја користат преземањето (`Krste::uvezi`) и „⬇ Увези…“ во Сандачето — па се проба и без поврзување.
 *
 *   ист документ двапати → ништо; изменет, непрокнижен → нова верзија;
 *   изменет, прокнижен → одбиен (409), ЕРП-от мора прво да побара сторно.
 */
final class Sandace
{
    /** @return array{status: string, id: int} */
    public static function primi(Firm $firm, User $user, array $d): array
    {
        foreach (['kind', 'external_id', 'date', 'rows'] as $k) {
            if (empty($d[$k])) {
                throw ValidationException::withMessages([$k => "Во документот фали „{$k}“."]);
            }
        }
        if (! isset(Vidovi::SITE[$d['kind']])) {
            throw ValidationException::withMessages(['kind' => "Непознат вид документ „{$d['kind']}“."]);
        }
        $hash = hash('sha256', json_encode($d, JSON_UNESCAPED_UNICODE));

        return DB::transaction(function () use ($firm, $user, $d, $hash) {
            $star = Document::where('firm_id', $firm->id)->where('source', 'erp')->where('kind', $d['kind'])->where('external_id', (string) $d['external_id'])->lockForUpdate()->first();
            if ($star && $star->content_hash === $hash && $star->status !== 'withdrawn') {
                return ['status' => $star->status, 'id' => $star->id];
            }
            if ($star && $star->status === 'posted') {
                throw new DocumentLocked("Документот {$star->number} е прокнижен — прво сторно во сметководството.");
            }
            if ($star && $star->status !== 'new') {
                $star->update(['status' => 'new']);
            }
            $partner = isset($d['partner']) ? self::partner($firm, $d['partner']) : null;
            $rows = array_map(fn ($r, $i) => self::red($firm, $r, $i + 1), array_values($d['rows']), array_keys(array_values($d['rows'])));
            if ($d['kind'] === 'purchase_invoice') {
                $rows = Raspored::dopolni($firm->id, $partner?->id, $star, $rows);
                // Со кој вид дошла ставката: по нов вид од Крсте важи тој, инаку останува што човекот средил тука.
                $vidovi = array_filter(collect($rows)->mapWithKeys(fn ($r) => [Raspored::norm($r['description'] ?? '') => $r['expense_type'] ?? null])->all());
                $vidovi && $d['data'] = ['expense_types' => $vidovi] + ($d['data'] ?? []);
            }

            $doc = Dokumenti::save($firm, $user, [
                'kind' => $d['kind'], 'source' => 'erp', 'external_id' => (string) $d['external_id'], 'version' => ($star->version ?? 0) + 1, 'content_hash' => $hash,
                'number' => $d['number'] ?? null, 'date' => $d['date'], 'tax_date' => $d['tax_date'] ?? null, 'due_date' => $d['due_date'] ?? null,
                'partner_id' => $partner?->id, 'partner_data' => $d['partner'] ?? null, 'currency' => $d['currency'] ?? 'MKD', 'rate' => $d['rate'] ?? 1,
                'description' => $d['description'] ?? null, 'data' => $d['data'] ?? null, 'rows' => $rows,
            ], $star);

            return ['status' => 'new', 'id' => $doc->id];
        }, 3);
    }

    /** ЕРП-от го повлекол („Откажи книжење“): може само додека не е прокнижен. */
    public static function povleci(Firm $firm, string $kind, string $externalId): void
    {
        $d = Document::where('firm_id', $firm->id)->where('source', 'erp')->where('kind', $kind)->where('external_id', $externalId)->firstOrFail();
        if ($d->status === 'posted') {
            throw new DocumentLocked("Документот {$d->number} е прокнижен — трајно заклучен.");
        }
        $d->update(['status' => 'withdrawn']);
    }

    private static function partner(Firm $firm, array $p): Partner
    {
        $edb = preg_replace('/\D/', '', (string) ($p['tax_id'] ?? ''));
        $n = empty($p['id']) ? null : Krste::partner($firm, (int) $p['id']);
        $n ??= $edb !== '' ? Partner::where('firm_id', $firm->id)->where('tax_id', $edb)->first() : null;
        $n ??= Partner::create(['firm_id' => $firm->id, 'name' => $p['name'] ?? 'Без име', 'tax_id' => $edb ?: null, 'address' => $p['address'] ?? null, 'city' => $p['city'] ?? null,
            'country' => $p['country'] ?? (empty($p['is_foreign']) ? 'MK' : 'XX'), 'is_person' => (bool) ($p['is_person'] ?? false), 'is_active' => true]);
        if (! empty($p['id']) && ! $n->erp_customer_id) {
            $n->update(['erp_customer_id' => (int) $p['id']]);
        }

        return $n;
    }

    private static function red(Firm $firm, array $r, int $no): array
    {
        $out = array_intersect_key($r, array_flip(['code', 'expense_type', 'description', 'stock', 'side', 'base', 'vat', 'cost', 'shelf', 'shelf_vat']));
        if (! empty($r['tax_code'])) {
            $out['tax_code_id'] = TaxCode::where('code', $r['tax_code'])->value('id') ?? throw ValidationException::withMessages(['rows' => "Ставка {$no}: непозната даночна шифра „{$r['tax_code']}“."]);
        }
        if (! empty($r['account'])) {
            $out['account_id'] = Account::where('firm_id', $firm->id)->where('code', $r['account'])->value('id') ?? throw ValidationException::withMessages(['rows' => "Ставка {$no}: нема конто {$r['account']}."]);
        }

        return $out;
    }
}
