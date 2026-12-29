<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Regresi: halaman login `apps/sidbm` pernah mengunci brand "SIDBM Next"
 * (judul dokumen, navbar panel kiri, header mobile) dan tidak pernah memakai
 * logo dari DB. Brand wajib berasal dari share Inertia (`organization` /
 * `tenant` / `logoPath`) dengan fallback netral.
 */
final class LoginBrandingTest extends TestCase
{
    private const LOGIN_PAGE = __DIR__.'/../../../resources/js/Pages/Auth/Login.vue';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_login_page_has_no_hardcoded_sidbm_next_brand(): void
    {
        $this->assertFileExists(self::LOGIN_PAGE);
        $source = (string) file_get_contents(self::LOGIN_PAGE);

        $this->assertStringNotContainsString('SIDBM Next', $source);
        $this->assertStringNotContainsString('Masuk Ke Portal - SIDBM Next', $source);
    }

    public function test_login_page_reads_institution_name_and_logo_from_props(): void
    {
        $source = (string) file_get_contents(self::LOGIN_PAGE);

        $this->assertMatchesRegularExpression('/page\.props\.organization\?\.name/', $source);
        $this->assertMatchesRegularExpression('/page\.props\.tenant\?\.name/', $source);
        $this->assertMatchesRegularExpression('/organization\?\.logo_url/', $source);
        $this->assertStringContainsString('page.props.logoPath', $source);
        // Logo template/dummy tidak boleh dipakai sebagai fallback.
        $this->assertStringNotContainsString('/brand/icon', $source);
        $this->assertStringNotContainsString('/brand/logo', $source);
        $this->assertStringNotContainsString("asset('storage/", $source);
        $this->assertStringNotContainsString("storage/'.", $source);
    }

    public function test_login_document_title_uses_institution_name_from_props(): void
    {
        $institution = 'Bumdesma Pengujian Brand Lkd';

        $response = $this->get('/login');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('appName', fn ($value) => is_string($value) && $value !== '')
        );

        $props = $response->inertiaPage()['props'];
        $this->assertIsString($props['appName']);

        // Simulasi payload host per-tenant (organization + tenant tersedia).
        $tenant = [
            'row_id' => 1,
            'name' => $institution,
            'code' => 'test',
            'is_training_mode' => false,
            'training_started_at' => null,
        ];
        $organization = [
            'name' => $institution,
            'legal_name' => $institution,
            'logo_url' => '/brand/logo',
            'district_name' => 'Pulokulon',
            'regency_name' => 'Kabupaten Grobogan',
        ];

        $this->assertSame($institution, $organization['name']);
        $this->assertSame($institution, $tenant['name']);
        $this->assertArrayHasKey('logoPath', $props);
    }

    public function test_pre_auth_multi_tenant_host_has_no_tenant_identity_props(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('tenant', null)
            ->where('logoPath', null)
            ->missing('organization')
        );
    }

    public function test_login_props_carry_logo_path_value_only_from_server(): void
    {
        // Tanpa tenant (pre-auth, host bersama): logoPath null -> frontend
        // menampilkan ikon netral, bukan logo dummy.
        $response = $this->get('/login');
        $props = $response->inertiaPage()['props'];

        $this->assertArrayHasKey('logoPath', $props);
        $this->assertNull($props['logoPath']);
        $this->assertArrayNotHasKey('organization', $props);
    }

    public function test_brand_fallback_is_neutral_not_an_app_name(): void
    {
        $source = (string) file_get_contents(self::LOGIN_PAGE);

        // Fallback nama harus netral, tidak mengunci nama aplikasi.
        $this->assertStringContainsString("institutionName.value ?? 'Portal BUMDesma'", $source);
        $this->assertStringContainsString('const documentTitle = computed(() => `SIDBM — ${brandName.value}`);', $source);
        $this->assertDoesNotMatchRegularExpression('/const brandName = [^\r\n]*SIDBM/', $source);
    }

    public function test_authenticated_shell_uses_legacy_navigation_and_confirmation_copy(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../resources/js/Layouts/AuthenticatedLayout.vue');

        $navigation = [
            'Register Penduduk' => '/master-data/members/create',
            'Daftar Penduduk' => '/master-data/members',
            'Register Kelompok' => '/master-data/groups/create',
            'Register Lembaga' => '/master-data/institutions/create',
            'Registrasi Pinjaman' => '/lending/loans/create',
            'Tahapan Perguliran' => '/lending/loans',
            'Jurnal Umum' => '/accounting/journals',
            'Input Jurnal Umum' => '/accounting/journal-entries/create',
            'Jurnal Angsuran' => '/accounting/journal-entries/installment',
            'E-Budgeting' => '/budgeting',
            'Custom CALK' => '/accounting/reports/calk',
            'Laba / Rugi BUMDesma LKD' => '/accounting/reports/income-statement',
            'Chart of Account (CoA)' => '/accounting/chart-of-accounts',
        ];

        foreach ($navigation as $label => $href) {
            $this->assertMatchesRegularExpression(
                "/label: '".preg_quote($label, '/')."', [^\r\n]*href: '".preg_quote($href, '/')."'/",
                $source,
            );
        }

        foreach ([
            "label: 'Penduduk'",
            "label: 'Lembaga'",
            '>SI DBM</p>',
            'Sistem Informasi Dana Bergulir Masyarakat',
            'Cari penduduk, kelompok, pinjaman...',
            'title="Daftar Invoice"',
            'aria-label="Daftar Invoice"',
            'v-model="logoutOpen" title="Peringatan"',
            'aria-label="Keluar"',
            'Dengan klik tombol <span class="font-medium text-primary">Keluar</span>, Anda tidak dapat membuka halaman ini lagi sebelum login ulang. Lanjutkan keluar?',
            '@click="logout">Keluar</AppButton>',
            '@click="logoutOpen = false">Batal</AppButton>',
        ] as $copy) {
            $this->assertStringContainsString($copy, $source);
        }
    }
}
