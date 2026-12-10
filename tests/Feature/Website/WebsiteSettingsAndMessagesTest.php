<?php

declare(strict_types=1);

namespace Tests\Feature\Website;

use App\Domain\Sync\Contracts\ExcludedFromDesktopSync;
use App\Domain\Website\Models\SiteMessage;
use App\Domain\Website\Models\SiteSetting;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\PublicSiteResolver;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class WebsiteSettingsAndMessagesTest extends TestCase
{
    use BuildsTenantTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    // ————————————————————————————————————
    // Public: /kontak
    // ————————————————————————————————————

    public function test_public_contact_page_renders_on_tenant_domain(): void
    {
        $this->activateTenantDomain();

        $this->get('http://bumdes-sukamaju.test/kontak')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('PublicSite/Contact'));
    }

    public function test_public_contact_page_falls_back_to_vendor_home_on_platform_host(): void
    {
        // Platform hosts must see the vendor Home, not the tenant site.
        // RebuildTenantTestDatabases() leaves the tenant context initialized
        // from setUp, but a real worker starts uninitialized — clear it so
        // ResolvePublicSite → contact() follows the null-site fallback path.
        $this->clearTenantTestContext();

        $this->get('http://localhost/kontak')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Home'));
    }

    public function test_store_message_persists_and_returns_success(): void
    {
        $this->activateTenantDomain();

        $this->post('http://bumdes-sukamaju.test/kontak', [
            'name' => 'Warga Satu',
            'email' => 'warga@desa.example.test',
            'phone' => '081211112222',
            'subject' => 'Tanya dana',
            'message' => 'Berapa suku bunga tahun ini?',
        ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // ResolvePublicSite cleared the context in its finally block; tenant
        // Eloquent needs it again for post-request assertions.
        $this->initTestContext();

        $msg = SiteMessage::query()->firstOrFail();
        self::assertSame('Warga Satu', $msg->name);
        self::assertSame('Berapa suku bunga tahun ini?', $msg->message);
        self::assertSame('warga@desa.example.test', $msg->email);
        self::assertNull($msg->read_at);
    }

    public function test_store_message_validation_requires_name_and_message(): void
    {
        $this->activateTenantDomain();

        $this->post('http://bumdes-sukamaju.test/kontak', [
            'name' => '',
            'message' => '',
        ])->assertSessionHasErrors(['name', 'message']);

        $this->initTestContext();

        self::assertSame(0, SiteMessage::query()->count());
    }

    public function test_honeypot_silently_tricks_bots(): void
    {
        $this->activateTenantDomain();

        $this->post('http://bumdes-sukamaju.test/kontak', [
            'name' => 'Bot',
            'message' => 'spam',
            'website' => 'http://spam.example.test',
        ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->initTestContext();

        self::assertSame(0, SiteMessage::query()->count());
    }

    public function test_store_message_rate_limits_to_ten_per_minute(): void
    {
        $this->activateTenantDomain();

        for ($i = 0; $i < 10; $i++) {
            $this->post('http://bumdes-sukamaju.test/kontak', [
                'name' => "Warga {$i}",
                'message' => "Pesan {$i}",
            ])->assertRedirect();
        }

        $this->post('http://bumdes-sukamaju.test/kontak', [
            'name' => 'Warga 10',
            'message' => 'Kelebihan frekuensi.',
        ])->assertStatus(429);

        $this->initTestContext();

        self::assertSame(10, SiteMessage::query()->count());
    }

    public function test_site_messages_are_excluded_from_desktop_outbox(): void
    {
        $this->assertTrue(
            method_exists(SiteMessage::class, 'isRead'),
            'SiteMessage guard contract: isRead() must exist.',
        );
        // Formal outbox exclusion is proved via sync contract; this smoke
        // test guards the model implements the exclusion interface.
        self::assertInstanceOf(
            ExcludedFromDesktopSync::class,
            new SiteMessage,
        );
    }

    // ————————————————————————————————————
    // Public: settings propagation + SEO
    // ————————————————————————————————————

    public function test_tenant_home_fallback_receives_site_settings_payload(): void
    {
        // Seed while the setUp context is still initialized; activateTenantDomain()
        // clears it afterwards, matching the public-site request lifecycle.
        SiteSetting::query()->create([
            'hero_tagline' => 'Mitra Ekonomi Desa',
            'hero_description' => 'Deskripsi hero situs.',
            'about_short' => 'Tentang singkat kami.',
            'footer_note' => 'Dikelola BPM.',
            'facebook_url' => 'https://facebook.com/test',
        ]);
        $this->activateTenantDomain();

        // Root tenant kini redirect ke login. Payload TenantHome tetap diuji
        // lewat fallback halaman statis yang belum dipublikasikan.
        $this->get('http://bumdes-sukamaju.test/p/halaman-tidak-ada')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PublicSite/TenantHome')
                ->where('settings.hero_tagline', 'Mitra Ekonomi Desa')
                ->where('settings.footer_note', 'Dikelola BPM.'));
    }

    public function test_sitemap_lists_published_posts_pages_and_index(): void
    {
        $this->activateTenantDomain();
        DB::connection('tenant')->table('site_posts')->insert([
            'tenant_id' => $this->testTenant->row_id,
            'id' => 1,
            'slug' => 'laporan-tahunan',
            'title' => 'Laporan Tahunan',
            'excerpt' => null,
            'content' => '<p>Isi.</p>',
            'cover_image_path' => null,
            'status' => 'published',
            'published_at' => now()->subDay(),
            'author_name' => null,
            'meta_description' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
        ]);
        DB::connection('tenant')->table('site_pages')->insert([
            'tenant_id' => $this->testTenant->row_id,
            'id' => 1,
            'slug' => 'tentang-kami',
            'title' => 'Tentang Kami',
            'content' => '<p>Isi.</p>',
            'status' => 'published',
            'published_at' => null,
            'meta_description' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
        ]);

        $response = $this->get('http://bumdes-sukamaju.test/sitemap.xml');
        $response->assertOk();
        $xml = $response->getContent();
        self::assertStringContainsString('laporan-tahunan', $xml);
        self::assertStringContainsString('tentang-kami', $xml);
        self::assertStringContainsString('/berita', $xml);
    }

    public function test_robots_blocks_app_paths_and_links_sitemap(): void
    {
        $response = $this->get('http://bumdes-sukamaju.test/robots.txt');
        $response->assertOk();
        $txt = $response->getContent();
        self::assertStringContainsString('Disallow: /website', $txt);
        self::assertStringContainsString('Disallow: /dashboard', $txt);
        self::assertStringContainsString('Disallow: /master-data', $txt);
        self::assertStringContainsString('Sitemap: ', $txt);
        self::assertStringContainsString('/sitemap.xml', $txt);
    }

    // ————————————————————————————————————
    // Helpers
    // ————————————————————————————————————

    private function activateTenantDomain(): void
    {
        $this->testTenant->forceFill([
            'metadata' => ['domains' => ['bumdes-sukamaju.test']],
        ])->save();
        app(PublicSiteResolver::class)->flush();
        $this->clearTenantTestContext();
    }

    /**
     * Re-initialize the tenant context after activateTenantDomain() or a
     * public.site request cleared it, so tenant Eloquent assertions work.
     */
    private function initTestContext(): void
    {
        app(TenantContext::class)->initialize(
            $this->testTenant,
            $this->testPlacement,
            $this->testShard,
        );
    }
}
