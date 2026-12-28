<?php

declare(strict_types=1);

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\License;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanInstallment;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\MemberAddress;
use App\Domain\Membership\Models\Person;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use App\Tenancy\Services\TenantWorkbench;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$fixture = $root.'/storage/framework/testing/enstudio-fixture';
$port = getenv('ENSTUDIO_FIXTURE_PORT') ?: '47391';

try {
    if (! is_dir($fixture) && ! mkdir($fixture, 0777, true) && ! is_dir($fixture)) {
        throw new RuntimeException("Unable to create {$fixture}");
    }

    $platform = $fixture.'/platform.sqlite';
    $rag = $fixture.'/rag.sqlite';
    $tenant = $fixture.'/tenant.sqlite';

    foreach ([$platform, $rag, $tenant] as $database) {
        foreach ([$database, $database.'-wal', $database.'-shm', $database.'-journal'] as $stale) {
            if (file_exists($stale) && ! unlink($stale)) {
                throw new RuntimeException("Unable to remove {$stale}");
            }
        }
        if (! file_exists($database)) {
            touch($database);
        }
    }

    $environment = [
        'APP_ENV' => 'local',
        'APP_DEBUG' => 'true',
        'APP_URL' => "http://127.0.0.1:{$port}",
        'APP_KEY' => 'base64:eZlIBcyZatOUgPCVJxfTGWf/uQioFmDQ906ttBjQu8Y=',
        'APP_LOCALE' => 'id',
        'APP_TIMEZONE' => 'Asia/Jakarta',
        'DB_CONNECTION' => 'platform',
        'DB_DATABASE' => $platform,
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'cookie',
        'QUEUE_CONNECTION' => 'sync',
        'PLATFORM_DB_DRIVER' => 'sqlite',
        'PLATFORM_DB_DATABASE' => $platform,
        'TENANT_DB_DRIVER' => 'sqlite',
        'TENANT_DB_DATABASE' => $tenant,
        'RAG_DB_CONNECTION' => 'sqlite',
        'RAG_DB_DATABASE' => $rag,
    ];

    foreach ($environment as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    require $root.'/vendor/autoload.php';

    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();

    $run = static function (string $command, array $arguments = []): void {
        $exit = Artisan::call($command, $arguments);
        if ($exit !== 0) {
            fwrite(STDERR, Artisan::output());

            throw new RuntimeException("{$command} failed with exit code {$exit}");
        }
    };

    $run('migrate', [
        '--database' => 'rag',
        '--path' => 'vendor/enpii/assistant/database/migrations',
        '--force' => true,
    ]);

    $run('migrate:fresh', [
        '--database' => 'platform',
        '--path' => 'database/migrations/platform',
        '--force' => true,
    ]);

    $shard = DatabaseShard::query()->create([
        'public_id' => (string) Str::ulid(),
        'code' => 'local',
        'name' => 'Local Development Shard',
        'driver' => 'sqlite',
        'host' => '127.0.0.1',
        'port' => 3306,
        'database_name' => $tenant,
        'credential_reference' => 'local',
        'placement_type' => 'shared',
        'status' => 'active',
    ]);

    $tenantModel = Tenant::query()->create([
        'public_id' => (string) Str::ulid(),
        'code' => 'local',
        'name' => 'Local Development Tenant',
        'status' => 'active',
        'timezone' => 'Asia/Jakarta',
        'metadata' => ['domains' => ['127.0.0.1', 'localhost']],
    ]);

    (new License)->setConnection('platform')->newQuery()->create([
        'tenant_id' => $tenantModel->row_id,
        'secret_hash' => hash('sha256', random_bytes(32)),
        'is_active' => true,
        'expires_at' => now()->addYear(),
    ]);

    TenantPlacement::query()->create([
        'tenant_id' => $tenantModel->row_id,
        'shard_id' => $shard->row_id,
        'status' => 'active',
        'placed_at' => now(),
    ]);

    $run('tenancy:migrate-shards', ['--shard' => 'local', '--force' => true]);
    $run('tenancy:sync-registry', ['--shard' => 'local', '--tenant' => 'local']);
    $run('sidbm:provision-dev-user', [
        '--username' => 'dev',
        '--email' => 'dev@example.test',
        '--password' => 'password',
        '--tenant' => 'local',
    ]);

    app(TenantWorkbench::class)->run($tenantModel, static function (): void {
        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();
        $spp = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');
        $person = Person::query()->firstOrCreate(['national_identity_number' => '3273010101010099'], [
            'full_name' => 'Anggota Dashboard', 'phone' => '081234567890',
        ]);
        $member = Member::query()->firstOrCreate(['member_number' => 'E2E-MEMBER-001'], [
            'person_row_id' => $person->row_id, 'registered_at' => now()->toDateString(), 'status' => 'active',
        ]);
        MemberAddress::query()->firstOrCreate(['member_row_id' => $member->row_id, 'type' => 'home'], [
            'address' => 'Jl. Anggota No. 5', 'is_primary' => true,
        ]);
        $group = Group::query()->firstOrCreate(['code' => 'E2E-GROUP-001'], [
            'name' => 'Kelompok Dashboard', 'address' => 'Jl. Kelompok No. 7', 'phone' => '081200000007', 'status' => 'active',
        ]);
        GroupMember::query()->firstOrCreate(['group_row_id' => $group->row_id, 'member_row_id' => $member->row_id], [
            'joined_at' => now()->toDateString(), 'status' => 'active',
        ]);
        foreach ([
            ['number' => 'E2E-ACTIVE-001', 'status' => 'active', 'amount' => 1500000, 'disbursed_at' => now()->subMonth()],
            ['number' => 'E2E-PROPOSAL-001', 'status' => 'draft', 'amount' => 900000, 'disbursed_at' => null],
            ['number' => 'E2E-UNFEASIBLE-001', 'status' => 'unfeasible', 'amount' => 700000, 'disbursed_at' => null],
            ['number' => 'E2E-VERIFIED-001', 'status' => 'verified', 'amount' => 800000, 'disbursed_at' => null],
            ['number' => 'E2E-WAITING-001', 'status' => 'waiting', 'amount' => 600000, 'disbursed_at' => null],
        ] as $index => $seed) {
            if (Loan::query()->where('loan_number', $seed['number'])->exists()) {
                continue;
            }
            $loan = Loan::query()->create([
                'legacy_source' => 'enstudio_fixture',
                'loan_product_row_id' => $spp,
                'sequence_number' => $index + 1,
                'loan_number' => $seed['number'],
                'proposed_at' => now()->subDays($index + 2)->toDateString(),
                'disbursed_at' => $seed['disbursed_at'],
                'principal_amount' => $seed['amount'],
                'interest_rate' => 1.5,
                'term_months' => 10,
                'installment_method' => 'flat',
                'status' => $seed['status'],
            ]);

            if ($seed['number'] !== 'E2E-ACTIVE-001') {
                continue;
            }

            LoanBorrower::query()->create([
                'loan_row_id' => $loan->row_id,
                'group_row_id' => $group->row_id,
            ]);
            LoanBeneficiary::query()->create([
                'loan_row_id' => $loan->row_id,
                'member_row_id' => $member->row_id,
                'allocated_amount' => $seed['amount'],
            ]);
            foreach ([
                ['loan_row_id' => $loan->row_id, 'installment_number' => 1, 'due_date' => now()->toDateString(), 'principal_due' => 100000, 'interest_due' => 10000, 'status' => 'pending'],
                ['loan_row_id' => $loan->row_id, 'installment_number' => 2, 'due_date' => now()->subDays(10)->toDateString(), 'principal_due' => 90000, 'interest_due' => 9000, 'status' => 'pending'],
                ['loan_row_id' => $loan->row_id, 'installment_number' => 3, 'due_date' => now()->subDays(20)->toDateString(), 'principal_due' => 80000, 'interest_due' => 8000, 'principal_paid' => 80000, 'interest_paid' => 8000, 'status' => 'paid', 'paid_at' => now()->subDays(18)],
            ] as $installment) {
                LoanInstallment::query()->create($installment);
            }
        }

        foreach ([
            ['number' => 'E2E-DUE-A', 'principal' => 90000, 'interest' => 16000, 'penalty' => 0, 'due_date' => now()->subDays(10)],
            ['number' => 'E2E-DUE-B', 'principal' => 1000, 'interest' => 100, 'penalty' => 0, 'due_date' => now()],
            ['number' => 'E2E-PREVIEW-PAST', 'principal' => 10000, 'interest' => 1000, 'penalty' => 0, 'due_date' => now()->subDays(3)],
            ['number' => 'E2E-PREVIEW-C', 'principal' => 30000, 'interest' => 3000, 'penalty' => 500, 'due_date' => now()->addDays(5)],
        ] as $index => $seed) {
            if (Loan::query()->where('loan_number', $seed['number'])->exists()) {
                continue;
            }

            $loan = Loan::query()->create([
                'legacy_source' => 'enstudio_fixture',
                'loan_product_row_id' => $spp,
                'sequence_number' => 20 + $index,
                'loan_number' => $seed['number'],
                'proposed_at' => now()->subDays(12)->toDateString(),
                'disbursed_at' => now()->subMonth(),
                'principal_amount' => $seed['principal'],
                'interest_rate' => 1.5,
                'term_months' => 1,
                'installment_method' => 'flat',
                'status' => 'active',
            ]);

            LoanBorrower::query()->create(['loan_row_id' => $loan->row_id, 'group_row_id' => $group->row_id]);
            LoanInstallment::query()->create([
                'loan_row_id' => $loan->row_id,
                'installment_number' => 1,
                'due_date' => $seed['due_date']->toDateString(),
                'principal_due' => $seed['principal'],
                'interest_due' => $seed['interest'],
                'penalty_due' => $seed['penalty'],
                'status' => 'pending',
            ]);
        }

        $accounts = DB::connection('tenant')->table('accounts')->whereIn('code', ['1.1.01.01', '1.1.03.01', '4.1.01.01'])->pluck('row_id', 'code');
        foreach ([
            ['source_type' => 'loan_installment', 'transaction_type' => 'angsuran', 'lines' => [['account' => '1.1.01.01', 'debit' => 110000, 'credit' => 0], ['account' => '1.1.03.01', 'debit' => 0, 'credit' => 100000], ['account' => '4.1.01.01', 'debit' => 0, 'credit' => 10000]]],
            ['source_type' => 'loan', 'transaction_type' => 'pencairan', 'lines' => [['account' => '1.1.03.01', 'debit' => 0, 'credit' => 1500000], ['account' => '1.1.01.01', 'debit' => 1500000, 'credit' => 0]]],
        ] as $index => $journal) {
            $entry = JournalEntry::query()->create([
                'journal_number' => 'E2E-JRN-'.($index + 1), 'transaction_date' => now()->toDateString(),
                'sequence_number' => $index + 1, 'source_type' => $journal['source_type'], 'transaction_type' => $journal['transaction_type'],
                'description' => 'EnStudio dashboard fixture', 'status' => 'posted', 'posted_at' => now(),
            ]);
            foreach ($journal['lines'] as $lineNumber => $line) {
                JournalLine::query()->create([
                    'journal_entry_row_id' => $entry->row_id, 'line_number' => $lineNumber + 1, 'account_row_id' => $accounts[$line['account']],
                    'credit' => $line['credit'], 'debit' => $line['debit'], 'description' => 'EnStudio fixture',
                ]);
            }
        }
    });

    fwrite(STDOUT, "EnStudio fixture ready\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
}
