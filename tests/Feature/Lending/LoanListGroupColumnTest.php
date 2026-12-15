<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupOfficer;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Http\Controllers\Lending\LoanController;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class LoanListGroupColumnTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => null,
            'name' => 'Chair Viewer',
            'username' => 'group_col_user',
            'email' => 'group-col@example.test',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationUnit::query()->create([
            'id' => 4100,
            'code' => 'V4100',
            'name' => 'Desa Sawah Tani',
            'type' => 'village',
            'is_active' => true,
        ]);

        $person = Person::query()->create([
            'national_identity_number' => '3273010203045100',
            'full_name' => 'Budi Santoso',
            'gender' => 'L',
        ]);

        $member = Member::query()->create([
            'organization_unit_row_id' => 4100,
            'person_row_id' => $person->row_id,
            'member_number' => 'ANG-4100',
            'status' => 'active',
            'registered_at' => '2026-01-01',
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-4100',
            'name' => 'Kelompok Sawah Tani',
            'status' => 'active',
            'organization_unit_row_id' => 4100,
        ]);

        GroupOfficer::query()->create([
            'group_row_id' => $this->group->row_id,
            'member_row_id' => $member->row_id,
            'position' => 'ketua',
            'started_at' => '2026-01-01',
        ]);

        $loan = Loan::query()->create([
            'legacy_source' => 'test',
            'loan_number' => '891/DS-TEST/XII/2026',
            'loan_product_row_id' => 1,
            'status' => 'draft',
            'principal_amount' => 5_000_000,
            'interest_rate' => 5,
            'term_months' => 10,
            'proposed_at' => '2026-12-01',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'member_row_id' => $member->row_id,
            'group_row_id' => $this->group->row_id,
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
    }

    public function test_loan_index_columns_have_dedicated_group_column(): void
    {
        $controller = app(LoanController::class);
        $method = new \ReflectionMethod($controller, 'columnsFor');
        $method->setAccessible(true);

        foreach (['proposal', 'verifikasi', 'waiting', 'aktif', 'lunas'] as $tab) {
            $columns = $method->invoke($controller, $tab);
            $keys = array_column($columns, 'key');

            $this->assertContains('group', $keys, "tab {$tab} kehilangan kolom Kelompok");
            $this->assertNotContains('loan_number', $keys, "tab {$tab} menampilkan nomor SPK sebagai ID Pinjaman");
            $this->assertNotContains('row_id', $keys, "tab {$tab} menampilkan ID Pinjaman sebagai kolom terpisah");
            $this->assertNotContains('group_name', $keys, "tab {$tab} menampilkan kolom kelompok terpisah");
            $index = array_search('group', $keys, true);
            $this->assertNotFalse($index, "tab {$tab} tidak memakai kolom gabungan Kelompok");
            $this->assertSame('Kelompok', $columns[$index]['label'], "tab {$tab} label kolom kelompok salah");
        }
    }

    public function test_loan_index_rows_expose_group_name_and_chair(): void
    {
        $response = $this->actingAs($this->user)->get('/lending/loans?tab=proposal');
        $response->assertOk();

        $page = $this->inertiaProps($response->getContent());
        $row = $page['loans']['data'][0] ?? null;

        $this->assertNotNull($row, 'daftar pinjaman kosong');
        $this->assertSame('Kelompok Sawah Tani', $row['group_name'], 'nama kelompok hilang dari rows');
        $this->assertSame('Budi Santoso', $row['leader_name'], 'ketua kelompok hilang dari rows');
    }

    /**
     * @return array<string, mixed>
     */
    private function inertiaProps(string $html): array
    {
        if (! preg_match('/data-page="([^"]+)"/', $html, $matches)) {
            $this->fail('halaman tidak memuat data-page Inertia');
        }

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true)['props'] ?? [];
    }
}
