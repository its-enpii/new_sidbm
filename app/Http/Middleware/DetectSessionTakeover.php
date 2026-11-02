<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Session\FlashBag;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anti-takeover sesi antar tab.
 *
 * Dua tab pada host yang sama berbagi SATU cookie session. Tanpa penanda,
 * login di tab 2 diam-diam mengganti identitas tab 1 (identity leak). Setiap
 * login yang sah menyimpan `login_user_id`; bila pada request berikutnya id
 * penanda berbeda dari user yang sedang terautentikasi, sesi dianggap diambil
 * alih: logout paksa + invalidate + redirect ke /login dengan pesan jelas
 * (302, bukan 500 dan bukan loop karena sesi sudah bersih).
 */
final class DetectSessionTakeover
{
    public const USER_ID_KEY = 'login_user_id';

    public const LOGIN_AT_KEY = 'login_at';

    public const MESSAGE = 'Sesi Anda berakhir karena ada akun lain yang masuk di tab lain. Silakan login kembali.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Auth::guard('web')->check()) {
            return $next($request);
        }

        $currentUserId = (int) Auth::guard('web')->id();
        $sessionUserId = $request->session()->get(self::USER_ID_KEY);

        if ($sessionUserId === null) {
            // Backward compatibility: sesi lama (sebelum penanda ada) diadopsi
            // oleh user yang sedang aktif, bukan dianggap takeover.
            $request->session()->put(self::USER_ID_KEY, $currentUserId);

            return $next($request);
        }

        if ((int) $sessionUserId !== $currentUserId) {
            return $this->endSession($request);
        }

        return $next($request);
    }

    /**
     * Akhiri sesi yang diambil alih, lalu arahkan ke halaman login dengan pesan.
     */
    private function endSession(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        FlashBag::flash($request->session(), 'error', self::MESSAGE);

        if (! Route::has('login')) {
            return redirect('/login');
        }

        return redirect()->route('login');
    }
}
