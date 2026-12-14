<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class IdentitySyncTest extends TestCase
{
    use IssuesTenantLicense;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->useInMemorySsoStore();
        config([
            'assistant.shared_secret' => 'identity-sync-secret',
            'services.holding_sso.secret' => 'holding-sso-secret',
            'services.identity_authority.url' => '',
            'services.identity_authority.secret' => '',
        ]);

        $this->prepareSqliteDatabase('platform');
        $this->prepareSqliteDatabase('tenant');
        $this->prepareSqliteDatabase('rag');

        Artisan::call('migrate', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);

        $this->tenant = $this->createTenant();
    }

    public function test_updated_identity_push_changes_the_same_local_user(): void
    {
        $publicId = (string) Str::ulid();
        $user = $this->createLocalUser($publicId);
        $usersBefore = User::query()->count();

        $this->postSigned('/api/v1/identity/sync', [
            'event' => 'identity.updated',
            'user' => [
                'public_id' => $publicId,
                'email' => 'pushed-email@example.test',
                'username' => 'pushed_username',
                'name' => 'Pushed User',
                'phone' => '081234567890',
                'status' => 'active',
            ],
        ])->assertOk()->assertJson(['accepted' => true, 'action' => 'updated']);

        $this->assertSame($usersBefore, User::query()->count());
        $updated = $user->fresh();
        $this->assertSame($user->row_id, $updated->row_id);
        $this->assertSame('pushed-email@example.test', $updated->email);
        $this->assertSame('pushed_username', $updated->username);
        $this->assertSame($publicId, $updated->identity_public_id);
    }

    public function test_password_push_stores_the_authority_hash_without_double_hashing(): void
    {
        $user = $this->createLocalUser();
        $publicId = (string) Str::ulid();
        $hash = Hash::make('authority-secret');

        $this->postSigned('/api/v1/identity/sync', [
            'event' => 'identity.password_reset',
            'user' => [
                'public_id' => $publicId,
                'email' => 'local-user@example.test',
                'password_hash' => $hash,
            ],
        ])->assertOk()->assertJson(['accepted' => true, 'action' => 'updated']);

        $updated = $user->fresh();
        $this->assertSame($user->row_id, $updated->row_id);
        $this->assertSame($hash, $updated->password);
        $this->assertTrue(Hash::check('authority-secret', (string) $updated->password));
    }

    public function test_push_without_public_id_returns_validation_error(): void
    {
        $usersBefore = User::query()->count();

        $this->postSigned('/api/v1/identity/sync', [
            'event' => 'identity.created',
            'user' => ['email' => 'missing-public-id@example.test'],
        ])->assertStatus(422);

        $this->assertSame($usersBefore, User::query()->count());
    }

    public function test_push_with_invalid_signature_returns_unauthorized(): void
    {
        $body = ['event' => 'identity.updated', 'user' => ['public_id' => (string) Str::ulid()]];

        $this->postJson('/api/v1/identity/sync', $body, $this->headers($body, 'wrong-signature'))
            ->assertStatus(401);
    }

    public function test_unknown_public_id_creates_a_user_with_payload_username(): void
    {
        $publicId = (string) Str::ulid();
        $usersBefore = User::query()->count();

        $this->postSigned('/api/v1/identity/sync', [
            'event' => 'identity.created',
            'user' => [
                'public_id' => $publicId,
                'email' => 'new-identity@example.test',
                'username' => 'new_identity_user',
                'name' => 'New Identity User',
                'phone' => '081234567892',
                'status' => 'active',
                'password_hash' => Hash::make('new-identity-password'),
            ],
        ])->assertOk()->assertJson(['accepted' => true, 'action' => 'created']);

        $this->assertSame($usersBefore + 1, User::query()->count());
        $created = User::query()->where('identity_public_id', $publicId)->firstOrFail();
        $this->assertSame('new_identity_user', $created->username);
        $this->assertTrue(Hash::check('new-identity-password', (string) $created->password));
    }

    public function test_unsupported_event_returns_validation_error(): void
    {
        $this->postSigned('/api/v1/identity/sync', [
            'event' => 'identity.deleted',
            'user' => ['public_id' => (string) Str::ulid()],
        ])->assertStatus(422);
    }

    public function test_sso_with_existing_identity_public_id_does_not_create_a_user(): void
    {
        $publicId = (string) Str::ulid();
        $user = $this->createLocalUser($publicId);
        $usersBefore = User::query()->count();

        $this->get('/auth/holding?token='.$this->storeToken(
            $this->signedPayload(['user' => ['public_id' => $publicId]]),
        ))->assertRedirect(route('dashboard'));

        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame($user->row_id, User::query()->where('identity_public_id', $publicId)->value('row_id'));
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_successful_authority_login_backfills_identity_public_id(): void
    {
        $user = $this->createLocalUser();
        $this->createMembership($user);
        $publicId = (string) Str::ulid();

        config([
            'services.identity_authority.url' => 'https://authority.example.test',
            'services.identity_authority.secret' => 'authority-secret',
        ]);
        Http::fake([
            'https://authority.example.test/api/v1/identity/verify' => Http::response([
                'valid' => true,
                'user' => ['public_id' => $publicId, 'email' => 'local-user@example.test'],
                'tenants' => [],
            ]),
        ]);

        $this->post('/login', [
            'identifier' => 'local-user@example.test',
            'password' => 'local-password',
        ])->assertRedirect('/dashboard');

        $this->assertSame($publicId, $user->fresh()->identity_public_id);
    }

    public function test_unavailable_authority_still_logs_in_with_local_password(): void
    {
        $user = $this->createLocalUser();
        $this->createMembership($user);

        config([
            'services.identity_authority.url' => 'https://authority.example.test',
            'services.identity_authority.secret' => 'authority-secret',
        ]);
        Http::fake(fn () => throw new ConnectionException('offline'));

        $this->post('/login', [
            'identifier' => 'local-user@example.test',
            'password' => 'local-password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertNull($user->fresh()->identity_public_id);
    }

    public function test_pull_snapshot_command_prints_authority_json(): void
    {
        $publicId = (string) Str::ulid();
        config([
            'services.identity_authority.url' => 'https://authority.example.test',
            'services.identity_authority.secret' => 'authority-secret',
        ]);
        Http::fake([
            'https://authority.example.test/api/v1/identity/snapshot/'.$publicId => Http::response([
                'public_id' => $publicId,
                'email' => 'snapshot@example.test',
            ]),
        ]);

        $this->assertSame(0, Artisan::call('identity:pull-snapshot', ['public_id' => $publicId]));
        $this->assertStringContainsString('"public_id": "'.$publicId.'"', Artisan::output());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postSigned(string $uri, array $body): TestResponse
    {
        return $this->postJson($uri, $body, $this->headers($body));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, string>
     */
    private function headers(array $body, ?string $signature = null): array
    {
        $raw = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->getTimestampMs();
        $keyHash = hash('sha256', (string) config('assistant.shared_secret'));

        return [
            'X-Orchestrator-Timestamp' => $timestamp,
            'X-Orchestrator-Signature' => $signature ?? hash_hmac('sha256', $timestamp.'.'.$raw, $keyHash),
            'X-Orchestrator-Key-Hash' => $keyHash,
            'Content-Type' => 'application/json',
        ];
    }

    private function createLocalUser(?string $identityPublicId = null): User
    {
        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'identity_public_id' => $identityPublicId,
            'name' => 'Local User',
            'email' => 'local-user@example.test',
            'username' => 'local_user',
            'phone' => '081234567891',
            'password' => 'local-password',
            'status' => 'active',
        ]);
    }

    private function createMembership(User $user): void
    {
        TenantMembership::query()->create([
            'tenant_id' => $this->tenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
    }

    private function createTenant(): Tenant
    {
        $shard = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'local',
            'name' => 'Local Shard',
            'driver' => (string) config('database.connections.tenant.driver', 'sqlite'),
            'host' => (string) config('database.connections.tenant.host', '127.0.0.1'),
            'port' => (int) config('database.connections.tenant.port', 3306),
            'database_name' => (string) config('database.connections.tenant.database'),
            'credential_reference' => 'test',
            'placement_type' => 'shared',
            'status' => 'active',
        ]);

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'local',
            'name' => 'Identity Tenant',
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

        Artisan::call('migrate:fresh', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/shard',
            '--force' => true,
        ]);
        Artisan::call('tenancy:sync-registry', ['--shard' => 'local']);

        return $tenant;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function signedPayload(array $overrides = []): array
    {
        $payload = [...$this->payload(), ...$overrides];
        $payload['signature'] = hash_hmac(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR),
            (string) config('services.holding_sso.secret'),
        );

        return $payload;
    }

    /**
     * @return array<string, int|string>
     */
    private function payload(): array
    {
        return [
            'tenant_application_id' => 17,
            'user_id' => 41,
            'email' => 'local-user@example.test',
            'name' => 'Local User',
            'role' => 'tenant_owner',
            'tenant_name' => 'Identity Tenant',
            'sub_tenant_code' => 'local',
            'exp' => now()->addSeconds(60)->timestamp,
        ];
    }

    private function storeToken(array $payload): string
    {
        $token = bin2hex(random_bytes(32));
        Cache::store('sso')->put('sso:'.hash('sha256', $token), $payload, now()->addSeconds(60));

        return $token;
    }

    private function prepareSqliteDatabase(string $connection): void
    {
        if (DB::connection($connection)->getDriverName() !== 'sqlite') {
            return;
        }

        DB::connection($connection)->disconnect();
        $database = (string) config("database.connections.{$connection}.database");

        if (is_file($database)) {
            unlink($database);
        }

        touch($database);
        RefreshDatabaseState::$migrated = false;
    }
}
