<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Lending\Services\Reports\LoanCardService;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Membership\Models\Person;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class LoanCardMemberTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Loan $loan;

    private int $memberRowId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Kartu',
            'email' => 'loan-card@example.test',
            'username' => 'loan_card_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'Koperasi Maju Bersama',
            'short_name' => 'KMB',
            'address' => 'Jl. Raya No. 1, Kota Test',
            'phone' => '08123456789',
        ]);

        $village = OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Makmur',
            'type' => 'village',
            'is_active' => true,
            'leader_name' => 'BAMBANG TRI WAHYONO',
        ]);

        $group = Group::query()->create([
            'code' => 'KLP-001',
            'name' => 'Kelompok Tani Maju',
            'status' => 'active',
            'organization_unit_row_id' => $village->row_id,
            'address' => 'Dusun Krajan RT 02',
        ]);

        $this->memberRowId = $this->createMember($village->row_id, 'Budi Santoso', '081200000001');
        $secondMember = $this->createMember($village->row_id, 'Siti Aminah', '081200000002');

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        $this->loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $productId,
            'sequence_number' => 1,
            'loan_number' => 'PK-CARD-000001',
            'principal_amount' => 6000000,
            'interest_rate' => 1.5,
            'service_rate_total' => 18.0,
            'term_months' => 4,
            'installment_method' => 'flat',
            'principal_frequency' => 'monthly',
            'interest_frequency' => 'monthly',
            'disbursed_at' => '2026-02-25',
            'status' => 'active',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $this->loan->row_id,
            'group_row_id' => $group->row_id,
            'member_row_id' => null,
        ]);

        foreach ([[$this->memberRowId, 2000000], [$secondMember, 4000000]] as [$memberId, $amount]) {
            LoanBeneficiary::query()->create([
                'loan_row_id' => $this->loan->row_id,
                'member_row_id' => $memberId,
                'proposed_amount' => $amount,
                'verified_amount' => $amount,
                'allocated_amount' => $amount,
            ]);
        }

        foreach ([1, 2] as $number) {
            DB::connection('tenant')->table('loan_installments')->insert([
                'tenant_id' => $this->testTenant->row_id,
                'id' => $number,
                'loan_row_id' => $this->loan->row_id,
                'installment_number' => $number,
                'due_date' => '2026-03-'.str_pad((string) ($number * 10), 2, '0', STR_PAD_LEFT),
                'principal_due' => 1500000,
                'interest_due' => 270000,
                'principal_paid' => $number === 1 ? 1500000 : 0,
                'interest_paid' => $number === 1 ? 270000 : 0,
                'status' => $number === 1 ? 'paid' : 'pending',
                'paid_at' => $number === 1 ? '2026-03-10 09:00:00' : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_card_member_route_is_registered(): void
    {
        self::assertTrue(Route::has('lending.loans.card.member'));
        self::assertSame(
            url('/lending/loans/'.$this->loan->row_id.'/card/member/'.$this->memberRowId),
            route('lending.loans.card.member', ['loan' => $this->loan->row_id, 'member' => $this->memberRowId]),
        );
    }

    public function test_group_payload_contains_barcode_and_member_phone(): void
    {
        $payload = app(LoanCardService::class)->build($this->loan);

        self::assertNotEmpty($payload['barcode']);
        self::assertNotEmpty($payload['qr_code']);
        self::assertCount(2, $payload['members']);
        self::assertSame('081200000001', $payload['members'][0]['phone']);
    }

    public function test_group_payload_contains_village_leader_name_as_director(): void
    {
        $payload = app(LoanCardService::class)->build($this->loan);

        self::assertSame('BAMBANG TRI WAHYONO', $payload['identity']['leader_name']);
    }

    public function test_card_view_renders_director_leader_name_not_legal_name(): void
    {
        $payload = app(LoanCardService::class)->build($this->loan);
        $html = view('reports.pdf.loan_card', $payload)->render();

        self::assertStringContainsString('BAMBANG TRI WAHYONO', $html);
        self::assertStringNotContainsString('PIMPINAN', $html);
    }

    public function test_member_payload_prorates_realisation_by_allocation(): void
    {
        $payload = app(LoanCardService::class)->buildForMember($this->loan, $this->memberRowId);

        // (2.000.000 / 6.000.000) × 1.500.000 = 500.000
        self::assertSame(500000.0, $payload['member_rows'][0]['principal_paid']);
        self::assertSame(90000.0, $payload['member_rows'][0]['interest_paid']);
        self::assertSame(1500000.0, $payload['member']['principal_remaining_total']);
        self::assertSame('Budi Santoso', $payload['member']['name']);
    }

    public function test_member_view_renders_phone_and_barcode(): void
    {
        $payload = app(LoanCardService::class)->buildForMember($this->loan, $this->memberRowId);
        $html = view('reports.pdf.loan_card_member', $payload)->render();

        self::assertStringContainsString('081200000001', $html);
        self::assertStringContainsString('data:image/png;base64,'.$payload['barcode'], $html);
        self::assertStringContainsString('KARTU ANGSURAN ANGGOTA', $html);
        self::assertStringContainsString('500,000.00', $html);
    }

    public function test_card_member_endpoint_streams_pdf(): void
    {
        $this->actingAs($this->user)
            ->get('/lending/loans/'.$this->loan->row_id.'/card/member/'.$this->memberRowId)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    private function createMember(int $villageId, string $name, string $phone): int
    {
        $person = Person::query()->create([
            'public_id' => (string) Str::ulid(),
            'full_name' => $name,
            'gender' => 'm',
            'phone' => $phone,
        ]);

        $member = Member::query()->create([
            'public_id' => (string) Str::ulid(),
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => $villageId,
            'member_number' => 'AGT-'.Str::upper(Str::random(5)),
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);

        return (int) $member->row_id;
    }
}
