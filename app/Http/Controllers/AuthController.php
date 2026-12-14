<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Services\Auth\PasswordSessionRevoker;
use App\Services\Identity\IdentityAuthorityClient;
use App\Services\Identity\IdentityAuthorityUnavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AuthController
{
    public function __construct(private readonly IdentityAuthorityClient $identityAuthority) {}

    /**
     * Two tabs on the same host share one session cookie. A login posted while
     * this session already belongs to another account is never applied
     * silently: the form must opt in with `switch_user=1`.
     */
    public const SWITCH_ACCOUNT_MESSAGE = 'Sesi di peramban ini masih aktif. Centang "Ganti akun" untuk mengakhiri sesi tersebut dan masuk sebagai akun lain.';

    public function showLogin(): Response|RedirectResponse
    {
        if (Auth::check()) {
            $user = Auth::user();
            if ($user?->is_superadmin === true) {
                return redirect()->route('admin.dashboard');
            }
            if ($user?->isRegencyUser()) {
                return redirect()->route('regency.dashboard');
            }

            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/Login', [
            'activeSession' => $this->activeSession(),
        ]);
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $identifier = (string) $request->validated('identifier');
        $password = (string) $request->validated('password');
        $remember = (bool) $request->boolean('remember');
        $switchUser = $request->boolean('switch_user');

        $user = $this->findActiveUser($identifier);

        // Refuse to hijack a session that belongs to another user unless the
        // visitor explicitly confirmed the account switch. The current user is
        // kept signed in (no logout) so their other tab keeps working. The same
        // account re-authenticating in another tab is not a takeover.
        $activeUser = Auth::guard('web')->user();
        if ($activeUser !== null
            && ! $switchUser
            && ($user === null || (int) $user->getAuthIdentifier() !== (int) $activeUser->getAuthIdentifier())) {
            return redirect()
                ->route('login')
                ->withInput($request->only('identifier', 'remember'))
                ->with('error', self::SWITCH_ACCOUNT_MESSAGE);
        }

        if ($user === null) {
            throw ValidationException::withMessages([
                'identifier' => 'Kredensial yang diberikan tidak valid.',
            ]);
        }

        $authorityDecision = 'local';

        if (trim((string) $user->email) !== '' && $this->identityAuthority->isConfigured()) {
            try {
                $authorityPayload = $this->identityAuthority->verify((string) $user->email, $password);

                if ($authorityPayload === null) {
                    throw ValidationException::withMessages([
                        'identifier' => 'Kredensial yang diberikan tidak valid.',
                    ]);
                }

                $authorityPublicId = $authorityPayload['user']['public_id'] ?? null;
                if (is_string($authorityPublicId)
                    && trim($authorityPublicId) !== ''
                    && $user->identity_public_id === null) {
                    $user->forceFill(['identity_public_id' => trim($authorityPublicId)])->save();
                }

                $authorityDecision = 'authority';
            } catch (IdentityAuthorityUnavailable) {
                Log::warning('identity authority unavailable, fallback local hash');
            }
        }

        if ($authorityDecision === 'local' && ! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([
                'identifier' => 'Kredensial yang diberikan tidak valid.',
            ]);
        }

        if ($user->tenant_id === null && ! $user->is_superadmin && ! $user->isRegencyUser()) {
            $membership = $user->memberships()->where('status', 'active')->first();
            $user->forceFill(['tenant_id' => $membership?->tenant_id])->save();
        }

        $user->forceFill(['last_login_at' => now()])->save();

        // Deliberately no invalidate() here: staying signed in, then logging in
        // as the new user, is what lets DetectSessionTakeover end the old tab
        // on its next request — an explicit signal, never a silent identity swap.
        Auth::login($user, $remember);

        // Rotate the session and keep this device signed in with the fresh
        // password hash; every other device of this user is terminated.
        if ($authorityDecision === 'local' || Hash::check($password, (string) $user->password)) {
            PasswordSessionRevoker::revokeOtherSessions($password, $request);
        }

        self::markLoginSession($request, $user);
        self::storePasswordHashInSession($request, $user);

        // Superadmin always lands on platform admin ? ignore intended(/admin)
        // left by a prior guest hit (would 403 non-superadmin, confuse superadmin flows).
        if ($user->is_superadmin === true) {
            $request->session()->forget('url.intended');

            return redirect()->route('admin.dashboard');
        }

        if ($user->isRegencyUser()) {
            $request->session()->forget('url.intended');

            return redirect()->route('regency.dashboard');
        }

        $intended = $request->session()->pull('url.intended');
        if (is_string($intended)) {
            if (
                str_contains(parse_url($intended, PHP_URL_PATH) ?? '', '/admin') ||
                str_contains(parse_url($intended, PHP_URL_PATH) ?? '', '/regency')
            ) {
                $intended = null;
            } elseif ($request->isSecure() || $request->header('X-Forwarded-Proto') === 'https' || str_starts_with((string) config('app.url'), 'https://')) {
                $intended = preg_replace('/^http:/i', 'https:', $intended);
            }
        }

        return redirect()->to($intended ?: route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /**
     * Mark the session as belonging to this user so DetectSessionTakeover can
     * spot a cross-tab identity change. Reused by SSO and Google login paths.
     */
    public static function markLoginSession(Request $request, User $user): void
    {
        $request->session()->put([
            'login_user_id' => (int) $user->getAuthIdentifier(),
            'login_at' => now()->timestamp,
        ]);
    }

    /**
     * Bind the current password hash to the session so the fresh login passes
     * VerifySessionPasswordHash (HMAC via `hashPasswordForCookie` if the guard
     * supports it).
     */
    public static function storePasswordHashInSession(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $guard = Auth::guard('web');
        $passwordHash = $user->fresh()?->getAuthPassword();
        if ($passwordHash === null) {
            return;
        }

        if (method_exists($guard, 'hashPasswordForCookie')) {
            $passwordHash = $guard->hashPasswordForCookie($passwordHash);
        }

        // `getName()` is the session guard key ('login_web_<sha1>'), not the
        // guard name; AuthenticateSession reads 'password_hash_'.$defaultGuard.
        $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $passwordHash);
    }

    private function findActiveUser(string $identifier): ?User
    {
        return User::query()
            ->where(function ($query) use ($identifier): void {
                $query->where('username', $identifier)
                    ->orWhere('email', $identifier);
            })
            ->where('status', 'active')
            ->first();
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function activeSession(): ?array
    {
        $user = Auth::guard('web')->user();

        if ($user === null) {
            return null;
        }

        return [
            'id' => (int) $user->getAuthIdentifier(),
            'name' => (string) ($user->name ?: $user->username),
        ];
    }
}
