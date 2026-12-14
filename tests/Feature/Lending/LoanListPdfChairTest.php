<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Services\LoanService;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupOfficer;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class LoanListPdfChairTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Group $group;

    private Member $chair;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas PDF',
            'email' => 'pdf@example.test',
            'username' => 'pdf_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa PDF',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-PDF',
            'name' => 'Kelompok PDF',
            'status' => 'active',
            'organization_unit_row_id' => 1,
        ]);

        $beneficiary = $this->createMember('Dewi Pemanfaat', '3273010203040002', 'ANG-PDF');
        $this->chair = $this->createMember('Budi Ketua', '3273010203040001', 'KET-PDF');
        $secretary = $this->createMember('Siti Sekretaris', '3273010203040004', 'SEK-PDF');
        $treasurer = $this->createMember('Andi Bendahara', '3273010203040005', 'BEN-PDF');
        $this->group->officers()->create([
            'member_row_id' => $this->chair->row_id,
            'position' => 'ketua',
            'started_at' => '2026-01-01',
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        app(LoanService::class)->createProposal([
            'loan_product_id' => $this->productId,
            'group_id' => $this->group->row_id,
            'proposed_at' => '2026-07-20',
            'principal_amount' => 6000000,
            'service_rate_total' => 9.0,
            'term_months' => 6,
            'installment_method' => 'flat',
            'principal_frequency' => 'monthly',
            'interest_frequency' => 'monthly',
            'chair_id' => $this->chair->row_id,
            'secretary_id' => $secretary->row_id,
            'treasurer_id' => $treasurer->row_id,
            'beneficiary_ids' => [$beneficiary->row_id],
        ], (int) $this->user->row_id);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_loan_list_pdf_shows_group_chair_from_officers(): void
    {
        $response = $this->actingAs($this->user)->get('/lending/loans/pdf?tab=proposal');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));

        $text = (string) preg_replace('/\s+/', ' ', (new Parser)->parseContent((string) $response->getContent())->getText());
        self::assertStringContainsString('Ketua: Budi Ketua', $text);
    }

    public function test_loan_list_pdf_omits_chair_when_group_has_no_officer(): void
    {
        GroupOfficer::query()->where('group_row_id', $this->group->row_id)->delete();

        $response = $this->actingAs($this->user)->get('/lending/loans/pdf?tab=proposal');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));

        $text = (string) preg_replace('/\s+/', ' ', (new Parser)->parseContent((string) $response->getContent())->getText());
        self::assertStringNotContainsString('Ketua:', $text);
    }

    private function createMember(string $name, string $nik, string $memberNumber): Member
    {
        $person = Person::query()->create([
            'national_identity_number' => $nik,
            'full_name' => $name,
            'gender' => 'L',
        ]);

        return Member::query()->create([
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => 1,
            'member_number' => $memberNumber,
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);
    }
}
