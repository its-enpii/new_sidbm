<?php

declare(strict_types=1);

namespace Tests\Feature\Website;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Website\Models\SitePost;
use App\Models\Tenant\BusinessType;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\PublicSiteResolver;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class WebsiteContentTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);
        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $this->testTenant->row_id,
            'name' => 'Website User', 'email' => 'website@example.test', 'username' => 'website_user',
            'password' => 'password', 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_removed_website_admin_routes_return_not_found_for_tenant_roles(): void
    {
        $restricted = User::query()->create([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $this->testTenant->row_id,
            'name' => 'Kasir User', 'email' => 'kasir@example.test', 'username' => 'kasir_user',
            'password' => 'password', 'status' => 'active',
        ]);
        app(PermissionChecker::class)->assignRole($restricted, 'kasir');

        foreach (['website.posts.index', 'website.pages.index', 'website.settings.edit', 'website.messages.index', 'website.preview'] as $routeName) {
            self::assertFalse(Route::has($routeName));
        }

        foreach ([$this->user, $restricted] as $user) {
            foreach (['/website/posts', '/website/pages', '/website/settings', '/website/messages'] as $uri) {
                $this->actingAs($user)->get($uri)->assertNotFound();
            }
        }
    }

    public function test_public_blog_index_lists_published_posts_only(): void
    {
        $this->activateTenantDomain();
        $this->seedPublicPosts();

        $this->get('http://bumdes-sukamaju.test/berita')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PublicSite/BlogIndex')
                ->where('posts.data.0.title', 'Laporan Tahunan')
                ->where('posts.total', 1)
                ->where('search', ''));
    }

    public function test_public_blog_search_filters_results(): void
    {
        $this->activateTenantDomain();
        $this->seedPublicPosts();

        $this->get('http://bumdes-sukamaju.test/berita?q=laporan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PublicSite/BlogIndex')
                ->where('posts.total', 1));

        $this->get('http://bumdes-sukamaju.test/berita?q=tidak-ada-kabar')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PublicSite/BlogIndex')
                ->where('posts.total', 0)
                ->where('search', 'tidak-ada-kabar'));
    }

    public function test_public_blog_detail_renders_published_post_and_falls_back_for_missing(): void
    {
        $this->activateTenantDomain();
        $this->seedPublicPosts();

        $this->get('http://bumdes-sukamaju.test/berita/laporan-tahunan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PublicSite/BlogPost')
                ->where('post.title', 'Laporan Tahunan')
                ->where('post.content', '<p>Isi laporan.</p>')
                ->where('post.author_name', 'Admin Desa'));

        // Draft slug falls back to the blog index, never a 404.
        $this->get('http://bumdes-sukamaju.test/berita/draf-rahasia')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('PublicSite/BlogIndex'));
    }

    public function test_public_static_page_renders_and_unknown_slug_keeps_tenant_branding(): void
    {
        $this->activateTenantDomain();
        DB::connection('tenant')->table('site_pages')->insert($this->pageRow(1, [
            'slug' => 'tentang-kami',
            'title' => 'Tentang Kami',
            'content' => '<p>Profil lembaga.</p>',
            'status' => 'published',
        ]));
        DB::connection('tenant')->table('site_pages')->insert($this->pageRow(2, [
            'slug' => 'draf-halaman',
            'title' => 'Draf',
            'content' => '<p>Draf.</p>',
            'status' => 'draft',
        ]));

        $this->get('http://bumdes-sukamaju.test/p/tentang-kami')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('PublicSite/StaticPage')
                ->where('page.title', 'Tentang Kami')
                ->where('page.content', '<p>Profil lembaga.</p>'));

        // Unpublished slugs stay on the tenant's own landing page.
        $this->get('http://bumdes-sukamaju.test/p/draf-halaman')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('PublicSite/TenantHome'));
    }

    public function test_site_content_is_excluded_from_desktop_outbox(): void
    {
        $outboxDb = database_path('site_outbox_test.sqlite');
        File::delete($outboxDb);
        File::put($outboxDb, '');
        Config::set('database.default', 'desktop_local');
        Config::set('database.connections.desktop_local', ['driver' => 'sqlite', 'database' => $outboxDb]);
        Schema::connection('desktop_local')->create('outbox', function ($table): void {
            $table->bigIncrements('id');
            $table->uuid('mutation_uuid');
            $table->string('table_name');
            $table->string('operation');
            $table->string('row_public_id');
            $table->json('payload');
            $table->dateTime('created_at');
            $table->dateTime('pushed_at')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
        });
        DB::purge('desktop_local');
        DB::reconnect('desktop_local');

        try {
            SitePost::query()->create([
                'title' => 'Excluded', 'slug' => 'excluded', 'content' => '<p>Isi.</p>', 'status' => 'draft',
            ]);
            SitePost::query()->firstOrFail()->delete();

            // A not-excluded tenant model still reaches the outbox (control).
            $type = new BusinessType(['code' => 'OBS', 'name' => 'Observed', 'is_active' => true]);
            $type->setAttribute('tenant_id', 1);
            $type->setAttribute('id', 12);
            $type->setConnection('tenant');
            $type->save();

            self::assertSame(0, DB::connection('desktop_local')->table('outbox')->where('table_name', 'site_posts')->count());
            self::assertSame(1, DB::connection('desktop_local')->table('outbox')->where('table_name', 'business_types')->count());
        } finally {
            File::delete($outboxDb);
        }
    }

    private function activateTenantDomain(): void
    {
        $this->testTenant->forceFill([
            'metadata' => ['domains' => ['bumdes-sukamaju.test']],
        ])->save();
        app(PublicSiteResolver::class)->flush();
        $this->clearTenantTestContext();
    }

    private function seedPublicPosts(): void
    {
        DB::connection('tenant')->table('site_posts')->insert([
            $this->postRow(1, [
                'slug' => 'laporan-tahunan',
                'title' => 'Laporan Tahunan',
                'excerpt' => 'Ringkasan laporan.',
                'content' => '<p>Isi laporan.</p>',
                'status' => 'published',
                'author_name' => 'Admin Desa',
                'published_at' => now()->subDay(),
            ]),
            $this->postRow(2, [
                'slug' => 'draf-rahasia',
                'title' => 'Draf Rahasia',
                'content' => '<p>Belum tayang.</p>',
                'status' => 'draft',
            ]),
            $this->postRow(3, [
                'slug' => 'masih-akan-tayang',
                'title' => 'Terjadwal',
                'content' => '<p>Jadwal.</p>',
                'status' => 'published',
                'published_at' => now()->addDay(),
            ]),
        ]);
    }

    private function postRow(int $id, array $overrides = []): array
    {
        return [
            'tenant_id' => $this->testTenant->row_id,
            'id' => $id,
            'slug' => 'contoh',
            'title' => 'Contoh',
            'excerpt' => null,
            'content' => '<p>Isi.</p>',
            'cover_image_path' => null,
            'status' => 'draft',
            'published_at' => null,
            'author_name' => null,
            'meta_description' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
            ...$overrides,
        ];
    }

    private function pageRow(int $id, array $overrides = []): array
    {
        return [
            'tenant_id' => $this->testTenant->row_id,
            'id' => $id,
            'slug' => 'contoh',
            'title' => 'Contoh',
            'content' => '<p>Isi.</p>',
            'status' => 'draft',
            'published_at' => null,
            'meta_description' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
            ...$overrides,
        ];
    }
}
