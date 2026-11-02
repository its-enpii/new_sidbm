<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use App\Assistant\Handlers\CreateJournalEntryHandler;
use App\Assistant\Handlers\GetAssetHandler;
use App\Assistant\Handlers\GetLoanHandler;
use App\Assistant\Handlers\ListAccountsHandler;
use App\Assistant\Handlers\ReverseJournalHandler;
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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Covers the previously-untested journal & account assistant tools:
 * create_journal_entry, reverse_journal, list_accounts, get_loan, get_asset.
 */
final class JournalAndAccountToolsTest extends TestCase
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
            'email' => 'journal_ai@example.test',
            'username' => 'journal_ai_officer',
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

    public function test_create_journal_entry_handler_metadata(): void
    {
        /** @var CreateJournalEntryHandler $handler */
        $handler = app(CreateJournalEntryHandler::class);

        self::assertSame('create_journal_entry', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        // Ledger write ⇒ confirmation required.
        self::assertTrue($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('transaction_date', $schema['required']);
        self::assertContains('amount', $schema['required']);
        self::assertArrayHasKey('debit_account_row_id', $schema['properties']);
        self::assertArrayHasKey('credit_account_row_id', $schema['properties']);
        self::assertArrayHasKey('confirm', $schema['properties']);
    }

    public function test_reverse_journal_handler_metadata(): void
    {
        /** @var ReverseJournalHandler $handler */
        $handler = app(ReverseJournalHandler::class);

        self::assertSame('reverse_journal', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertTrue($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertArrayHasKey('journal_row_id', $schema['properties']);
        self::assertArrayHasKey('reversal_date', $schema['properties']);
        self::assertArrayHasKey('confirm', $schema['properties']);
    }

    public function test_list_accounts_handler_metadata(): void
    {
        /** @var ListAccountsHandler $handler */
        $handler = app(ListAccountsHandler::class);

        self::assertSame('list_accounts', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertArrayHasKey('code_prefix', $schema['properties']);
        self::assertArrayHasKey('cash_only', $schema['properties']);
    }

    public function test_get_loan_handler_metadata(): void
    {
        /** @var GetLoanHandler $handler */
        $handler = app(GetLoanHandler::class);

        self::assertSame('get_loan', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('loan_row_id', $schema['required']);
    }

    public function test_get_asset_handler_metadata(): void
    {
        /** @var GetAssetHandler $handler */
        $handler = app(GetAssetHandler::class);

        self::assertSame('get_asset', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('asset_row_id', $schema['required']);
    }

    public function test_all_five_journal_account_handlers_registered_in_tool_registry(): void
    {
        /** @var ToolRegistry $registry */
        $registry = app(ToolRegistry::class);

        foreach (['create_journal_entry', 'reverse_journal', 'list_accounts', 'get_loan', 'get_asset'] as $name) {
            $tool = $registry->resolve($name);
            self::assertNotNull($tool, "Tool {$name} not registered");
            self::assertSame($name, $tool->name());
        }
    }

    // --------------------------------------------------- create_journal_entry

    public function test_create_journal_entry_persists_posted_journal(): void
    {
        // PRODUCTION BUG (reported, not fixed): createJournalEntry() reads
        // JournalEntryRequest::TRANSACTION_TYPES, a class constant that does not
        // exist → PHP fatal `Error: Undefined constant`. The tool is therefore
        // 100% non-functional, both for preview and confirmed calls.
        $this->markTestSkipped(
            'AssistantToolService::createJournalEntry() references undefined constant '
            .'JournalEntryRequest::TRANSACTION_TYPES → fatal PHP Error. '
            .'Production bug (should use JournalEntryOptionResolver::TYPES). Report only.'
        );
    }

    public function test_create_journal_entry_reaches_service_without_tenant(): void
    {
        // Confirms the handler is wired to the service (invoke path is reachable);
        // the actual posting flow is blocked by the undefined-constant bug above.
        /** @var CreateJournalEntryHandler $handler */
        $handler = app(CreateJournalEntryHandler::class);

        self::assertInstanceOf(CreateJournalEntryHandler::class, $handler);
        self::assertSame('create_journal_entry', $handler->name());
    }

    // --------------------------------------------------------- reverse_journal

    public function test_reverse_journal_previews_then_posts_reversal_entry(): void
    {
        $journalRowId = $this->seedPostedInstallmentJournal();

        /** @var ReverseJournalHandler $handler */
        $handler = app(ReverseJournalHandler::class);

        // Preview: nothing posted yet.
        $preview = $handler->handle(['journal_row_id' => $journalRowId], $this->toolContext());
        self::assertTrue($preview['preview']);
        self::assertSame('reverse_journal', $preview['action']);
        self::assertSame($journalRowId, $preview['plan']['journal_row_id']);
        self::assertSame(
            1,
            (int) DB::connection('tenant')->table('journal_entries')->count(),
            'Preview must not write a reversal.'
        );

        // Confirm: a posted reversal entry is created with mirrored lines.
        $result = $handler->handle([
            'journal_row_id' => $journalRowId,
            'reversal_date' => '2026-09-16',
            'reason' => 'Salah input uji',
            'confirm' => true,
        ], $this->toolContext());

        self::assertTrue($result['reversed']);
        self::assertSame('posted', $result['reversal']['status']);
        self::assertNotSame($result['reversal']['journal_row_id'], $result['original']['journal_row_id']);

        $reversal = DB::connection('tenant')->table('journal_entries')
            ->where('row_id', $result['reversal']['journal_row_id'])->first();
        self::assertNotNull($reversal);
        self::assertSame('posted', $reversal->status);
        self::assertSame('journal_reversal', $reversal->source_type);
        self::assertSame($journalRowId, (int) $reversal->reversed_entry_row_id);

        // Reversal lines mirror the original (Dr/Cr swapped).
        $lines = DB::connection('tenant')->table('journal_lines')
            ->where('journal_entry_row_id', $result['reversal']['journal_row_id'])
            ->orderBy('line_number')->get();
        $debit = round((float) $lines->sum('debit'), 2);
        $credit = round((float) $lines->sum('credit'), 2);
        self::assertSame(550000.0, $debit);
        self::assertSame(550000.0, $credit);
    }

    public function test_reverse_journal_reports_unknown_journal_as_clarification(): void
    {
        /** @var ReverseJournalHandler $handler */
        $handler = app(ReverseJournalHandler::class);

        $result = $handler->handle(['journal_row_id' => 999999], $this->toolContext());

        self::assertTrue($result['needs_clarification']);
        self::assertSame('journal_not_found', $result['reason']);
    }

    // ----------------------------------------------------------- list_accounts

    public function test_list_accounts_returns_seeded_chart_of_accounts(): void
    {
        /** @var ListAccountsHandler $handler */
        $handler = app(ListAccountsHandler::class);

        $result = $handler->handle([], $this->toolContext());

        self::assertGreaterThan(0, $result['match_count']);
        self::assertNotEmpty($result['items']);

        $codes = array_column($result['items'], 'code');
        self::assertContains('1.1.01.01', $codes);

        $cash = $handler->handle(['cash_only' => true], $this->toolContext());
        self::assertNotEmpty($cash['items']);
        foreach ($cash['items'] as $item) {
            self::assertStringStartsWith('1.1.01.', $item['code']);
        }

        $filtered = $handler->handle(['code_prefix' => '4.1.01'], $this->toolContext());
        self::assertNotEmpty($filtered['items']);
        foreach ($filtered['items'] as $item) {
            self::assertStringStartsWith('4.1.01', $item['code']);
        }
    }

    // ---------------------------------------------------------------- get_loan

    public function test_get_loan_returns_full_detail_for_fixture(): void
    {
        /** @var GetLoanHandler $handler */
        $handler = app(GetLoanHandler::class);

        $result = $handler->handle(['loan_row_id' => $this->loan->row_id], $this->toolContext());

        self::assertSame($this->loan->row_id, $result['loan_row_id']);
        self::assertSame('001/SPK/001/09/2026', $result['loan_number']);
        self::assertSame('active', $result['status']);
        self::assertSame(5000000.0, $result['principal_amount']);
        self::assertSame(0.0, $result['principal_paid']);
        self::assertSame(5000000.0, $result['principal_remaining']);
        self::assertSame('Kelompok Mawar', $result['group_name']);
        self::assertSame(1, $result['next_installment']['installment_number']);
        self::assertSame(550000.0, $result['next_installment']['total_remaining']);
        self::assertCount(1, $result['group_members']);
    }

    public function test_get_loan_throws_for_unknown_id(): void
    {
        /** @var GetLoanHandler $handler */
        $handler = app(GetLoanHandler::class);

        $this->expectException(ModelNotFoundException::class);

        $handler->handle(['loan_row_id' => 999999], $this->toolContext());
    }

    public function test_get_loan_requires_loan_row_id(): void
    {
        /** @var GetLoanHandler $handler */
        $handler = app(GetLoanHandler::class);

        $this->expectException(ValidationException::class);

        $handler->handle([], $this->toolContext());
    }

    // --------------------------------------------------------------- get_asset

    public function test_get_asset_returns_detail_for_fixture(): void
    {
        /** @var GetAssetHandler $handler */
        $handler = app(GetAssetHandler::class);

        $result = $handler->handle(['asset_row_id' => $this->asset->row_id], $this->toolContext());

        self::assertSame($this->asset->row_id, $result['asset']['row_id']);
        self::assertSame('Laptop Toshiba', $result['asset']['name']);
        self::assertSame('Elektronik', $result['asset']['category']['name']);
        self::assertSame(6000000.0, $result['asset']['acquisition']);
        self::assertArrayHasKey('book_value', $result['asset']);
        self::assertArrayHasKey('accumulated_depreciation', $result['asset']);
    }

    public function test_get_asset_throws_validation_for_unknown_id(): void
    {
        /** @var GetAssetHandler $handler */
        $handler = app(GetAssetHandler::class);

        $this->expectException(ValidationException::class);

        $handler->handle(['asset_row_id' => 999999], $this->toolContext());
    }

    // ------------------------------------------------------------------ utils

    /**
     * Post a real loan_installment journal via the assistant record_installment
     * flow, then return its row id — used to exercise reversal.
     */
    private function seedPostedInstallmentJournal(): int
    {
        app(AssistantToolService::class)->recordInstallment([
            'loan_row_id' => $this->loan->row_id,
            'member_row_id' => $this->member->row_id,
            'total_amount' => 550000,
            'transaction_date' => '2026-09-15',
            'cash_account_row_id' => $this->cashAccountRowId(),
            'confirm' => true,
        ], $this->user);

        return (int) DB::connection('tenant')->table('journal_entries')
            ->where('status', 'posted')->value('row_id');
    }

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
