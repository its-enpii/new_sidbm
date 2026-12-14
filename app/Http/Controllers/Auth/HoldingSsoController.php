<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Access\Models\Role;
use App\Domain\Access\Models\UserRole;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\User;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class HoldingSsoController extends Controller
{
    /**
     * Holding roles are intentionally mapped in one place, and the mapping is
     * deliberately total: the launcher (`holding\App\Http\Controllers\LauncherController::roleFor`)
     * only ever issues `tenant_owner` or `tenant_staff`, so refusing one of the
     * two would make every staff handshake fail. Both resolve to the local
     * tenant administrator, exactly as `akubumdes` and `holding` already do.
     */
    private const ROLE_MAP = [
        'tenant_owner' => 'admin',
        'tenant_staff' => 'admin',
    ];

    public function __invoke(
        Request $request,
        TenantResolver $resolver,
        TenantContext $context,
        ShardConnectionManager $connections,
    ): RedirectResponse {
        $token = (string) $request->query('token', '');
        $payload = $token === '' ? null : Cache::store('sso')->pull('sso:'.hash('sha256', $token));

        if (! is_array($payload) || ! $this->isValidPayload($payload) || $this->expiresAt($payload) <= now()->timestamp) {
            return $this->redirectFailed($request);
        }

        if (! $this->hasValidSignature($payload)) {
            return $this->redirectFailed($request);
        }

        $subTenantCode = $payload['sub_tenant_code'];
        try {
            $tenant = is_string($subTenantCode) && $subTenantCode !== ''
                ? $this->resolveSubTenant($resolver, $subTenantCode)
                : $this->defaultTenant();
        } catch (Throwable) {
            return $this->redirectFailed($request, 'Tenant tujuan tidak ditemukan.');
        }

        $role = self::ROLE_MAP[(string) $payload['role']] ?? null;
        if ($role === null) {
            return $this->redirectFailed($request, 'Peran SSO tidak dapat digunakan di aplikasi ini.');
        }

        $this->activateTenant($tenant, $context, $connections);

        try {
            $user = DB::connection('platform')->transaction(function () use ($payload, $tenant): User {
                $values = [
                    'name' => (string) $payload['name'],
                    'status' => 'active',
                    'tenant_id' => $tenant->row_id,
                ];

                $identityPublicId = $this->identityPublicId($payload);
                if ($identityPublicId !== null) {
                    $values['identity_public_id'] = $identityPublicId;
                    $user = User::query()->where('identity_public_id', $identityPublicId)->first();
                } else {
                    $user = null;
                }

                if ($user === null) {
                    $user = User::query()->where('email', $payload['email'])->first();
                }

                if ($user === null) {
                    $user = User::query()->create([
                        ...$values,
                        'password' => Hash::make(bin2hex(random_bytes(20))),
                        'public_id' => (string) Str::ulid(),
                        'email' => (string) $payload['email'],
                        'phone' => 'pending-wa-'.substr(md5((string) Str::ulid()), 0, 8),
                        'username' => 'holding_'.Str::lower(Str::random(16)),
                    ]);
                } else {
                    $user->forceFill($values)->save();
                }

                TenantMembership::query()->updateOrCreate(
                    ['user_id' => $user->row_id],
                    ['tenant_id' => $tenant->row_id, 'status' => 'active', 'joined_at' => now()],
                );

                return $user->fresh() ?? $user;
            });
            $this->syncRole($tenant, $user, self::ROLE_MAP[(string) $payload['role']]);
        } catch (Throwable) {
            return $this->redirectFailed($request);
        }

        if (Auth::check()) {
            Auth::guard('web')->logout();
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        AuthController::markLoginSession($request, $user);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return redirect()->route('dashboard');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isValidPayload(array $payload): bool
    {
        return is_string($payload['email'] ?? null)
            && filter_var($payload['email'], FILTER_VALIDATE_EMAIL) !== false
            && is_string($payload['name'] ?? null)
            && $payload['name'] !== ''
            && is_string($payload['role'] ?? null)
            && $payload['role'] !== ''
            && array_key_exists('sub_tenant_code', $payload)
            && ($payload['sub_tenant_code'] === null || is_string($payload['sub_tenant_code']))
            && is_numeric($payload['exp'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function identityPublicId(array $payload): ?string
    {
        $value = $payload['user']['public_id'] ?? $payload['public_id'] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function expiresAt(array $payload): int
    {
        return (int) $payload['exp'];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hasValidSignature(array $payload): bool
    {
        $secret = (string) config('services.holding_sso.secret');
        $signature = $payload['signature'] ?? null;

        if ($secret === '') {
            return $signature === null;
        }

        if (! is_string($signature)) {
            return false;
        }

        unset($payload['signature']);

        return hash_equals(hash_hmac('sha256', json_encode($payload), $secret), $signature);
    }

    /**
     * Resolve the holding-issued `sub_tenant_code` to *this* application's
     * tenant.
     *
     * The frozen producer contract (see `admin\Services\TenantRegistrationService::subTenantCode`
     * and `admin\Database\Seeders\TenantApplicationSeeder::subTenantCode`) writes
     * `<tenant.code>-<app.slug>` — e.g. tenant `sidbm-local` becomes
     * `sidbm-local-sidbm` for the SIDBM licence. SIDBM's own tenants never match
     * that composite string verbatim, so without this normalization every SSO
     * handshake bounced back to `/login` before the role map was even consulted.
     *
     * We keep the plain-code path first (older licences and every existing test
     * still carry a bare tenant code) and only strip *our own* `-{app_slug}`
     * suffix as a fallback. Nothing is loosened: the result must still be a
     * tenant this app serves, and `TenantResolver` keeps enforcing the
     * shard-ownership guard.
     */
    private function resolveSubTenant(TenantResolver $resolver, string $subTenantCode): Tenant
    {
        try {
            return $resolver->resolveByCode($subTenantCode);
        } catch (Throwable) {
            // Fall through to the composite `<tenant.code>-<app.slug>` form.
        }

        $appSlug = trim((string) config('tenancy.app_slug', ''));
        $suffix = $appSlug === '' ? '' : '-'.$appSlug;

        if ($suffix === '' || ! str_ends_with($subTenantCode, $suffix)) {
            throw (new ModelNotFoundException)->setModel(Tenant::class, [$subTenantCode]);
        }

        $localCode = substr($subTenantCode, 0, -strlen($suffix));

        if ($localCode === '') {
            throw (new ModelNotFoundException)->setModel(Tenant::class, [$subTenantCode]);
        }

        return $resolver->resolveByCode($localCode);
    }

    private function defaultTenant(): Tenant
    {
        $code = (string) config('tenancy.local_tenant', '');
        $tenant = $code === ''
            ? null
            : Tenant::query()->with(['placement.shard'])
                ->whereIn('status', ['active', 'read_only'])
                ->where('code', $code)
                ->first();

        $tenant ??= Tenant::query()->with(['placement.shard'])
            ->whereIn('status', ['active', 'read_only'])
            ->orderBy('row_id')
            ->first();

        if ($tenant === null) {
            throw new RuntimeException('No default tenant is available.');
        }

        return $tenant;
    }

    private function activateTenant(Tenant $tenant, TenantContext $context, ShardConnectionManager $connections): void
    {
        $tenant->loadMissing('placement.shard');
        $placement = $tenant->placement;
        $shard = $placement?->shard;

        if ($placement === null || $shard === null) {
            throw new RuntimeException('Tenant placement is incomplete.');
        }

        $connections->connect($shard);
        $context->initialize($tenant, $placement, $shard);
    }

    private function syncRole(Tenant $tenant, User $user, string $role): void
    {
        $roleModel = Role::query()->firstOrCreate(
            ['code' => $role],
            [
                'name' => (string) (config("permissions.roles.{$role}.name") ?? $role),
                'is_system' => true,
            ],
        );

        UserRole::query()->updateOrCreate(
            ['platform_user_id' => $user->row_id, 'role_row_id' => $roleModel->row_id],
            [],
        );
    }

    private function redirectFailed(Request $request, string $message = 'Sesi masuk cepat tidak valid atau sudah kedaluwarsa.'): RedirectResponse
    {
        Auth::guard('web')->logout();

        return redirect()->route('login')->with('error', $message);
    }
}
