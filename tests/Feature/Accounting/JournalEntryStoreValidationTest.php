<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Assets\Models\Asset;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Brief 42 — pesan validasi "Catat Jurnal" tidak boleh gagal senyap.
 *
 * Sebelum perbaikan, halaman Create.vue memakai atribut native `required`
 * pada AppInput sehingga browser memblokir submit sebelum handler Vue jalan:
 * 0 request terkirim, tanpa pesan apa pun. Test HTTP-level di bawah menjaga
 * kontrak backend: setiap penolakan WAJIB menghasilkan error yang bisa dibaca
 * pengguna, dan alur sah WAJIB menulis jurnal + aset.
 */
final class JournalEntryStoreValidationTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Account $cash;

    private Account $inventory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);
        $this->useInMemorySsoStore();

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Kasir Store',
            'email' => 'store@example.test',
            'username' => 'store_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        $this->cash = Account::query()->create([
            'code' => '1.1.01.01',
            'name' => 'Kas',
            'account_type' => 'asset',
            'normal_balance' => 'D',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $this->inventory = Account::query()->create([
            'code' => '1.2.01.04',
            'name' => 'Inventaris & Peralatan',
            'account_type' => 'asset',
            'normal_balance' => 'D',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);

        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 9,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-09-30',
            'status' => 'open',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_create_form_renders_existing_contract(): void
    {
        $this->actingAs($this->user)
            ->get('/accounting/journal-entries/create')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Accounting/JournalEntries/Create')
                ->has('transactionTypes')
                ->has('labels')
                ->has('options')
                ->has('accountOptions')
                ->has('today')
                ->has('history')
                ->has('presetType')
            );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'transaction_date' => '2026-09-30',
            'transaction_type' => 'pembelian_aset_peralatan',
            'description' => 'Pembelian inventaris: Laptop Uji (1 unit)',
            'reference' => 'UJI/EKS/002',
            'amount' => 4500000,
            'sumber_dana_row_id' => '',
            'disimpan_ke_row_id' => $this->inventory->row_id,
            'asset_name' => 'Laptop Uji',
            'asset_quantity' => 1,
            'asset_unit_cost' => 4500000,
            'asset_useful_life_months' => 48,
        ], $overrides);
    }

    public function test_submit_without_source_account_shows_readable_error(): void
    {
        $response = $this->actingAs($this->user)
            ->from('/accounting/journal-entries/create')
            ->post('/accounting/journal-entries', $this->basePayload());

        // Sebelum perbaikan (bug senyap): form kosong → 0 request. Kontrak
        // backend tetap harus memunculkan error untuk request tak lengkap.
        $response->assertSessionHasErrors('sumber_dana_row_id');
        $response->assertRedirect('/accounting/journal-entries/create');
    }

    public function test_submit_with_missing_asset_fields_shows_readable_errors(): void
    {
        $response = $this->actingAs($this->user)
            ->from('/accounting/journal-entries/create')
            ->post('/accounting/journal-entries', $this->basePayload([
                'sumber_dana_row_id' => $this->cash->row_id,
                'asset_name' => '',
                'asset_unit_cost' => '',
            ]));

        $response->assertSessionHasErrors(['asset_name', 'asset_unit_cost']);
    }

    public function test_submit_with_same_account_shows_error(): void
    {
        $response = $this->actingAs($this->user)
            ->from('/accounting/journal-entries/create')
            ->post('/accounting/journal-entries', $this->basePayload([
                'sumber_dana_row_id' => $this->inventory->row_id,
                'disimpan_ke_row_id' => $this->inventory->row_id,
            ]));

        $errors = session('errors');
        self::assertNotNull($errors);
        self::assertTrue($errors->has('sumber_dana_row_id'));
        self::assertStringContainsString('tidak boleh sama', $errors->first('sumber_dana_row_id'));
    }

    public function test_posting_failure_surfaces_general_error_not_silent(): void
    {
        // Tidak ada FiscalPeriod untuk tanggal ini → JournalPostingService
        // melempar DomainException. Halaman WAJIB memberi pesan umum 'error'.
        FiscalPeriod::query()->update(['status' => 'closed']);

        $this->actingAs($this->user)
            ->from('/accounting/journal-entries/create')
            ->post('/accounting/journal-entries', $this->basePayload([
                'sumber_dana_row_id' => $this->cash->row_id,
            ]))
            ->assertRedirect('/accounting/journal-entries/create')
            ->assertSessionHas('error');

        self::assertStringContainsString('gagal dicatat', (string) session('error'));
        // Tidak ada jurnal yang tertinggal (rollback penuh).
        self::assertSame(0, JournalEntry::query()->count());
        self::assertSame(0, Asset::query()->count());
    }

    public function test_valid_submit_creates_journal_and_asset(): void
    {
        $this->actingAs($this->user)
            ->from('/accounting/journal-entries/create')
            ->post('/accounting/journal-entries', $this->basePayload([
                'sumber_dana_row_id' => $this->cash->row_id,
            ]))
            ->assertRedirect('/accounting/journal-entries/create')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $entry = JournalEntry::query()->where('source_type', 'asset_purchase')->first();
        self::assertNotNull($entry);
        self::assertSame('pembelian_aset_peralatan', $entry->transaction_type);
        self::assertSame('posted', $entry->status);
        self::assertSame(1, JournalEntry::query()->count());

        // 2 baris: debit akun simpan, kredit akun sumber dana.
        self::assertSame(2, $entry->lines()->count());
        $debit = $entry->lines()->where('line_number', 1)->first();
        $credit = $entry->lines()->where('line_number', 2)->first();
        self::assertSame($this->inventory->row_id, (int) $debit->account_row_id);
        self::assertSame(4500000.00, (float) $debit->debit);
        self::assertSame($this->cash->row_id, (int) $credit->account_row_id);
        self::assertSame(4500000.00, (float) $credit->credit);

        // Aset bertambah + link balik dari jurnal.
        $asset = Asset::query()->first();
        self::assertNotNull($asset);
        self::assertSame(1, Asset::query()->count());
        self::assertSame('Laptop Uji', $asset->name);
        self::assertSame('2026-09-30', $asset->purchased_at?->toDateString());
        self::assertSame(1, (int) $asset->quantity);
        self::assertSame(4500000.00, (float) $asset->unit_cost);
        self::assertSame(48, (int) $asset->useful_life_months);
        self::assertSame((int) $asset->row_id, (int) $entry->source_row_id);

        // Aset tercatat di register dan tetap dapat dibuka detailnya (daftar aset dihapus, Catatan #10b).
        $this->actingAs($this->user)
            ->get('/accounting/assets/'.$asset->row_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Assets/Show')
                ->where('asset.name', 'Laptop Uji')
                ->where('asset.row_id', (int) $asset->row_id)
            );
    }
}
