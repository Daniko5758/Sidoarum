<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AuthController extends Controller
{
    /** Batas percobaan masuk yang gagal per username dan alamat IP sebelum dikunci sementara. */
    private const MAKS_PERCOBAAN = 5;

    /** Lama kunci (detik) setelah percobaan gagal terakhir. */
    private const DETIK_KUNCI = 60;

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $kunci = Str::transliterate(Str::lower($credentials['username']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($kunci, self::MAKS_PERCOBAAN)) {
            $detik = RateLimiter::availableIn($kunci);

            return back()
                ->withErrors(['username' => "Terlalu banyak percobaan masuk. Coba lagi dalam {$detik} detik."])
                ->withInput($request->only('username'));
        }

        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($kunci, self::DETIK_KUNCI);

            return back()
                ->withErrors(['username' => 'Username atau password tidak valid.'])
                ->withInput($request->only('username'));
        }

        RateLimiter::clear($kunci);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
