<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Session\FlashBag;
use BadMethodCallException;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengganti `Illuminate\Session\Middleware\AuthenticateSession`.
 *
 * Alurnya meniru middleware bawaan: hash password ("password_hash_web") di
 * session dibandingkan dengan hash password user saat ini, termasuk recaller
 * cookie "remember me". Bedanya, bila hash tidak cocok (password diubah,
 * re-seed, import legacy, reset), sesi TIDAK dibuang diam-diam lalu user
 * dilempar ke /login tanpa pesan. Sesi dibersihkan secara eksplisit dan user
 * diarahkan 302 ke route `login` dengan flash error yang menjelaskan sebabnya.
 */
final class VerifySessionPasswordHash
{
    public const MESSAGE = 'Sesi Anda berakhir karena kata sandi Anda berubah. Silakan login kembali.';

    public function __construct(private readonly AuthFactory $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->user() || ! $request->user()->getAuthPassword()) {
            return $next($request);
        }

        if ($this->guard()->viaRemember()) {
            $passwordHashFromCookie = explode('|', (string) $request->cookies->get($this->guard()->getRecallerName()))[2] ?? null;

            if (! $passwordHashFromCookie
                || ! $this->validatePasswordHash($request->user()->getAuthPassword(), $passwordHashFromCookie)) {
                return $this->endSession($request);
            }
        }

        $sessionKey = 'password_hash_'.$this->auth->getDefaultDriver();
        $stampedUserId = $request->session()->get(DetectSessionTakeover::USER_ID_KEY);

        if ($stampedUserId === null) {
            // Sesi TANPA penanda `login_user_id` (actingAs di test, sesi lama,
            // adopsi, login via flow yang tidak men-stamp): hash yang tersimpan
            // tidak boleh dijadikan dasar "kata sandi berubah" karena tidak ada
            // bukti hash itu milik user aktif. Adopsi hash user saat ini, lalu
            // biarkan DetectSessionTakeover memutuskan takeover bila relevan.
            $this->storePasswordHashInSession($request);

            return $next($request);
        }

        if ((int) $stampedUserId !== (int) $request->user()->getAuthIdentifier()) {
            // Sesi yang identitasnya dipegang akun LAIN bukan urusan kita: itu
            // takeover antar-tab dan harus diakhiri oleh DetectSessionTakeover
            // dengan pesan yang tepat. Membandingkan hash di sini akan memakai
            // hash akun lama → salah dituduh "kata sandi berubah" (dan 302, padahal
            // seharusnya 401/403 dari middleware otorisasi).
            return $next($request);
        }

        // Sesi sudah di-stamp untuk user aktif: hash berbeda = kata sandi benar-benar
        // berubah (atau sesi lama sebelum adopsi) → terminasi dengan penjelasan.
        // Pengecualian: hash belum pernah tersimpan (sesi lama yang di-stamp) → adopsi.
        if (! $request->session()->has($sessionKey)) {
            $this->storePasswordHashInSession($request);

            return $next($request);
        }

        if (! $this->validatePasswordHash($request->user()->getAuthPassword(), $request->session()->get($sessionKey))) {
            return $this->endSession($request);
        }

        $response = $next($request);
        $this->storePasswordHashInSession($request);

        return $response;
    }

    /**
     * Simpan hash password user saat ini ke session (HMAC bila guard mendukung).
     */
    public function storePasswordHashInSession(Request $request): void
    {
        $user = $request->user();
        if ($user === null || ! $request->hasSession()) {
            return;
        }

        $request->session()->put([
            'password_hash_'.$this->auth->getDefaultDriver() => $this->hashForSession($user),
        ]);

        // Adopsi identitas:
        // - bila penanda lama milik akun lain tertinggal, jangan biarkan basi;
        // - bila sesi memang tidak pernah di-stamp (mis. `actingAs`), tetap TIDAK
        //   men-stamp, agar penilaian "hash berubah" di request berikutnya tidak
        //   memakai hash hasil adopsi sebagai bukti kepemilikan sesi.
        if ($request->session()->has(DetectSessionTakeover::USER_ID_KEY)) {
            $request->session()->put(
                DetectSessionTakeover::USER_ID_KEY,
                (int) $user->getAuthIdentifier(),
            );
        }
    }

    /**
     * Nilai yang harus disimpan di `password_hash_<guard>` untuk user ini
     * (HMAC via `hashPasswordForCookie` bila guard mendukung, selain itu hash mentah).
     * Dipakai juga oleh controller login agar sesi baru langsung lolos verifikasi.
     */
    public function hashForSession(Authenticatable $user): string
    {
        $passwordHash = (string) $user->getAuthPassword();

        try {
            return $this->guard()->hashPasswordForCookie($passwordHash);
        } catch (BadMethodCallException) {
            return $passwordHash;
        }
    }

    private function validatePasswordHash(string $passwordHash, mixed $storedValue): bool
    {
        if (! is_string($storedValue) || $storedValue === '') {
            return false;
        }

        try {
            return hash_equals($this->guard()->hashPasswordForCookie($passwordHash), $storedValue)
                || hash_equals($passwordHash, $storedValue);
        } catch (BadMethodCallException) {
            return hash_equals($passwordHash, $storedValue);
        }
    }

    /**
     * Logout device ini, bersihkan sesi, dan kembalikan user ke /login dengan pesan.
     */
    private function endSession(Request $request): Response
    {
        $this->guard()->logoutCurrentDevice();

        $request->session()->flush();
        $request->session()->regenerateToken();
        FlashBag::flash($request->session(), 'error', self::MESSAGE);

        if (! Route::has('login')) {
            return redirect('/login');
        }

        return redirect()->route('login');
    }

    private function guard(): mixed
    {
        return $this->auth;
    }
}
