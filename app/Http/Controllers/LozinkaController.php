<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Промена на својата лозинка — по желба, и ЗАДОЛЖИТЕЛНО по најава со привремена.
 *
 * „Привремена“ = пократка од `MIN` знаци. Нема колона во базата намерно: формите
 * не примаат толку кратка, па таква може да постави само некој рачно, на серверот.
 * Така работи и додека базата чека „Мигрирај“ — а него го притиска токму оној што
 * прво мора да се најави.
 */
class LozinkaController extends Controller
{
    public const MIN = 10;

    /** Во сесија: најавен е со привремена, `EnsureActiveWebUser` не го пушта никаде друго. */
    public const KLUC = 'mora_nova_lozinka';

    public static function privremena(string $lozinka): bool
    {
        return mb_strlen($lozinka) < self::MIN;
    }

    public function forma(Request $request): View
    {
        return view('lozinka', ['mora' => $request->session()->has(self::KLUC)]);
    }

    public function smeni(Request $request): RedirectResponse
    {
        $mora = $request->session()->has(self::KLUC);

        $data = $request->validate([
            // Кога мора, старата штотуку ја внел при најавата.
            'current'  => [$mora ? 'nullable' : 'required', 'string'],
            'password' => ['required', 'string', 'min:'.self::MIN, 'confirmed'],
        ], [
            'current.required'   => 'Внесете ја сегашната лозинка.',
            'password.required'  => 'Внесете нова лозинка.',
            'password.min'       => 'Новата лозинка мора да има најмалку '.self::MIN.' знаци.',
            'password.confirmed' => 'Двете нови лозинки не се исти.',
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! $mora && ! Hash::check($data['current'], $user->password)) {
            return back()->withErrors(['current' => 'Сегашната лозинка не е точна.']);
        }
        if (Hash::check($data['password'], $user->password)) {
            return back()->withErrors(['password' => 'Новата лозинка мора да се разликува од сегашната.']);
        }

        // Новата лозинка ги одјавува програмите и „запаметените“ прелистувачи:
        // кој ја знаел старата, не смее да остане внатре (исто како `SaveUser`).
        DB::transaction(function () use ($user, $data) {
            $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete();
        });

        $request->session()->forget(self::KLUC);
        $request->session()->regenerate();

        return redirect()->route('projekt')->with('ok', 'Лозинката е сменета. Со неа се најавувате и во програмата.');
    }
}
