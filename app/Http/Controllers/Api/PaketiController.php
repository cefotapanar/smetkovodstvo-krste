<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PaketGreska;
use App\Http\Controllers\Controller;
use App\Support\Paketi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Објава на пакет за ажурирање од `build.py` (види App\Support\Paketi и
 * API.md → „Објава на пакет“). Со клуч, не со токен: build.py не е
 * корисник, а клучот го има само развивачот (во кодот стои само неговиот отпечаток).
 *
 * Тек: pochni (манифест + sha256 + големина) → del × N (сурови бајти, по
 * најмногу 1,5 MB) → zavrshi (проверка на големина и sha256, па бришење на
 * постарите од последните три).
 */
class PaketiController extends Controller
{
    private function paketi(Request $request, string $app): Paketi
    {
        $hash = strtolower((string) config('paketi.kluc_sha256'));
        abort_if($hash === '', 403, 'Објавата на пакети е заклучена — нема клуч.');
        abort_unless(hash_equals($hash, hash('sha256', (string) $request->header('X-Paketi-Kluc'))), 403, 'Погрешен клуч за пакети.');

        return Paketi::za($app);
    }

    public function stanje(Request $request, string $app): JsonResponse
    {
        return response()->json($this->paketi($request, $app)->stanje());
    }

    public function pochni(Request $request, string $app): JsonResponse
    {
        $p = $this->paketi($request, $app);
        $data = $request->validate([
            'verzija' => ['required', 'string', 'max:20'],
            'sha256' => ['required', 'string', 'size:64'],
            'golemina' => ['required', 'integer', 'min:1'],
            'manifest' => ['required', 'array'],
        ]);

        return $this->greski(function () use ($p, $data) {
            $p->pochni($data['verzija'], $data['sha256'], (int) $data['golemina'], $data['manifest']);

            return ['ok' => true, 'del' => Paketi::NAJGOLEM_DEL];
        });
    }

    /** Сурово тело (application/octet-stream); верзијата и местото во барањето. */
    public function del(Request $request, string $app): JsonResponse
    {
        $p = $this->paketi($request, $app);

        return $this->greski(fn () => ['ok' => true, 'ima' => $p->del(
            (string) $request->query('verzija'),
            (int) $request->query('od', -1),
            (string) $request->getContent(),
        )]);
    }

    public function zavrshi(Request $request, string $app): JsonResponse
    {
        $p = $this->paketi($request, $app);
        $verzija = (string) $request->input('verzija');

        return $this->greski(fn () => ['ok' => true] + $p->zavrshi($verzija));
    }

    private function greski(callable $f): JsonResponse
    {
        try {
            return response()->json($f());
        } catch (PaketGreska $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
