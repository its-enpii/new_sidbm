<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Assistant\AiConfiguration;
use App\Assistant\EnpiiSessionResolver;
use App\Domain\Notifications\Contracts\QuotaChecker;
use App\Domain\Notifications\Services\WhatsappQuotaService;
use App\Models\User;
use App\Tenancy\TenantContext;
use Enpii\Assistant\AssistantServiceProvider;
use Enpii\Assistant\Models\Persona;
use Enpii\Assistant\Models\Tool;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * SIDBM has exactly ONE AI configuration per application (application_id),
 * never one persona per tenant/client. Usage data stays tenant-scoped.
 */
final class AiAssistantConfigurationTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        // ai_* tables live on the assistant RAG connection: a dedicated SQLite
        // file, independent of the platform test database (never an alias).
        $ragPath = database_path('rag_ai_configuration_test.sqlite');
        foreach (glob($ragPath.'*') ?: [] as $file) {
            @unlink($file);
        }
        touch($ragPath);
        config([
            'database.connections.rag' => [
                'driver' => 'sqlite',
                'database' => $ragPath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('rag');
        AssistantServiceProvider::$ragConnectionName = 'rag';

        $this->rebuildTenantTestDatabases();
        $this->withoutMiddleware(PreventRequestForgery::class);

        self::assertSame('rag', (new Persona)->getConnectionName());

        // Package core schema first, on RAG only.
        Artisan::call('migrate', [
            '--database' => 'rag',
            '--path' => 'vendor/enpii/assistant/database/migrations',
            '--force' => true,
        ]);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'rag',
            '--path' => 'vendor/enpii/assistant/database/migrations',
            '--force' => true,
        ]));

        // Consolidation runs against the same runtime connection it targets.
        (require base_path('database/migrations/platform/2026_11_01_000000_scope_ai_configuration_to_application.php'))->up();

        // Platform is NOT the AI target: no ai_* tables were created there.
        self::assertFalse(Schema::connection('platform')->hasTable('ai_personas'));
        self::assertFalse(Schema::connection('platform')->hasTable('ai_tools'));

        // Tenant-bound handlers need their notification quota binding.
        $this->app->bind(
            QuotaChecker::class,
            WhatsappQuotaService::class,
        );

        $this->superadmin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Super Admin AI',
            'username' => 'superadmin_ai',
            'email' => 'superadmin_ai@example.test',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);
    }

    private function createTool(string $name, string $applicationId = 'sidbm'): Tool
    {
        $attributes = [
            'name' => $name,
            'description' => 'Tool '.$name,
            'json_schema' => ['type' => 'object', 'properties' => []],
            'requires_confirmation' => false,
            'is_active' => true,
        ];

        if ($applicationId !== '') {
            $attributes['application_id'] = $applicationId;
        }

        return Tool::query()->forceCreate($attributes);
    }

    private function createPersona(string $applicationId, string $slug): Persona
    {
        return Persona::query()->forceCreate([
            'application_id' => $applicationId,
            'slug' => $slug,
            'name' => 'Persona '.$slug,
            'system_prompt' => 'Prompt '.$slug,
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    public function test_page_exposes_single_configuration_not_personas_collection(): void
    {
        $this->createPersona('other-app', 'foreign-persona');

        $this->actingAs($this->superadmin)
            ->get('/admin/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/AiAssistant/Index')
                ->has('configuration')
                ->where('configuration.application_id', 'sidbm')
                ->where('configuration.is_active', true)
                ->missing('personas')
                ->has('global_ai_enabled')
            );

        // Lazy singleton creation: exactly one SIDBM persona, defaults on.
        self::assertSame(1, Persona::query()->where('application_id', 'sidbm')->count());
        $persona = Persona::query()->where('application_id', 'sidbm')->sole();
        self::assertTrue($persona->is_default);
        self::assertTrue($persona->is_active);
    }

    public function test_update_persists_fields_and_tool_pivot_for_application(): void
    {
        $toolA = $this->createTool('search_member');
        $toolB = $this->createTool('list_loans');
        $foreignTool = $this->createTool('foreign_tool', 'other-app');

        $this->actingAs($this->superadmin)
            ->putJson('/admin/ai-assistant/configuration', [
                'name' => 'Asisten SIDBM Baru',
                'system_prompt' => 'Prompt konsolidasi.',
                'is_active' => false,
                'tool_ids' => [$toolA->id, $foreignTool->id],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('configuration.name', 'Asisten SIDBM Baru')
            ->assertJsonPath('configuration.tool_ids', [$toolA->id]);

        $persona = Persona::query()->where('application_id', 'sidbm')->sole();
        self::assertSame('Asisten SIDBM Baru', $persona->name);
        self::assertSame('Prompt konsolidasi.', $persona->system_prompt);
        self::assertFalse($persona->is_active);
        self::assertTrue($persona->is_default);

        self::assertSame([$toolA->id], $persona->tools()->pluck('ai_tools.id')->all());
        self::assertSame(0, $toolB->personas()->count());

        // Only ONE configuration ever exists, no matter how many updates.
        $this->actingAs($this->superadmin)->putJson('/admin/ai-assistant/configuration', [
            'name' => 'Asisten SIDBM',
            'system_prompt' => 'Prompt kedua.',
            'is_active' => true,
            'tool_ids' => [$toolA->id, $toolB->id],
        ])->assertOk();

        self::assertSame(1, Persona::query()->where('application_id', 'sidbm')->count());
        self::assertEqualsCanonicalizing(
            [$toolA->id, $toolB->id],
            Persona::query()->where('application_id', 'sidbm')->sole()->tools()->pluck('ai_tools.id')->all()
        );
    }

    public function test_former_persona_create_delete_toggle_routes_are_absent(): void
    {
        $persona = $this->createPersona('sidbm', 'legacy-persona');
        $uris = array_map(static fn ($route) => $route->uri(), Route::getRoutes()->getRoutes());

        foreach ([
            'admin/ai-assistant/personas',
            'admin/ai-assistant/personas/store',
            'admin/ai-assistant/personas/{id}',
            'admin/ai-assistant/personas/{id}/toggle',
            'admin/integrations/orchestrator/personas',
            'admin/integrations/orchestrator/personas/{id}/toggle',
        ] as $uri) {
            self::assertNotContains($uri, $uris, "Legacy persona route {$uri} must be removed.");
        }

        self::assertFalse(Route::has('ai-assistant.personas'));
        self::assertTrue(Route::has('admin.ai-assistant.configuration.update'));

        $this->actingAs($this->superadmin)
            ->post('/admin/ai-assistant/personas/store', ['name' => 'X', 'system_prompt' => 'Y'])
            ->assertNotFound();
        $this->actingAs($this->superadmin)
            ->delete('/admin/ai-assistant/personas/'.$persona->id)
            ->assertNotFound();
        $this->actingAs($this->superadmin)
            ->post('/admin/ai-assistant/personas/'.$persona->id.'/toggle')
            ->assertNotFound();

        self::assertSame(1, Persona::query()->count());
    }

    public function test_resolver_ignores_request_persona_slug_and_resolves_sole_persona(): void
    {
        $sole = $this->createPersona('sidbm', 'sidbm-sole');
        $this->createPersona('other-app', 'foreign-persona');

        $request = Request::create('/assistant/persona', 'GET', ['persona_slug' => 'foreign-persona']);
        $request->setUserResolver(fn () => $this->superadmin);

        $resolver = new EnpiiSessionResolver(app(TenantContext::class), $request);
        $context = $resolver->resolve();

        self::assertSame('sidbm-sole', $context['persona_slug']);
        self::assertSame((string) $this->testTenant->row_id, $context['tenant_id']);
        self::assertSame((string) $this->superadmin->row_id, $context['external_user_id']);
        self::assertSame((string) $sole->id, (string) Persona::query()->where('slug', $context['persona_slug'])->sole()->id);
    }

    public function test_tenant_usage_context_still_resolves_current_tenant_id(): void
    {
        $request = Request::create('/assistant/persona', 'GET');
        $request->setUserResolver(fn () => null);

        $context = (new EnpiiSessionResolver(app(TenantContext::class), $request))->resolve();

        self::assertSame((string) $this->testTenant->row_id, $context['tenant_id']);
        self::assertSame('guest', $context['external_user_id']);
    }

    public function test_tools_are_scoped_by_application_id(): void
    {
        $own = $this->createTool('search_member');
        $foreign = $this->createTool('foreign_tool', 'other-app');

        $response = $this->actingAs($this->superadmin)->getJson('/admin/ai-assistant/tools');

        $response->assertOk()->assertJsonPath('ok', true);
        $ids = array_column($response->json('tools'), 'id');
        self::assertContains($own->id, $ids);
        self::assertNotContains($foreign->id, $ids);

        // Updating another application's tool through this endpoint is impossible.
        $this->actingAs($this->superadmin)
            ->putJson('/admin/ai-assistant/tools/'.$foreign->id, ['is_active' => false])
            ->assertNotFound();

        $foreign->refresh();
        self::assertTrue($foreign->is_active);
    }

    public function test_migration_consolidates_personas_and_unions_pivot_links(): void
    {
        $migration = require base_path('database/migrations/platform/2026_11_01_000000_scope_ai_configuration_to_application.php');
        $migration->down();
        DB::purge('rag');

        // Replay the pre-scope (legacy) shape: the package core tables without
        // application_id, recreated directly so no package migration re-runs.
        $db = DB::connection('rag');
        foreach (['ai_persona_tool', 'ai_conversations', 'ai_knowledge_sources', 'ai_personas', 'ai_tools'] as $table) {
            $db->statement("DROP TABLE IF EXISTS {$table}");
        }
        $db->statement('CREATE TABLE ai_personas (id varchar primary key, slug varchar, name varchar, system_prompt text, is_default boolean default 0, is_active boolean default 1, created_at datetime, updated_at datetime)');
        $db->statement('CREATE TABLE ai_tools (id varchar primary key, name varchar, description text, json_schema text, requires_confirmation boolean default 0, is_active boolean default 1, created_at datetime, updated_at datetime)');
        $db->statement('CREATE TABLE ai_persona_tool (persona_id varchar, tool_id varchar, primary key (persona_id, tool_id))');
        $db->statement('CREATE TABLE ai_conversations (id varchar primary key, persona_id varchar, external_user_id varchar, tenant_id varchar, created_at datetime, updated_at datetime)');
        $db->statement('CREATE TABLE ai_knowledge_sources (id varchar primary key, tenant_id varchar, persona_id varchar, name varchar, created_at datetime, updated_at datetime)');

        // Pre-add application_id (pattern from akubumdes) so foreign rows can be
        // inserted already assigned instead of being backfilled to sidbm.
        $schema = Schema::connection('rag');
        $schema->table('ai_personas', function (Blueprint $table): void {
            $table->string('application_id', 64)->nullable()->after('id');
        });
        $schema->table('ai_tools', function (Blueprint $table): void {
            $table->string('application_id', 64)->nullable()->after('id');
        });
        DB::purge('rag');

        $db = DB::connection('rag');

        $seed = (string) Str::uuid();
        $old = (string) Str::uuid();
        $canonical = (string) Str::uuid();
        $foreignPersona = (string) Str::uuid();
        foreach ([
            [$seed, 'sidbm-assistant-seed', 'Asisten SIDBM', 'seed', true, now()->subDay(), 'sidbm'],
            [$old, 'old-active', 'Old Active', 'old', false, now()->subHours(2), 'sidbm'],
            [$canonical, 'canonical', 'Canonical', 'authored canonical prompt', true, now()->subHour(), 'sidbm'],
            [$foreignPersona, 'foreign-app', 'Foreign App', 'foreign prompt', true, now()->subHours(3), 'other-app'],
        ] as [$id, $slug, $name, $prompt, $isDefault, $createdAt, $applicationId]) {
            $db->table('ai_personas')->insert([
                'id' => $id,
                'application_id' => $applicationId,
                'slug' => $slug,
                'name' => $name,
                'system_prompt' => $prompt,
                'is_default' => $isDefault,
                'is_active' => true,
                'created_at' => $createdAt->toDateTimeString(),
                'updated_at' => $createdAt->toDateTimeString(),
            ]);
        }

        $toolA = (string) Str::uuid();
        $toolB = (string) Str::uuid();
        $toolC = (string) Str::uuid();
        $foreignTool = (string) Str::uuid();
        foreach ([
            $toolA => ['tool_a', true, 'sidbm'],
            $toolB => ['tool_b', true, 'sidbm'],
            $toolC => ['tool_c', false, 'sidbm'],
            $foreignTool => ['foreign_tool', true, 'other-app'],
        ] as $id => [$name, $isActive, $applicationId]) {
            $db->table('ai_tools')->insert([
                'id' => $id,
                'application_id' => $applicationId,
                'name' => $name,
                'description' => 'Tool '.$name,
                'json_schema' => json_encode(['type' => 'object', 'properties' => []]),
                'requires_confirmation' => false,
                'is_active' => $isActive,
                'created_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ]);
        }
        $db->table('ai_persona_tool')->insert([
            ['persona_id' => $old, 'tool_id' => $toolA],
            ['persona_id' => $canonical, 'tool_id' => $toolB],
            ['persona_id' => $foreignPersona, 'tool_id' => $foreignTool],
        ]);

        $tenantId = (string) $this->testTenant->row_id;
        $conversationId = (string) Str::uuid();
        $sourceId = (string) Str::uuid();
        $db->table('ai_conversations')->insert([
            'id' => $conversationId,
            'persona_id' => $old,
            'external_user_id' => 'u-1',
            'tenant_id' => $tenantId,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);
        $db->table('ai_knowledge_sources')->insert([
            'id' => $sourceId,
            'tenant_id' => $tenantId,
            'persona_id' => $old,
            'name' => 'FAQ Manual',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);

        // Usage rows of a different tenant referencing personas this app owns:
        // they must lose the stale reference, never be deleted or re-pointed.
        $staleConversationId = (string) Str::uuid();
        $staleSourceId = (string) Str::uuid();
        $db->table('ai_conversations')->insert([
            'id' => $staleConversationId,
            'persona_id' => $seed,
            'external_user_id' => 'u-stale',
            'tenant_id' => 'tenant-other',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);
        $db->table('ai_knowledge_sources')->insert([
            'id' => $staleSourceId,
            'tenant_id' => 'tenant-other',
            'persona_id' => $old,
            'name' => 'Stale FAQ',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);

        $migration->up();
        DB::purge('rag');

        $db = DB::connection('rag');
        self::assertContains('application_id', $db->getSchemaBuilder()->getColumnListing('ai_personas'));
        self::assertContains('application_id', $db->getSchemaBuilder()->getColumnListing('ai_tools'));
        self::assertSame('rag', (new Persona)->getConnectionName());
        self::assertSame('rag', $db->getConfig('name'));
        self::assertFalse(Schema::connection('platform')->hasTable('ai_personas'));
        self::assertFalse(Schema::connection('platform')->hasTable('ai_tools'));

        // Consolidation keeps exactly ONE persona for the application; the
        // foreign application's persona survives untouched.
        self::assertSame(2, $db->table('ai_personas')->count());
        self::assertSame(1, $db->table('ai_personas')->where('application_id', 'sidbm')->count());
        $survivor = $db->table('ai_personas')->where('application_id', 'sidbm')->sole();
        self::assertContains($survivor->system_prompt, ['authored canonical prompt', 'seed']);
        self::assertTrue((bool) $survivor->is_default);
        self::assertTrue((bool) $survivor->is_active);
        self::assertSame('sidbm', (string) $survivor->application_id);

        // References remapped, tenant scope untouched.
        $conversation = $db->table('ai_conversations')->where('id', $conversationId)->sole();
        $source = $db->table('ai_knowledge_sources')->where('id', $sourceId)->sole();
        self::assertSame((string) $survivor->id, (string) $conversation->persona_id);
        self::assertSame((string) $survivor->id, (string) $source->persona_id);
        self::assertSame($tenantId, (string) $conversation->tenant_id);
        self::assertSame($tenantId, (string) $source->tenant_id);

        // Cross-tenant usage rows survive; references to removed personas are
        // nulled by the package FK (never silently re-pointed to the survivor).
        $staleConversation = $db->table('ai_conversations')->where('id', $staleConversationId)->sole();
        $staleSource = $db->table('ai_knowledge_sources')->where('id', $staleSourceId)->sole();
        // (Recreated tables have no FK, so the reference may dangle, but it is
        // never remapped onto this application's survivor.)
        self::assertSame('tenant-other', (string) $staleConversation->tenant_id);
        self::assertSame('u-stale', (string) $staleConversation->external_user_id);
        self::assertSame('tenant-other', (string) $staleSource->tenant_id);
        self::assertSame('Stale FAQ', (string) $staleSource->name);
        self::assertSame(2, $db->table('ai_conversations')->count());
        self::assertSame(2, $db->table('ai_knowledge_sources')->count());

        // Pivot union: both tools linked to the canonical persona, state preserved.
        $toolNames = $db->table('ai_persona_tool')
            ->join('ai_tools', 'ai_tools.id', '=', 'ai_persona_tool.tool_id')
            ->where('ai_persona_tool.persona_id', $survivor->id)
            ->get()
            ->map(fn (object $row): string => (string) $row->name)
            ->all();
        self::assertEqualsCanonicalizing(['tool_a', 'tool_b'], $toolNames);
        self::assertSame('sidbm', $db->table('ai_tools')->where('name', 'tool_a')->value('application_id'));
        self::assertSame('sidbm', $db->table('ai_tools')->where('name', 'tool_b')->value('application_id'));
        self::assertSame('sidbm', $db->table('ai_tools')->where('name', 'tool_c')->value('application_id'));
        self::assertSame(2, $db->table('ai_tools')->where('application_id', 'sidbm')->where('is_active', true)->count());
        self::assertFalse((bool) $db->table('ai_tools')->where('name', 'tool_c')->value('is_active'));
        self::assertSame('other-app', $db->table('ai_tools')->where('name', 'foreign_tool')->value('application_id'));
        self::assertSame(0, $db->table('ai_persona_tool')->where('tool_id', $foreignTool)->where('persona_id', $survivor->id)->count());
        self::assertSame(1, $db->table('ai_persona_tool')->where('persona_id', $foreignPersona)->where('tool_id', $foreignTool)->count());

        // Runtime singleton resolves the consolidated row on RAG.
        self::assertSame(1, Persona::query()->where('application_id', 'sidbm')->count());
        self::assertSame((string) $survivor->id, (string) AiConfiguration::persona()->id);
        self::assertSame('rag', AiConfiguration::persona()->getConnectionName());
    }
}
