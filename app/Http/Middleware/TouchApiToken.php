<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Moduli\Kursevi;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * IP и верзија на апликацијата врз токенот — за „Пријавени уреди“.
 * Запишува САМО кога нешто се сменило: апликацијата праќа десетици повици
 * во минута, а `last_used_at` Sanctum веќе го обновува сам.
 */
class TouchApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof ApiToken) {
            $ip = (string) $request->ip();
            $version = trim((string) $request->header('X-App-Version')) ?: null;

            if ($token->last_ip !== $ip || $token->app_version !== $version) {
                // Тивко: дневникот на уредите не смее да собори вистински повик.
                rescue(fn () => $token->forceFill(['last_ip' => $ip, 'app_version' => $version])->save(), null, false);
            }
        }

        // Курсната листа се полни сама: најмногу еднаш на час, по одговорот — никој не чека на НБРСМ.
        if (! app()->runningUnitTests() && rescue(fn () => Cache::store('file')->add('kursevi:dopolni', 1, 3600), false, false)) {
            defer(fn () => Kursevi::dopolni());
        }

        return $next($request);
    }
}
