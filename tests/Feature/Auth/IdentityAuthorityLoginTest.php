<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

final class IdentityAuthorityLoginTest extends TestCase
{
    private const AUTHORITY_URL = 'https://identity.test';

    private const AUTHORITY_SECRET = 'identity-authority-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);

        DB::connection('platform')->disconnect();

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);

        config()->set('services.identity_authority.url', '');
        config()->set('services.identity_authority.secret', '');
        config()->set('services.identity_authority.timeout', 5);
    }

    public function test_authority_valid_credentials_log_in_even_with_unrelated_local_hash(): void
    {
        $user = $this->createUser(localPassword: Hash::make('local-only-unrelated-password'));
        $this->configureAuthority();

        Http::fake([
            '*' => Http::response($this->validPayload($user), 200),
        ]);

        $this->post('/login', [
            'identifier' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_authority_rejection_uses_the_generic_validation_error_and_keeps_guest(): void
    {
        $user = $this->createUser();
        $this->configureAuthority();

        Http::fake([
            '*' => Http::response(['valid' => false], 401),
        ]);

        $this->from('/login')
            ->post('/login', [
                'identifier' => $user->email,
                'password' => 'wrong-password',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'identifier' => 'Username atau Password Salah',
            ]);

        $this->assertGuest();
    }

    public function test_authority_timeout_falls_back_to_a_matching_local_hash(): void
    {
        $user = $this->createUser();
        $this->configureAuthority();

        Http::fake(function (): void {
            throw new ConnectionException('Connection timed out.');
        });

        $this->post('/login', [
            'identifier' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_authority_server_error_falls_back_to_a_matching_local_hash(): void
    {
        $user = $this->createUser();
        $this->configureAuthority();

        Http::fake([
            '*' => Http::response(['error' => 'unavailable'], 503),
        ]);

        $this->post('/login', [
            'identifier' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_authority_timeout_and_wrong_local_hash_is_rejected(): void
    {
        $user = $this->createUser(localPassword: Hash::make('different-local-password'));
        $this->configureAuthority();

        Http::fake(function (): void {
            throw new ConnectionException('Connection timed out.');
        });

        $this->from('/login')
            ->post('/login', [
                'identifier' => $user->email,
                'password' => 'secret-password',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'identifier' => 'Username atau Password Salah',
            ]);

        $this->assertGuest();
    }

    public function test_authority_server_error_and_wrong_local_hash_is_rejected(): void
    {
        $user = $this->createUser(localPassword: Hash::make('different-local-password'));
        $this->configureAuthority();

        Http::fake([
            '*' => Http::response(['error' => 'unavailable'], 500),
        ]);

        $this->from('/login')
            ->post('/login', [
                'identifier' => $user->email,
                'password' => 'secret-password',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'identifier' => 'Username atau Password Salah',
            ]);

        $this->assertGuest();
    }

    public function test_unconfigured_authority_uses_the_local_hash_without_calling_out(): void
    {
        $user = $this->createUser();
        Http::preventStrayRequests();

        $this->post('/login', [
            'identifier' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect('/dashboard');

        Http::assertNothingSent();
        $this->assertAuthenticatedAs($user);
    }

    public function test_unconfigured_authority_rejects_wrong_password_with_legacy_message(): void
    {
        $user = $this->createUser();
        Http::preventStrayRequests();

        $this->from('/login')
            ->post('/login', [
                'identifier' => $user->email,
                'password' => 'wrong-password',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'identifier' => 'Username atau Password Salah',
            ]);

        Http::assertNothingSent();
        $this->assertGuest();
    }

    public function test_unknown_identifier_is_rejected_with_legacy_message(): void
    {
        Http::preventStrayRequests();

        $this->from('/login')
            ->post('/login', [
                'identifier' => 'unknown@example.test',
                'password' => 'wrong-password',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'identifier' => 'Username atau Password Salah',
            ]);

        Http::assertNothingSent();
        $this->assertGuest();
    }

    public function test_authority_request_carries_the_expected_signature_headers(): void
    {
        $user = $this->createUser();
        $this->configureAuthority();

        Http::fake([
            '*' => Http::response(['valid' => false], 401),
        ]);

        $this->post('/login', [
            'identifier' => $user->email,
            'password' => 'secret-password',
        ]);

        Http::assertSent(function (ClientRequest $request): bool {
            $timestamp = $request->header('X-Orchestrator-Timestamp')[0] ?? null;
            $signature = $request->header('X-Orchestrator-Signature')[0] ?? null;
            $keyHash = hash('sha256', self::AUTHORITY_SECRET);

            if (! is_string($timestamp) || ! is_string($signature)) {
                return false;
            }

            $expected = hash_hmac('sha256', $timestamp.'.'.$request->body(), $keyHash);

            return $request->url() === self::AUTHORITY_URL.'/api/v1/identity/verify'
                && $request->hasHeader('X-Orchestrator-Key-Hash', $keyHash)
                && hash_equals($expected, $signature)
                && $request->hasHeader('Accept', 'application/json')
                && $request->hasHeader('Content-Type', 'application/json');
        });
    }

    public function test_password_is_never_written_to_the_log(): void
    {
        $user = $this->createUser();
        $password = 'secret-password';
        $this->configureAuthority();
        Log::spy();

        Http::fake([
            '*' => Http::response(['error' => 'unavailable'], 500),
        ]);

        $this->post('/login', [
            'identifier' => $user->email,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        Log::shouldHaveReceived('warning')
            ->with('identity authority unavailable, fallback local hash')
            ->once();

        Log::shouldNotHaveReceived('warning', function (mixed $message) use ($password): bool {
            return is_string($message) && str_contains($message, $password);
        });
    }

    private function configureAuthority(): void
    {
        config()->set('services.identity_authority.url', self::AUTHORITY_URL);
        config()->set('services.identity_authority.secret', self::AUTHORITY_SECRET);
    }

    /**
     * @return array{valid: true, user: array<string, string>, tenants: array<int, mixed>}
     */
    private function validPayload(User $user): array
    {
        return [
            'valid' => true,
            'user' => [
                'email' => (string) $user->email,
                'name' => (string) $user->name,
                'public_id' => (string) $user->public_id,
            ],
            'tenants' => [],
        ];
    }

    private function createUser(
        string $password = 'secret-password',
        ?string $localPassword = null,
    ): User {
        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Identity Authority User',
            'email' => Str::lower((string) Str::ulid()).'@example.test',
            'username' => 'user_'.Str::lower(Str::random(12)),
            'password' => $localPassword ?? $password,
            'status' => 'active',
        ]);
    }
}
