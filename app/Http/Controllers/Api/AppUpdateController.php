<?php

namespace App\Http\Controllers\Api;

use App\Support\Paketi;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Ажурирање на Windows програмата од самиот сервер — истиот договор како кај ЕРП-от. */
class AppUpdateController extends ApiController
{
    public function update(): JsonResponse
    {
        $base = ['local_app' => (string) config('version.local_app'), 'local_app_min' => (string) config('version.local_app_min')];
        $p = Paketi::za('smetkovodstvo');
        $dir = $p->zhiva();
        $m = $p->manifest($dir);
        if ($m === null || ! is_file($dir.'/'.$p->zip)) {
            return response()->json(['available' => false] + $base);
        }

        // Од она што НАВИСТИНА стои на дискот, не од најавата.
        return response()->json(['available' => true, 'version' => (string) ($m['verzija'] ?? ''), 'date' => (string) ($m['datum'] ?? ''), 'size' => filesize($dir.'/'.$p->zip),
            'sha256' => (string) ($m['sha256'] ?? ''), 'notes' => array_values(array_map('strval', (array) ($m['promeni'] ?? [])))] + $base);
    }

    public function package(): BinaryFileResponse
    {
        $p = Paketi::za('smetkovodstvo');
        $dir = $p->zhiva();
        abort_unless($dir !== null, 404, 'Пакетот за програмата уште не е качен.');

        return response()->download($dir.'/'.$p->zip, $p->zip, ['Content-Type' => 'application/zip']);
    }
}
