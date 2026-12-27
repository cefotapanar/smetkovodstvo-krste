<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DocumentLocked;
use App\Models\AuditLog;
use App\Resursi\Registar;
use App\Resursi\Resurs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Заеднички контролер на ресурсите — види `App\Resursi\Resurs`. */
class ResursController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $res = $this->resurs($request);
        $q = $res->filter($res->query($request), $request);
        $meta = $res->meta(clone $q, $request);
        $per = min(500, max(1, (int) $request->query('per_page', 100)));
        $page = $q->paginate($per);

        return response()->json([
            'data' => collect($page->items())->map(fn ($m) => $res->row($m) + ['updated_at' => $this->ts($m)])->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'count' => count($page->items()),
                'total' => $page->total(), 'last_page' => $page->lastPage()] + $meta,
            'filters' => $res->filters($request),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $res = $this->resurs($request);
        $m = $this->find($res, $request, $id);

        return response()->json(['data' => $res->full($m) + ['updated_at' => $this->ts($m)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $res = $this->resurs($request);
        abort_unless($res->canCreate, 404);
        $data = $request->validate($res->rules($request, null), [], $res->attributes());
        $m = DB::transaction(fn () => $res->save($data, $request->user(), null), 3);
        AuditLog::note('внес', $this->key($request), $m->getKey(), $res->name($m));

        return $this->one($res, $m, 'Зачувано.', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $res = $this->resurs($request);
        $m = $this->find($res, $request, $id);

        // Записот го отворил, а некој друг во меѓувреме го сменил.
        $ts = $request->input('updated_at');
        if ($ts && $ts !== $this->ts($m)) {
            return response()->json(['error' => 'stale', 'message' => 'Записот во меѓувреме го сменил некој друг. Затвори и отвори го пак.'], 409);
        }

        $data = $request->validate($res->rules($request, $m), [], $res->attributes());
        $pred = $m->getAttributes();
        $m = DB::transaction(fn () => $res->save($data, $request->user(), $m->refresh()), 3); // refresh: повторен обид по deadlock мора да ги види измените како измени
        $m->refresh();
        $razlika = array_diff_assoc(array_map('strval', array_filter($m->getAttributes(), 'is_scalar')), array_map('strval', array_filter($pred, 'is_scalar')));
        unset($razlika['updated_at']);
        AuditLog::note('измена', $this->key($request), $m->getKey(), $res->name($m), array_map(
            fn ($k) => [$pred[$k] ?? null, $m->getAttributes()[$k]], array_combine(array_keys($razlika), array_keys($razlika))));

        return $this->one($res, $m, 'Зачувано.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $res = $this->resurs($request);
        abort_unless($res->canDelete, 404);
        $m = $this->find($res, $request, $id);
        if (($m->status ?? null) === 'posted') {
            throw new DocumentLocked('Прокнижено не се брише — прво сторнирај го налогот.');
        }
        $ime = $res->name($m);
        try {
            DB::transaction(fn () => $res->delete($m->newQuery()->findOrFail($m->getKey())), 3);
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_starts_with((string) $e->getCode(), '23')) {
                throw new DocumentLocked("„{$ime}“ се користи на друго место — не се брише.");
            }
            throw $e;
        }
        AuditLog::note('бришење', $this->key($request), $id, $ime);

        return response()->json(['message' => 'Избришано.']);
    }

    public function action(Request $request, int $id, string $action): JsonResponse
    {
        $res = $this->resurs($request);
        abort_unless(in_array($action, $res->actions, true), 404);
        $m = $this->find($res, $request, $id);
        $out = $res->{'do'.Str::studly($action)}($m, $request);
        if (! str_starts_with($action, 'preview')) {
            AuditLog::note($action, $this->key($request), $id, $res->name($m));
        }
        if ($out instanceof Model) {
            return $this->one($res, $out, $res->poraka ?? 'Готово.');
        }

        return response()->json(is_array($out) ? $out : ['message' => (string) $out]);
    }

    public function all(Request $request, string $action): JsonResponse
    {
        $res = $this->resurs($request);
        abort_unless(in_array($action, $res->collectionActions, true), 404);
        $out = $res->{'all'.Str::studly($action)}($request);
        if (! str_starts_with($action, 'preview')) {
            AuditLog::note($action, $this->key($request), null, is_array($out) ? ($out['message'] ?? null) : null);
        }

        return response()->json($out);
    }

    // ── ─────────────────────────────────────────────────────────────────────

    private function key(Request $r): string
    {
        return (string) $r->route()->defaults['resurs'];
    }

    private function resurs(Request $r): Resurs
    {
        return Registar::get($this->key($r));
    }

    private function find(Resurs $res, Request $r, int $id): Model
    {
        return $res->query($r)->whereKey($id)->firstOrFail();
    }

    private function one(Resurs $res, Model $m, string $poraka, int $status = 200): JsonResponse
    {
        $m = $m->fresh() ?? $m;

        return response()->json(['message' => $poraka, 'data' => $res->full($m) + ['updated_at' => $this->ts($m)]], $status);
    }

    private function ts(Model $m): ?string
    {
        return $m->updated_at?->format('Y-m-d H:i:s');
    }
}
