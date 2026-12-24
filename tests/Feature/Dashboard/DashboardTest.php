<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class DashboardTest extends TestCase
{
    use IssuesTenantLicense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_authenticated_member_can_view_empty_dashboard(): void
    {
        $user = $this->createTenantMember();

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('legacy_cards', 4)
                ->where('legacy_cards.0.label', 'Pemanfaat')
                ->where('legacy_cards.0.value', 0)
                ->where('legacy_cards.1.label', 'Proposal Pinjaman')
                ->where('legacy_cards.1.value', 0)
                ->where('legacy_cards.2.label', 'Jatuh Tempo')
                ->where('legacy_cards.2.value', 0)
                ->where('legacy_cards.3.label', 'Pinjaman Tidak Layak')
                ->where('legacy_cards.3.value', 0)
                ->where('legacy_cards.2.meta.1.value', null)
                ->where('legacy_cards.2.meta.1.format', 'text')
                ->where('legacy_cards.2.meta.1.tone', 'warning-soft')
                ->has('installment_today.breakdown', 6)
                ->where('installment_today.breakdown.0.key', 'spp_pokok')
                ->where('installment_today.breakdown.1.key', 'spp_jasa')
                ->has('installment_today.detail.rows', 3)
                ->where('installment_today.total', 0)
                ->where('installment_today.detail.rows.0.label', 'Angsuran')
                ->where('installment_today.detail.rows.1.label', 'Pencairan')
                ->where('installment_today.detail.rows.2.label', 'Total')
                ->where('installment_today.breakdown.0.amount', 0)
                ->where('installment_today.breakdown.1.amount', 0)
                ->where('installment_today.detail.rows.2.spp', 0)
                ->where('installment_today.detail.rows.2.uep', 0)
                ->where('installment_today.detail.rows.2.pl', 0)
                ->has('kpi_details')
                ->where('kpi_details.pemanfaat.kelompok.total', 0)
                ->has('kpi_details.pemanfaat.kelompok.rows', 0)
                ->where('kpi_details.pinjaman.proposal.total', 0)
                ->has('kpi_details.pinjaman.proposal.rows', 0)
                ->where('kpi_details.jatuh_tempo.hari_ini.total', 0)
                ->has('kpi_details.jatuh_tempo.hari_ini.rows', 0)
                ->where('tagihan_due_date', now()->toDateString())
                ->has('income_expense_trend', 12)
                ->where('recent_journals', [])
                ->where('counts.members', 0)
                ->where('counts.groups', 0)
                ->where('counts.active_loans', 0)
                ->missing('auth.user.password')
                ->missing('auth.user.remember_token')
                ->missing('pipeline')
                ->missing('pipeline_modal')
                ->missing('pipeline_modal_key')
                ->missing('cards')
                ->missing('upcoming_due'));
    }

    public function test_dashboard_contract_keeps_legacy_detail_envelopes_tenant_scoped(): void
    {
        $user = $this->createTenantMember();

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('legacy_cards', fn ($cards): bool => count($cards) === 4)
            ->where('installment_today.breakdown', fn ($breakdown): bool => collect($breakdown)->pluck('key')->all() === [
                'spp_pokok', 'spp_jasa', 'uep_pokok', 'uep_jasa', 'pl_pokok', 'pl_jasa',
            ])
            ->where('installment_today.detail.rows', fn ($rows): bool => collect($rows)->pluck('label')->all() === ['Angsuran', 'Pencairan', 'Total'])
            ->has('kpi_details.pemanfaat.kelompok.rows')
            ->has('kpi_details.pemanfaat.pemanfaat.rows')
            ->has('kpi_details.jatuh_tempo.tagihan.rows')
            ->where('installment_today.detail.rows.2.spp', 0)
            ->where('installment_today.detail.rows.2.uep', 0)
            ->where('installment_today.detail.rows.2.pl', 0)
            ->where('installment_today.breakdown', fn ($breakdown): bool => collect($breakdown)->every(fn ($row): bool => array_key_exists('amount', $row) && ! array_key_exists('value', $row)))
        );
    }

    public function test_dashboard_due_date_preview_is_returned_for_the_current_tenant(): void
    {
        $user = $this->createTenantMember();

        $this->actingAs($user)->get('/dashboard?due_date=2026-01-15')->assertInertia(fn ($page) => $page
            ->where('tagihan_due_date', '2026-01-15')
            ->where('kpi_details.jatuh_tempo.tagihan.total', 0)
            ->where('kpi_details.jatuh_tempo.tagihan.rows', []));
    }

    public function test_authenticated_user_without_membership_is_forbidden(): void
    {
        $this->createTenantMember();

        $stranger = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Stranger',
            'email' => 'stranger@example.test',
            'username' => 'stranger_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        $this->actingAs($stranger)->get('/dashboard')->assertForbidden();
    }

    private function createTenantMember(): User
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
            'name' => 'Dashboard User',
            'email' => 'dashboard@example.test',
            'username' => 'dashboard_user',
            'password' => 'password',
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
