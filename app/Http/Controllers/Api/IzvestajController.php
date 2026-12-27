<?php

namespace App\Http\Controllers\Api;

use App\Izvestai\Katalog;
use App\Izvestai\Parametri;
use App\Models\Firm;
use App\Support\Xlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Список на извештаи и еден извештај: JSON за екран, HTML за печат, XLSX. */
class IzvestajController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $out = [];
        foreach (Katalog::SITE as $k => [$grupa, $naziv, $dozvola, $param]) {
            if ($grupa !== '' && $request->user()->hasPermission($dozvola)) {
                $out[] = ['key' => $k, 'group' => $grupa, 'title' => $naziv, 'params' => array_map(fn ($p) => ['key' => rtrim($p, '?'), 'label' => Parametri::OPIS[rtrim($p, '?')][0],
                    'type' => Parametri::OPIS[rtrim($p, '?')][1], 'required' => ! str_ends_with($p, '?')], $param)];
            }
        }

        return response()->json(['data' => $out]);
    }

    public function show(Request $request, string $key): Response
    {
        $x = Katalog::SITE[$key] ?? abort(404);
        if (! $request->user()->hasPermission($x[2])) {
            return response()->json(['error' => 'forbidden', 'message' => 'Немате пристап до овој извештај.'], 403);
        }
        $firm = Firm::current();
        $p = Parametri::proveri($x[3], $request, $firm);
        $o = ($x[4])($firm, $p);
        if ($o->podnaslov === '') {
            $o->podnaslov = Parametri::opis($p, $firm);
        }

        return match ($request->query('format', 'json')) {
            'html'  => response(view('izvestaj', ['o' => $o, 'firm' => $firm, 'user' => $request->user()])->render(), 200, ['Content-Type' => 'text/html; charset=utf-8']),
            'xlsx'  => response(Xlsx::build($o->xlsx(['Фирма' => $firm->name])), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']),
            default => response()->json(['data' => $o->json(), 'params' => $p]),
        };
    }
}
