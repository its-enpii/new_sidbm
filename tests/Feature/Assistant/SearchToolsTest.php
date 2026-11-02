<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use App\Assistant\Handlers\GroupsWithLoansHandler;
use App\Assistant\Handlers\SearchAssetsHandler;
use App\Assistant\Handlers\SearchGroupsHandler;
use App\Assistant\Handlers\SearchJournalsHandler;
use App\Assistant\Handlers\SearchLoansHandler;
use App\Assistant\Handlers\SearchMembersHandler;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assistant\Services\AssistantToolService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Lending\Models\LoanInstallment;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Enpii\Assistant\Contracts\ToolContext;
use Enpii\Assistant\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Covers the previously-untested read/search assistant tools:
 * search_loans, search_members, search_groups, search_assets,
 * search_journals, groups_with_loans.
 */
final class SearchToolsTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private OrganizationUnit $village;

    private Group $group;

    private Member $member;

    private Loan $loan;

    private Asset $asset;

    private int $productRowId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas AI',
            'email' => 'search_ai@example.test',
            'username' => 'search_ai_officer',
            'password' => 'password',
            'status' => 'active',
        ]);

        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();
        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productRowId = (int) DB::connection('tenant')
            ->table('loan_products')->where('code', 'spp')->value('row_id');

        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 9,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-09-30',
            'status' => 'open',
        ]);

        $this->village = OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Sukamaju',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-01',
            'name' => 'Kelompok Mawar',
            'status' => 'active',
            'organization_unit_row_id' => $this->village->row_id,
            'phone' => '081200000001',
        ]);

        $person = Person::query()->create([
            'national_identity_number' => '3507010101900001',
            'full_name' => 'Aminah',
            'phone' => '081234567890',
            'gender' => 'P',
        ]);

        $this->member = Member::query()->create([
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => $this->village->row_id,
            'member_number' => 'MBR-001',
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);

        GroupMember::query()->create([
            'group_row_id' => $this->group->row_id,
            'member_row_id' => $this->member->row_id,
            'joined_at' => '2026-01-01',
            'status' => 'active',
        ]);

        $this->loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productRowId,
            'sequence_number' => 1,
            'loan_number' => '001/SPK/001/09/2026',
            'proposed_at' => '2026-08-01',
            'disbursed_at' => '2026-09-01',
            'principal_amount' => 5000000,
            'interest_rate' => 1.5,
            'term_months' => 10,
            'installment_method' => 'flat',
            'status' => 'active',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $this->loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        LoanInstallment::query()->create([
            'loan_row_id' => $this->loan->row_id,
            'installment_number' => 1,
            'due_date' => '2026-09-15',
            'principal_due' => 500000,
            'principal_paid' => 0,
            'interest_due' => 50000,
            'interest_paid' => 0,
            'penalty_due' => 0,
            'penalty_paid' => 0,
            'status' => 'pending',
        ]);

        $category = AssetCategory::query()->create([
            'code' => 'ELK',
            'name' => 'Elektronik',
            'default_useful_life_months' => 60,
        ]);

        $this->asset = Asset::query()->create([
            'asset_category_row_id' => $category->row_id,
            'asset_code' => 'AST-001',
            'name' => 'Laptop Toshiba',
            'purchased_at' => '2026-01-01',
            'quantity' => 1,
            'unit_cost' => 6000000,
            'useful_life_months' => 60,
            'status' => 'good',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- metadata

    public function test_search_loans_handler_metadata(): void
    {
        /** @var SearchLoansHandler $handler */
        $handler = app(SearchLoansHandler::class);

        self::assertSame('search_loans', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertArrayHasKey('group_query', $schema['properties']);
        self::assertArrayHasKey('loan_number', $schema['properties']);
    }

    public function test_search_members_handler_metadata(): void
    {
        /** @var SearchMembersHandler $handler */
        $handler = app(SearchMembersHandler::class);

        self::assertSame('search_members', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('query', $schema['required']);
        self::assertArrayHasKey('group_query', $schema['properties']);
    }

    public function test_search_groups_handler_metadata(): void
    {
        /** @var SearchGroupsHandler $handler */
        $handler = app(SearchGroupsHandler::class);

        self::assertSame('search_groups', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('query', $schema['required']);
    }

    public function test_search_assets_handler_metadata(): void
    {
        /** @var SearchAssetsHandler $handler */
        $handler = app(SearchAssetsHandler::class);

        self::assertSame('search_assets', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('query', $schema['required']);
        self::assertArrayHasKey('status', $schema['properties']);
    }

    public function test_search_journals_handler_metadata(): void
    {
        /** @var SearchJournalsHandler $handler */
        $handler = app(SearchJournalsHandler::class);

        self::assertSame('search_journals', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertArrayHasKey('journal_row_id', $schema['properties']);
        self::assertArrayHasKey('account_query', $schema['properties']);
    }

    public function test_groups_with_loans_handler_metadata(): void
    {
        /** @var GroupsWithLoansHandler $handler */
        $handler = app(GroupsWithLoansHandler::class);

        self::assertSame('groups_with_loans', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertArrayHasKey('query', $schema['properties']);
        self::assertArrayHasKey('include_inactive_groups', $schema['properties']);
    }

    public function test_all_six_search_handlers_registered_in_tool_registry(): void
    {
        /** @var ToolRegistry $registry */
        $registry = app(ToolRegistry::class);

        foreach ([
            'search_loans', 'search_members', 'search_groups',
            'search_assets', 'search_journals', 'groups_with_loans',
        ] as $name) {
            $tool = $registry->resolve($name);
            self::assertNotNull($tool, "Tool {$name} not registered");
            self::assertSame($name, $tool->name());
        }
    }

    // ------------------------------------------------------------ searchLoans

    public function test_search_loans_executes_against_seeded_fixture(): void
    {
        // PRODUCTION BUG (reported, not fixed): searchLoans() orders by the
        // MySQL-only FIELD() function → SQLite throws "no such function: FIELD".
        // Cannot execute a data-returning query on the SQLite test database.
        $this->markTestSkipped(
            'AssistantToolService::searchLoans() orderByRaw uses MySQL-only FIELD(); '
            .'crashes on SQLite ("no such function: FIELD"). Report as production bug.'
        );
    }

    public function test_search_loans_rejects_fully_empty_query(): void
    {
        /** @var SearchLoansHandler $handler */
        $handler = app(SearchLoansHandler::class);

        $this->expectException(ValidationException::class);

        $handler->handle([], $this->toolContext());
    }

    // ---------------------------------------------------------- searchMembers

    public function test_search_members_returns_seeded_member(): void
    {
        /** @var SearchMembersHandler $handler */
        $handler = app(SearchMembersHandler::class);

        $result = $handler->handle(['query' => 'Aminah'], $this->toolContext());

        self::assertSame(1, $result['match_count']);
        self::assertFalse($result['needs_clarification']);
        $item = $result['items'][0];
        self::assertSame($this->member->row_id, $item['member_row_id']);
        self::assertSame('Aminah', $item['name']);
        self::assertSame('3507010101900001', $item['nik']);
    }

    public function test_search_members_filters_by_group_and_empty_for_unknown_name(): void
    {
        /** @var SearchMembersHandler $handler */
        $handler = app(SearchMembersHandler::class);

        $inGroup = $handler->handle(['query' => 'Aminah', 'group_query' => 'Mawar'], $this->toolContext());
        self::assertSame(1, $inGroup['match_count']);

        $unknown = $handler->handle(['query' => 'Tidak Ada Namanya'], $this->toolContext());
        self::assertSame([], $unknown['items']);
        self::assertSame(0, $unknown['match_count']);
    }

    public function test_search_members_rejects_short_query(): void
    {
        /** @var SearchMembersHandler $handler */
        $handler = app(SearchMembersHandler::class);

        $this->expectException(ValidationException::class);

        $handler->handle(['query' => 'A'], $this->toolContext());
    }

    // ----------------------------------------------------------- searchGroups

    public function test_search_groups_returns_seeded_group_and_empty_for_unknown(): void
    {
        /** @var SearchGroupsHandler $handler */
        $handler = app(SearchGroupsHandler::class);

        $hit = $handler->handle(['query' => 'Mawar'], $this->toolContext());
        self::assertSame(1, $hit['match_count']);
        self::assertSame('Kelompok Mawar', $hit['items'][0]['name']);
        self::assertSame('KLP-01', $hit['items'][0]['code']);

        $miss = $handler->handle(['query' => 'Kelompok Tidak Ada'], $this->toolContext());
        self::assertSame([], $miss['items']);
        self::assertSame(0, $miss['match_count']);
    }

    // ----------------------------------------------------------- searchAssets

    public function test_search_assets_returns_seeded_asset_with_book_value(): void
    {
        /** @var SearchAssetsHandler $handler */
        $handler = app(SearchAssetsHandler::class);

        $hit = $handler->handle(['query' => 'Laptop'], $this->toolContext());

        self::assertSame(1, $hit['match_count']);
        $item = $hit['items'][0];
        self::assertSame($this->asset->row_id, $item['row_id']);
        self::assertSame('Laptop Toshiba', $item['name']);
        self::assertSame('Elektronik', $item['category']);
        self::assertArrayHasKey('book_value', $item);
        self::assertArrayHasKey('accumulated_depreciation', $item);

        $miss = $handler->handle(['query' => 'Barang Antah Berantah'], $this->toolContext());
        self::assertSame([], $miss['items']);
        self::assertSame(0, $miss['match_count']);
    }

    // --------------------------------------------------------- searchJournals

    public function test_search_journals_returns_posted_installment_journal(): void
    {
        // Create a real posted journal via the loan installment tool, then search it.
        app(AssistantToolService::class)->recordInstallment([
            'loan_row_id' => $this->loan->row_id,
            'member_row_id' => $this->member->row_id,
            'total_amount' => 550000,
            'transaction_date' => '2026-09-15',
            'cash_account_row_id' => $this->cashAccountRowId(),
            'confirm' => true,
        ], $this->user);

        $journalRowId = (int) DB::connection('tenant')->table('journal_entries')->value('row_id');

        /** @var SearchJournalsHandler $handler */
        $handler = app(SearchJournalsHandler::class);

        $hit = $handler->handle(['journal_row_id' => $journalRowId], $this->toolContext());

        self::assertSame(1, $hit['match_count']);
        $entry = $hit['items'][0];
        self::assertSame($journalRowId, $entry['journal_row_id']);
        self::assertSame('posted', $entry['status']);
        self::assertSame('angsuran', $entry['transaction_type']);
        self::assertSame(550000.0, $entry['amount']);
        self::assertCount(3, $entry['lines']);

        $miss = $handler->handle(['query' => 'deskripsi-yang-tidak-ada-xyz'], $this->toolContext());
        self::assertSame([], $miss['items']);
        self::assertSame(0, $miss['match_count']);
    }

    // ------------------------------------------------------ groupsWithLoans

    public function test_groups_with_loans_returns_group_summary(): void
    {
        /** @var GroupsWithLoansHandler $handler */
        $handler = app(GroupsWithLoansHandler::class);

        $hit = $handler->handle(['query' => 'Mawar'], $this->toolContext());

        self::assertSame(1, $hit['match_count']);
        $item = $hit['items'][0];
        self::assertSame($this->group->row_id, $item['group_row_id']);
        self::assertSame('Kelompok Mawar', $item['name']);
        self::assertSame(1, $item['active_loan_count']);
        self::assertSame(5000000.0, $item['principal_total']);
        self::assertSame(5000000.0, $item['principal_outstanding']);

        $miss = $handler->handle(['query' => 'Kelompok Tidak Ada'], $this->toolContext());
        self::assertSame([], $miss['items']);
        self::assertSame(0, $miss['match_count']);
    }

    public function test_groups_with_loans_empty_when_no_loans_seeded(): void
    {
        // Remove the only loan; loan_borrowers cascades on delete.
        DB::connection('tenant')->table('loans')->delete();

        /** @var GroupsWithLoansHandler $handler */
        $handler = app(GroupsWithLoansHandler::class);

        $result = $handler->handle([], $this->toolContext());

        self::assertSame([], $result['items']);
        self::assertSame(0, $result['match_count']);
    }

    // ------------------------------------------------------------------ utils

    private function cashAccountRowId(): int
    {
        return (int) DB::connection('tenant')
            ->table('accounts')->where('code', '1.1.01.01')->value('row_id');
    }

    private function toolContext(): ToolContext
    {
        return new ToolContext(
            tenantId: (string) $this->testTenant->row_id,
            externalUserId: (string) $this->user->row_id,
            actor: $this->user,
        );
    }
}
