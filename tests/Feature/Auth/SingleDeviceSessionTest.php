<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Controllers\AuthController;
use App\Http\Middleware\DetectSessionTakeover;
use App\Http\Middleware\VerifySessionPasswordHash;
use App\Http\Requests\LoginRequest;
use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use BadMethodCallException;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class SingleDeviceSessionTest extends TestCase
{
    use IssuesTenantLicense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        // These tests exercise the login/session markers, not the hash guard; a
        // re-login here rehashes the password, which the hash guard would end.
        $this->withoutMiddleware(AuthenticatesSessions::class);

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);
    }

    private function passwordHashMatches(string $hash, string $stored): bool
    {
        Auth::forgetGuards();
        $guard = Auth::guard('web');

        try {
            return hash_equals($guard->hashPasswordForCookie($hash), $stored) || hash_equals($hash, $stored);
        } catch (BadMethodCallException|\Throwable) {
            return hash_equals($hash, $stored);
        }
    }

    public function test_logging_in_from_new_device_invalidates_previous_session_via_session_hash(): void
    {
        $password = 'secret-password-123';
        $user = $this->createTenantUser($password);

        // Device 1 stores its password hash in a session.
        $oldHash = $this->passwordHashForSession($user);

        // Device 2 logs in the same account on another host. Single-device login
        // calls logoutOtherDevices(), which rehashes with a new random salt.
        $this->post('/login', [
            'identifier' => $user->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        $this->assertTrue(Hash::check($password, (string) $user->fresh()->password));
        $this->assertNotSame($oldHash, $user->fresh()->password);

        // Device 1 can no longer reach the app: the guard ends its session and
        // redirects to /login with an explanation (302, not 500, not a loop).
        $this->post('/login', [
            'identifier' => $user->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');
        session()->put('password_hash_web', $oldHash);

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(session()->driver());
        // Resolve the user through the guard (as the web stack does).
        $request->setUserResolver(fn () => Auth::guard('web')->user());
        $response = (new VerifySessionPasswordHash($this->app['auth']))->handle($request, fn () => response('should-not-run'));

        $this->assertSame(302, $response->status());
        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(VerifySessionPasswordHash::MESSAGE, session('error'));
        $this->assertNull(Auth::guard('web')->user());
    }

    public function test_login_writes_the_password_hash_under_the_key_the_hash_guard_reads(): void
    {
        $password = 'secret-password-123';
        $user = $this->createTenantUser($password);

        $this->post('/login', [
            'identifier' => $user->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        // Authentication happened, so the hash cannot legitimately be missing.
        $this->assertTrue(
            session()->has('password_hash_web'),
            'Login must store password_hash_web; the hash guard reads that key.',
        );

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(session()->driver());
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        $response = (new VerifySessionPasswordHash($this->app['auth']))->handle($request, fn () => response('ok', 200));

        // Same user, unchanged password: the guard must not end the session.
        $this->assertSame(200, $response->status());
    }

    public function test_verify_session_password_hash_passes_through_when_hash_matches(): void
    {
        $password = 'secret-password-123';
        $user = $this->createTenantUser($password);
        $second = $this->secondTenantUser($user, $password);

        $this->post('/login', [
            'identifier' => $second->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(session()->driver());
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        $response = (new VerifySessionPasswordHash($this->app['auth']))->handle($request, fn () => response('ok', 200));

        $this->assertSame(200, $response->status());
        $this->assertSame((int) $second->row_id, (int) Auth::guard('web')->id());
    }

    public function test_session_still_valid_when_stored_password_hash_matches(): void
    {
        $password = 'secret-password-123';
        $user = $this->createTenantUser($password);

        $this->post('/login', [
            'identifier' => $user->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        $this->get('/dashboard')->assertOk();
        $fresh = $user->fresh();
        $this->assertTrue($this->passwordHashMatches((string) $fresh->password, (string) session('password_hash_web')));
    }

    /**
     * Build the value AuthenticateSession stores for the user (HMAC cookie hash
     * or raw hash, mirroring VerifySessionPasswordHash::validatePasswordHash).
     */
    private function passwordHashForSession(User $user): string
    {
        Auth::forgetGuards();
        $guard = Auth::guard('web');
        $hash = (string) $user->getAuthPassword();

        try {
            return $guard->hashPasswordForCookie($hash);
        } catch (BadMethodCallException|\Throwable) {
            return $hash;
        }
    }

    public function test_logging_in_as_another_account_without_confirmation_keeps_current_session(): void
    {
        [$password, $first, $second] = $this->twoTenantUsers();

        // Tab 1 signs in through the real login endpoint.
        $this->post('/login', [
            'identifier' => $first->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');
        $this->assertSame((int) $first->row_id, (int) session('login_user_id'));

        // Tab 2 (same browser) posts another account without ticking "Ganti akun".
        // The active user must be kept; nobody is thrown out.
        $response = app(AuthController::class)->login($this->loginRequestFor([
            'identifier' => $second->username,
            'password' => $password,
        ]));

        $this->assertSame(302, $response->status());
        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(AuthController::SWITCH_ACCOUNT_MESSAGE, session('error'));
        $this->assertSame((int) $first->row_id, (int) Auth::guard('web')->id());
        $this->assertSame((int) $first->row_id, (int) session('login_user_id'));
        $this->get('/dashboard')->assertOk();
    }

    public function test_login_as_another_account_with_switch_user_takes_over_session(): void
    {
        [$password, $first, $second] = $this->twoTenantUsers();

        $this->post('/login', [
            'identifier' => $first->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');
        $firstSessionId = session()->getId();

        $response = app(AuthController::class)->login($this->loginRequestFor([
            'identifier' => $second->username,
            'password' => $password,
            'switch_user' => '1',
        ]));

        $this->assertSame(302, $response->status());
        $this->assertSame(route('dashboard'), $response->getTargetUrl());
        $this->assertSame((int) $second->row_id, (int) Auth::guard('web')->id());
        $this->assertSame((int) $second->row_id, (int) session('login_user_id'));
        $this->assertIsInt(session('login_at'));
        $this->assertNotSame($firstSessionId, session()->getId());
        $this->get('/dashboard')->assertOk();
    }

    public function test_detect_session_takeover_ends_a_session_used_by_another_account(): void
    {
        [$password, $first, $second] = $this->twoTenantUsers();

        $this->post('/login', [
            'identifier' => $first->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        // The shared cookie now resolves `$second` (tab 2 logged in elsewhere)
        // while the session stamp still names `$first`.
        Auth::guard('web')->setUser($second);

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(session()->driver());
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        // Run the real production order: the hash guard must hand the request
        // to the takeover guard instead of claiming the password changed.
        $response = (new VerifySessionPasswordHash($this->app['auth']))->handle(
            $request,
            fn (Request $r) => (new DetectSessionTakeover)->handle($r, fn () => response('should-not-run')),
        );

        $this->assertSame(302, $response->status());
        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(DetectSessionTakeover::MESSAGE, session('error'));
        $this->assertNotSame(VerifySessionPasswordHash::MESSAGE, session('error'), 'A takeover must not be reported as a password change.');
        $this->assertNull(Auth::guard('web')->user());
    }

    public function test_password_change_after_stamped_login_still_ends_the_session(): void
    {
        $password = 'secret-password-123';
        $user = $this->createTenantUser($password);

        $this->post('/login', [
            'identifier' => $user->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');
        $this->assertSame((int) $user->row_id, (int) session('login_user_id'));

        // Admin reset / re-seed / legacy import: the account's hash changes while
        // the session still belongs to the same (stamped) user.
        $user->forceFill(['password' => Hash::make('brand-new-password')])->save();
        Auth::guard('web')->forgetUser(); // next request resolves the user from the DB

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(session()->driver());
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        $response = (new VerifySessionPasswordHash($this->app['auth']))->handle($request, fn () => response('should-not-run'));

        $this->assertSame(302, $response->status());
        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(VerifySessionPasswordHash::MESSAGE, session('error'));
        $this->assertNull(Auth::guard('web')->user());
    }

    public function test_detect_session_takeover_passes_through_for_the_same_user(): void
    {
        [$password, $first] = $this->twoTenantUsers();

        $this->post('/login', [
            'identifier' => $first->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(session()->driver());
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        $response = (new DetectSessionTakeover)->handle($request, fn () => response('ok', 200));

        $this->assertSame(200, $response->status());
        $this->assertSame((int) $first->row_id, (int) Auth::guard('web')->id());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function loginRequestFor(array $data): LoginRequest
    {
        $request = $this->app['request'];
        $request->setLaravelSession(session()->driver());
        $request->merge($data);

        $form = LoginRequest::createFromBase($request);
        $form->setContainer($this->app);
        $form->setLaravelSession(session()->driver());
        $form->setRedirector($this->app['redirect']);
        $form->setValidator(app('validator')->make($form->all(), (new LoginRequest)->rules()));
        $form->validateResolved();

        return $form;
    }

    /**
     * @return array{0: string, 1: User, 2: User}
     */
    private function twoTenantUsers(): array
    {
        $password = 'secret-password-123';
        $first = $this->createTenantUser($password);

        return [$password, $first, $this->secondTenantUser($first, $password)];
    }

    private function secondTenantUser(User $first, string $password): User
    {
        $second = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $first->tenant_id,
            'name' => 'Second Tab User',
            'email' => 'secondtab@example.test',
            'username' => 'second_tab_user',
            'password' => Hash::make($password),
            'status' => 'active',
        ]);
        TenantMembership::query()->create([
            'tenant_id' => $first->tenant_id,
            'user_id' => $second->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $second;
    }

    private function createTenantUser(string $password): User
    {
        $tenantDb = (string) config('database.connections.tenant.database');

        $shard = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'local',
            'name' => 'Local Shard',
            'driver' => (string) config('database.connections.tenant.driver', 'mysql'),
            'host' => (string) config('database.connections.tenant.host', '127.0.0.1'),
            'port' => (int) config('database.connections.tenant.port', 3306),
            'database_name' => $tenantDb,
            'credential_reference' => str_ends_with($tenantDb, '_test') ? 'test' : 'local',
            'placement_type' => 'shared',
            'status' => 'active',
        ]);

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'local',
            'name' => 'Local Tenant',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => ['domains' => ['localhost']],
        ]);
        $this->issueActiveLicenseFor($tenant);

        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $shard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->row_id,
            'name' => 'Single Device User',
            'email' => 'singledevice@example.test',
            'username' => 'singledevice_user',
            'password' => Hash::make($password),
            'status' => 'active',
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $tenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        Artisan::call('migrate:fresh', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/shard',
            '--force' => true,
        ]);
        Artisan::call('tenancy:sync-registry', ['--shard' => 'local']);

        config(['tenancy.local_tenant' => 'local']);

        return $user;
    }
}
