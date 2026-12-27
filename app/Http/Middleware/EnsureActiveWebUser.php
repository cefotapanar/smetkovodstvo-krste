<?php

namespace App\Http\Middleware;

use App\Http\Controllers\LozinkaController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Деактивиран корисник со отворена сесија се одјавува при следното барање;
 * најавен со привремена лозинка не стигнува никаде пред да постави своја.
 */
class EnsureActiveWebUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->is_active) {
            Auth::logout();
            $request->session()->invalidate();

            return redirect()->route('login')->withErrors(['email' => 'Корисникот е деактивиран.']);
        }

        if ($request->session()->has(LozinkaController::KLUC) && ! $request->is('lozinka')) {
            return redirect()->route('lozinka');
        }

        return $next($request);
    }
}
