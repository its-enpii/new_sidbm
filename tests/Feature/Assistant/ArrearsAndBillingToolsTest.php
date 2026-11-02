<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use App\Assistant\Handlers\ListDueBillingHandler;
use App\Assistant\Handlers\RecordInstallmentHandler;
use App\Assistant\Handlers\SendBillingNoticesHandler;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Assistant\Services\AssistantToolService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Covers the 3 previously-untested arrears/billing assistant tools:
 * list_due_billing, record_installment, send_billing_notices.
 *
 * WA safety: each WhatsApp-facing test pins the gateway state EXPLICITLY
 * (config()->set() for WA_GATEWAY_BASE / WA_GATEWAY_API_KEY, tenant setting for
 * whatsapp.is_enabled) so the result never depends on the developer's .env, and
 * Http::fake() is installed so no real WhatsApp/external request can ever leave
 * the process.
 */
final class ArrearsAndBillingToolsTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private OrganizationUnit $village;

    private Group $group;

    private Member $member;

    private Loan $loan;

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
            'email' => 'arrears_ai@example.test',
            'username' => 'arrears_ai_officer',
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
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- metadata

    public function test_list_due_billing_handler_metadata(): void
    {
        /** @var ListDueBillingHandler $handler */
        $handler = app(ListDueBillingHandler::class);

        self::assertSame('list_due_billing', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        self::assertFalse($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertArrayHasKey('due_date', $schema['properties']);
    }

    public function test_record_installment_handler_metadata(): void
    {
        /** @var RecordInstallmentHandler $handler */
        $handler = app(RecordInstallmentHandler::class);

        self::assertSame('record_installment', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        // Write tool: preview + confirm gate.
        self::assertTrue($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('total_amount', $schema['required']);
        self::assertArrayHasKey('loan_row_id', $schema['properties']);
        self::assertArrayHasKey('confirm', $schema['properties']);
    }

    public function test_send_billing_notices_handler_metadata(): void
    {
        /** @var SendBillingNoticesHandler $handler */
        $handler = app(SendBillingNoticesHandler::class);

        self::assertSame('send_billing_notices', $handler->name());
        self::assertNotSame('', trim($handler->description()));
        // External (WhatsApp) side effect ⇒ confirmation required.
        self::assertTrue($handler->requiresConfirmation());

        $schema = $handler->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('due_date', $schema['required']);
        self::assertContains('installment_row_ids', $schema['required']);
        self::assertSame('array', $schema['properties']['installment_row_ids']['type']);
    }

    public function test_all_three_arrears_handlers_registered_in_tool_registry(): void
    {
        /** @var ToolRegistry $registry */
        $registry = app(ToolRegistry::class);

        foreach (['list_due_billing', 'record_installment', 'send_billing_notices'] as $name) {
            $tool = $registry->resolve($name);
            self::assertNotNull($tool, "Tool {$name} not registered");
            self::assertSame($name, $tool->name());
        }
    }

    // ------------------------------------------------------- list_due_billing

    public function test_list_due_billing_returns_due_installments_for_date(): void
    {
        // Eloquent's `date` cast stores 'Y-m-d 00:00:00'; the dueOn() query uses a
        // plain `where('due_date', $date)` equality which only matches a bare date
        // string on SQLite. Insert through the query builder to keep the raw date.
        $installmentRowId = $this->insertRawInstallment('2026-09-15');

        /** @var ListDueBillingHandler $handler */
        $handler = app(ListDueBillingHandler::class);

        $result = $handler->handle(
            ['due_date' => '2026-09-15'],
            $this->toolContext(),
        );

        self::assertArrayHasKey('due_date', $result);
        self::assertArrayHasKey('items', $result);
        self::assertSame('2026-09-15', $result['due_date']);
        self::assertCount(1, $result['items']);

        $item = $result['items'][0];
        self::assertSame($installmentRowId, $item['installment_row_id']);
        self::assertSame($this->loan->row_id, $item['loan_row_id']);
        self::assertSame('Kelompok Mawar', $item['borrower']);
        self::assertSame(550000.0, $item['amount']);
        self::assertSame('6281200000001', $item['phone']); // normalized group phone
        self::assertTrue($item['can_send']);
    }

    public function test_list_due_billing_returns_empty_when_no_due_date_matches(): void
    {
        /** @var ListDueBillingHandler $handler */
        $handler = app(ListDueBillingHandler::class);

        $result = $handler->handle(['due_date' => '2030-01-01'], $this->toolContext());

        self::assertSame('2030-01-01', $result['due_date']);
        self::assertSame([], $result['items']);
    }

    // ---------------------------------------------------- record_installment

    public function test_record_installment_preview_does_not_post_any_journal(): void
    {
        $this->insertRawInstallment('2026-09-15');

        /** @var RecordInstallmentHandler $handler */
        $handler = app(RecordInstallmentHandler::class);

        $result = $handler->handle([
            'loan_row_id' => $this->loan->row_id,
            'member_row_id' => $this->member->row_id,
            'total_amount' => 550000,
            'transaction_date' => '2026-09-15',
        ], $this->toolContext());

        self::assertTrue($result['preview']);
        self::assertTrue($result['needs_confirmation']);
        self::assertSame('record_installment', $result['action']);
        self::assertSame(550000.0, $result['plan']['total']);
        self::assertSame(500000.0, $result['plan']['principal_amount']);
        self::assertSame(50000.0, $result['plan']['interest_amount']);

        self::assertSame(0, (int) DB::connection('tenant')->table('journal_entries')->count());
    }

    public function test_record_installment_confirmed_posts_journal_with_real_data_effect(): void
    {
        $this->insertRawInstallment('2026-09-15');
        $cashAccountRowId = $this->cashAccountRowId();

        /** @var RecordInstallmentHandler $handler */
        $handler = app(RecordInstallmentHandler::class);

        $result = $handler->handle([
            'loan_row_id' => $this->loan->row_id,
            'member_row_id' => $this->member->row_id,
            'total_amount' => 550000,
            'transaction_date' => '2026-09-15',
            'cash_account_row_id' => $cashAccountRowId,
            'confirm' => true,
        ], $this->toolContext());

        // The tool returns the serialized, posted journal entry.
        self::assertSame('posted', $result['status']);
        self::assertSame('angsuran', $result['transaction_type']);
        self::assertSame(1, $result['resolved']['installment_number']);
        self::assertSame(500000.0, $result['resolved']['principal_amount']);
        self::assertSame(50000.0, $result['resolved']['interest_amount']);

        // Real data effect: a posted loan_installment journal exists in the tenant DB.
        $journal = DB::connection('tenant')->table('journal_entries')
            ->where('row_id', $result['journal_row_id'])->first();
        self::assertNotNull($journal);
        self::assertSame('posted', $journal->status);
        self::assertSame('loan_installment', $journal->source_type);
        self::assertSame($this->loan->row_id, (int) $journal->source_row_id);

        $lines = DB::connection('tenant')->table('journal_lines')
            ->where('journal_entry_row_id', $result['journal_row_id'])
            ->orderBy('line_number')->get();
        self::assertCount(3, $lines);
        self::assertSame(550000.0, (float) $lines[0]->debit); // kas
        self::assertSame(500000.0, (float) $lines[1]->credit); // pokok
        self::assertSame(50000.0, (float) $lines[2]->credit); // jasa
    }

    public function test_record_installment_resolves_loan_from_group_query(): void
    {
        // PRODUCTION BUG (reported, not fixed here): resolving a loan by
        // group_query goes through AssistantToolService::searchLoans(), which
        // orders by the MySQL-only FIELD() function. The SQLite test/shard
        // driver throws "no such function: FIELD", so this resolution path
        // cannot be exercised on the test database.
        $this->markTestSkipped(
            'AssistantToolService::searchLoans() uses MySQL-only FIELD() in orderByRaw; '
            .'crashes on SQLite ("no such function: FIELD"). Production portability bug — '
            .'see report. record_installment by explicit loan_row_id is covered instead.'
        );
    }

    // -------------------------------------------------- send_billing_notices

    public function test_send_billing_notices_preview_is_safe_and_calls_nothing(): void
    {
        Http::fake();
        $installmentRowId = $this->insertRawInstallment('2026-09-15');

        /** @var SendBillingNoticesHandler $handler */
        $handler = app(SendBillingNoticesHandler::class);

        $result = $handler->handle([
            'due_date' => '2026-09-15',
            'installment_row_ids' => [$installmentRowId],
        ], $this->toolContext());

        self::assertTrue($result['preview']);
        self::assertTrue($result['needs_confirmation']);
        self::assertSame('send_billing_notices', $result['action']);
        self::assertSame(1, $result['plan']['count']);
        self::assertSame([$installmentRowId], $result['plan']['installment_row_ids']);

        Http::assertNothingSent();
    }

    /**
     * Confirmed send with the gateway explicitly UNCONFIGURED (env-independent).
     */
    public function test_send_billing_notices_confirmed_unconfigured_gateway_never_hits_network(): void
    {
        $this->assertConfirmedSendNeverLeavesTheProcessAndFailsSafely('');
    }

    /**
     * Confirmed send with the gateway CONFIGURED (base URL + API key set) but
     * not activated in tenant settings — the very state that used to flip this
     * test when the real .env gained WA_GATEWAY_* credentials. Still a no-op
     * against the network: the gateway bails out before any HTTP call.
     */
    public function test_send_billing_notices_confirmed_gateway_configured_but_disabled_never_hits_network(): void
    {
        $this->assertConfirmedSendNeverLeavesTheProcessAndFailsSafely('https://wa-gateway.invalid');
    }

    /**
     * Contract for a confirmed send_billing_notices call:
     *  1. Http is faked and NOTHING is ever sent (no token validation, no send).
     *  2. The recipient is resolved + normalized (group phone -> 62...).
     *  3. The send fails safely: success=false, sent=0, failed=1.
     *  4. The message explains WHY the gateway could not deliver, without
     *     relying on one exact (and changeable) sentence.
     */
    private function assertConfirmedSendNeverLeavesTheProcessAndFailsSafely(string $gatewayBase): void
    {
        // Pin the gateway configuration in-process; never inherit it from .env.
        // An empty base URL exercises the "not configured" branch, a non-empty
        // one the "configured but not activated" branch. Neither reaches HTTP.
        config()->set('services.wa_gateway.base_url', $gatewayBase);
        config()->set('services.wa_gateway.api_key', $gatewayBase === '' ? '' : 'test-api-key');

        // Fail loudly if anything ever tries to reach the real network.
        Http::preventStrayRequests();
        Http::fake();

        $installmentRowId = $this->insertRawInstallment('2026-09-15');

        /** @var SendBillingNoticesHandler $handler */
        $handler = app(SendBillingNoticesHandler::class);

        $result = $handler->handle([
            'due_date' => '2026-09-15',
            'installment_row_ids' => [$installmentRowId],
            'confirm' => true,
        ], $this->toolContext());

        self::assertArrayHasKey('sent', $result);
        self::assertArrayHasKey('failed', $result);
        self::assertArrayHasKey('skipped', $result);
        self::assertCount(1, $result['results']);

        $outcome = $result['results'][0];
        self::assertSame($installmentRowId, $outcome['installment_row_id']);
        self::assertSame('6281200000001', $outcome['phone']); // group phone resolved + normalized
        self::assertFalse($outcome['success']);
        self::assertSame(0, $result['sent']);
        self::assertSame(1, $result['failed']);
        self::assertSame(0, $result['skipped']);

        // Failure cause is reported in a stable way: non-empty and clearly about
        // the WhatsApp gateway not being ready — not one exact sentence.
        $message = (string) $outcome['message'];
        self::assertNotSame('', trim($message));
        self::assertMatchesRegularExpression(
            '/(?:WA_GATEWAY|gateway|belum (?:diaktifkan|dikonfigurasi|diisi))/i',
            $message,
            'Failure message must explain that the WhatsApp gateway is not ready.'
        );
        self::assertStringNotContainsStringIgnoringCase('exception', $message);

        Http::assertNothingSent();
    }

    public function test_send_billing_notices_rejects_empty_installment_ids(): void
    {
        /** @var SendBillingNoticesHandler $handler */
        $handler = app(SendBillingNoticesHandler::class);

        $this->expectException(ValidationException::class);

        $handler->handle([
            'due_date' => '2026-09-15',
            'installment_row_ids' => [],
        ], $this->toolContext());
    }

    // ------------------------------------------------------------------ utils

    /**
     * Insert a loan_installment via the query builder so `due_date` is stored as
     * a bare 'Y-m-d' string (matching the assistant's dueOn() equality lookup on SQLite).
     */
    private function insertRawInstallment(string $dueDate): int
    {
        $tenantId = (int) $this->testTenant->row_id;

        return (int) DB::connection('tenant')->table('loan_installments')->insertGetId([
            'tenant_id' => $tenantId,
            'id' => 1,
            'loan_row_id' => $this->loan->row_id,
            'installment_number' => 1,
            'due_date' => $dueDate,
            'principal_due' => 500000,
            'principal_paid' => 0,
            'interest_due' => 50000,
            'interest_paid' => 0,
            'penalty_due' => 0,
            'penalty_paid' => 0,
            'status' => 'pending',
            'component' => 'combined',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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
