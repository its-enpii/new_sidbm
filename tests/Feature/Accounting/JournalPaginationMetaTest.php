<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Services\JournalBrowseService;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * SmartDataTable merender "Menampilkan {from}–{to} dari {total} data".
 * Dulu service hanya mengirim page/per_page/total/last_page sehingga pager
 * selalu tampil "0–0 dari N data" walau tabel terisi. Tes ini mengunci kontrak
 * from/to — bukan sekadar status 200.
 */
final class JournalPaginationMetaTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Kasir Pager',
            'email' => 'pager@example.test',
            'username' => 'pager_user',
            'password' => 'password',
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_service_pagination_payload_satisfies_table_contract(): void
    {
        $payload = app(JournalBrowseService::class)->list(
            from: '2026-01-01',
            to: '2026-12-31',
            q: null,
            source: null,
            page: 1,
        );

        $pagination = $payload['pagination'];

        foreach (['page', 'per_page', 'total', 'last_page', 'from', 'to'] as $key) {
            self::assertArrayHasKey($key, $pagination, "pagination.{$key} wajib ada");
        }

        self::assertSame(1, (int) $pagination['page'], 'page harus mengikuti nomor halaman yang diminta');

        if ((int) $pagination['total'] === 0) {
            self::assertNull($pagination['from'], 'total 0 → from null, bukan angka palsu');
            self::assertNull($pagination['to'], 'total 0 → to null');

            return;
        }

        self::assertSame(1, (int) $pagination['from']);
        self::assertSame(
            min((int) $pagination['per_page'], (int) $pagination['total']),
            (int) $pagination['to'],
        );
    }

    public function test_index_page_receives_from_and_to_for_rendered_pager(): void
    {
        $this->actingAs($this->user)
            ->get('/accounting/journals?from=2026-01-01&to=2026-12-31')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Accounting/Journals/Index')
                ->has('pagination.from')
                ->has('pagination.to')
                ->has('pagination.total')
            );
    }
}
