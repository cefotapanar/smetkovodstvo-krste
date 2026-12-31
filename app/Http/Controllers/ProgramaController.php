<?php

namespace App\Http\Controllers;

use App\Actions\System\SchemaStatus;
use App\Models\AuditLog;
use App\Support\Paketi;
use App\Support\SchemaState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Веб-дел на програмата: прво преземање (потоа се ажурира сама) и „Мигрирај“.
 *
 * Миграциите не тргнуваат сами со објавата на кодот: измена на базата со книги
 * ја пушта главен администратор, кога знае дека има бекап.
 */
class ProgramaController extends Controller
{
    /** Што се гледа на почетната: верзија за преземање и колку миграции чекаат. */
    public static function sostojba(): array
    {
        $p = Paketi::za('smetkovodstvo');
        $m = $p->manifest($p->zhiva());

        try {
            $cekaat = count(SchemaState::pending());
        } catch (\Throwable $e) {
            report($e);
            $cekaat = 0;
        }

        return ['verzija' => $m['verzija'] ?? null, 'datum' => $m['datum'] ?? null, 'cekaat' => $cekaat];
    }

    public function prezemi(): BinaryFileResponse
    {
        $p = Paketi::za('smetkovodstvo');
        $dir = $p->zhiva();
        abort_unless($dir !== null, 404, 'Програмата уште не е качена.');

        return response()->download($dir.'/'.$p->zip, 'KontoKrste.zip', ['Content-Type' => 'application/zip']);
    }

    public function migriraj(Request $request, SchemaStatus $schema): RedirectResponse
    {
        abort_unless($request->user()->isSuper(), 403);
        $r = $schema->migrate();
        if ($r['ok']) {
            AuditLog::note('миграција', 'system', null, 'веб');
        }

        return $r['ok'] ? back()->with('ok', $r['message']) : back()->withErrors(['schema' => $r['message']]);
    }
}
