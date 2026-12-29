<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\ErpConnection;
use App\Models\ErpRecord;
use App\Models\Firm;
use App\Moduli\Krste;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Преземање од „Управник КРСТЕ“ — логиката е во `App\Moduli\Krste`. */
class KrsteController extends ApiController
{
    public function index(): JsonResponse
    {
        return response()->json(Krste::sostojba(Firm::current()));
    }

    public function refresh(Request $r): JsonResponse
    {
        Krste::osvezi(Firm::current(), $r->boolean('documents'));

        return response()->json(Krste::sostojba(Firm::current()));
    }

    public function connect(Request $r): JsonResponse
    {
        $d = $r->validate(['url' => ['required', 'string', 'max:255'], 'token' => ['nullable', 'string', 'max:200']], [], ['url' => 'адреса', 'token' => 'клуч']);
        $c = Krste::povrzi(Firm::current(), $d['url'], $d['token'] ?? null);
        AuditLog::note('поврзување', 'krste', $c->id, $c->url);

        return response()->json(['message' => 'Врската со Крсте работи.'] + Krste::sostojba(Firm::current()));
    }

    /** Клучот се брише; веќе преземеното и врските по ид остануваат. */
    public function disconnect(): JsonResponse
    {
        ErpConnection::ofFirm()->delete();
        AuditLog::note('прекината врска', 'krste');

        return response()->json(['message' => 'Врската е прекината.'] + Krste::sostojba(Firm::current()));
    }

    public function records(Request $r, string $kind): JsonResponse
    {
        $d = $r->validate(['status' => ['nullable', Rule::in(array_keys(ErpRecord::SOSTOJBI))], 'q' => ['nullable', 'string', 'max:100']]);
        $s = $d['status'] ?? 'new';
        $v = trim((string) ($d['q'] ?? ''));
        $p = ErpRecord::ofFirm()->where('kind', $kind)->voSostojba($s)->baraj($v)->when(in_array($kind, [...Krste::vidovi(true), \App\Moduli\KrsteIzvodi::VID], true), fn ($q) => $q->orderByDesc('external_id'), fn ($q) => $q->orderBy('label')->orderBy('id'))->paginate($this->poStrana($r));

        return response()->json([
            'data' => Krste::redovi(Firm::current(), $kind, $p->items()),
            'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'count' => count($p->items()), 'total' => $p->total(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function import(Request $r, string $kind): JsonResponse
    {
        $d = $r->validate(['status' => ['required', Rule::in(['new', 'changed', 'rest', 'skipped'])], 'ids' => ['nullable', 'array', 'max:5000'], 'ids.*' => ['integer']]);
        $o = Krste::uvezi(Firm::current(), $kind, $d['status'], $d['ids'] ?? null, $r->user());

        return response()->json($o + ['message' => "Преземени: {$o['imported']}".($o['errors'] ? ', со грешка: '.count($o['errors']) : '').'.']);
    }

    public function skip(Request $r, string $kind): JsonResponse
    {
        $d = $r->validate(['ids' => ['required', 'array', 'max:5000'], 'ids.*' => ['integer'], 'skip' => ['required', 'boolean']]);
        $n = Krste::preskokni(Firm::current(), $kind, $d['ids'], (bool) $d['skip']);

        return response()->json(['message' => ($d['skip'] ? 'Прескокнати: ' : 'Вратени: ').$n.'.']);
    }
}
