<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Assistant\AiConfiguration;
use App\Http\Controllers\Controller;
use App\Services\PlatformSettingService;
use App\Tenancy\TenantContext;
use Enpii\Assistant\AssistantServiceProvider;
use Enpii\Assistant\Models\AuditLog;
use Enpii\Assistant\Models\Conversation;
use Enpii\Assistant\Models\Document;
use Enpii\Assistant\Models\Persona;
use Enpii\Assistant\Models\Tool;
use Enpii\Assistant\Services\Chat\AgentLoop;
use Enpii\Assistant\Services\Rag\DocumentIngestService;
use Enpii\Assistant\Services\SseEmitter;
use Enpii\Assistant\Services\Tools\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AiAssistantController extends Controller
{
    private function qualifiedTable(string $table): string
    {
        $conn = AssistantServiceProvider::$ragConnectionName;

        return ($conn !== null && $conn !== '') ? "{$conn}.{$table}" : $table;
    }

    private function resolveTenantId(Request $request): string
    {
        /** @var TenantContext $tenancy */
        $tenancy = app(TenantContext::class);
        if ($tenancy->isInitialized()) {
            return (string) $tenancy->id();
        }

        if ($request->filled('tenant_id')) {
            return (string) $request->input('tenant_id');
        }

        return '1';
    }

    public function index(ToolRegistry $registry, Request $request, PlatformSettingService $platformSettings): Response
    {
        $configuration = $this->configurationPayload(AiConfiguration::persona());

        $registeredNames = array_map(static fn ($h): string => $h->name(), $registry->all());

        $tools = AiConfiguration::toolQuery()
            ->orderBy('name')
            ->get()
            ->map(fn (Tool $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'description' => $t->description,
                'json_schema' => $t->json_schema,
                'requires_confirmation' => (bool) $t->requires_confirmation,
                'is_active' => (bool) $t->is_active,
                'is_registered' => in_array($t->name, $registeredNames, true),
                'created_at' => optional($t->created_at)->toIso8601String(),
            ]);

        $dbToolNames = $tools->pluck('name')->all();
        $unregisteredHandlers = array_filter(
            $registry->all(),
            static fn ($h) => ! in_array($h->name(), $dbToolNames, true)
        );

        $stats = [
            'application_id' => AiConfiguration::applicationId(),
            'total_tools' => AiConfiguration::toolQuery()->count(),
            'active_tools' => AiConfiguration::toolQuery()->where('is_active', true)->count(),
            'unregistered_code_tools' => count($unregisteredHandlers),
            'total_documents' => Document::query()->count(),
            'total_conversations' => Conversation::query()->count(),
        ];

        $globalAiEnabled = (bool) $platformSettings->get('ai.enabled', true);

        return Inertia::render('Admin/AiAssistant/Index', [
            'configuration' => $configuration,
            'tools' => $tools,
            'stats' => $stats,
            'global_ai_enabled' => $globalAiEnabled,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function configurationPayload(Persona $persona): array
    {
        return [
            'id' => $persona->id,
            'application_id' => (string) $persona->application_id,
            'slug' => $persona->slug,
            'name' => $persona->name,
            'system_prompt' => $persona->system_prompt,
            'is_active' => (bool) $persona->is_active,
            'tool_ids' => $persona->tools()->pluck('ai_tools.id')->all(),
            'updated_at' => optional($persona->updated_at)->toIso8601String(),
        ];
    }

    public function updateConfiguration(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'system_prompt' => ['required', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            'tool_ids' => ['nullable', 'array'],
            'tool_ids.*' => ['string'],
        ]);

        $persona = AiConfiguration::persona();

        $toolIds = $data['tool_ids'] ?? null;
        unset($data['tool_ids']);

        $persona->update([
            'name' => $data['name'],
            'system_prompt' => $data['system_prompt'],
            'is_active' => (bool) ($data['is_active'] ?? $persona->is_active),
            'is_default' => true,
            'application_id' => AiConfiguration::applicationId(),
        ]);

        if ($toolIds !== null) {
            $allowed = AiConfiguration::toolQuery()
                ->whereIn('id', $toolIds)
                ->pluck('id')
                ->all();

            $persona->tools()->sync($allowed);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Konfigurasi AI disimpan.',
            'configuration' => $this->configurationPayload($persona->fresh()),
        ]);
    }

    public function tools(ToolRegistry $registry): JsonResponse
    {
        $registeredNames = array_map(static fn ($h): string => $h->name(), $registry->all());

        $tools = AiConfiguration::toolQuery()
            ->orderBy('name')
            ->get()
            ->map(fn (Tool $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'description' => $t->description,
                'json_schema' => $t->json_schema,
                'requires_confirmation' => (bool) $t->requires_confirmation,
                'is_active' => (bool) $t->is_active,
                'is_registered' => in_array($t->name, $registeredNames, true),
                'created_at' => optional($t->created_at)->toIso8601String(),
            ]);

        return response()->json(['ok' => true, 'tools' => $tools]);
    }

    public function syncTools(ToolRegistry $registry): JsonResponse
    {
        $registered = $registry->all();
        $synced = [];

        foreach ($registered as $handler) {
            // Registry sync only touches THIS application's tools; another app's
            // row with the same name is never read or overwritten.
            $tool = AiConfiguration::toolQuery()->firstOrNew(['name' => $handler->name()]);
            // Package Tool::$fillable predates application_id, so stamp the
            // scope explicitly on every synced (new or existing) row.
            $tool->forceFill([
                'application_id' => AiConfiguration::applicationId(),
                'description' => $handler->description(),
                'json_schema' => $handler->jsonSchema(),
                'requires_confirmation' => $handler->requiresConfirmation(),
            ]);
            $tool->save();
            $synced[] = $tool->name;
        }

        return response()->json(['ok' => true, 'synced' => $synced]);
    }

    public function updateTool(Request $request, string $id): JsonResponse
    {
        $tool = AiConfiguration::toolQuery()->findOrFail($id);

        $data = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'requires_confirmation' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'string'],
        ]);

        $tool->update($data);

        return response()->json(['ok' => true, 'tool' => $tool->fresh()]);
    }

    public function documents(Request $request): JsonResponse
    {
        $query = Document::query();

        if ($request->filled('namespace')) {
            $query->where('namespace', $request->input('namespace'));
        }

        if ($request->filled('search')) {
            $query->where('title', 'like', '%'.$request->input('search').'%');
        }

        $docs = $query->latest()
            ->paginate((int) $request->input('per_page', 20))
            ->through(fn (Document $d) => [
                'id' => $d->id,
                'namespace' => $d->namespace,
                'title' => $d->title,
                'source_type' => $d->source_type,
                'source_url' => $d->source_url,
                'chunk_count' => $d->chunk_count,
                'token_count' => $d->token_count,
                'meta' => $d->meta,
                'created_at' => optional($d->created_at)->toIso8601String(),
            ]);

        return response()->json(['ok' => true, 'documents' => $docs]);
    }

    public function documentDetail(string $id): JsonResponse
    {
        $doc = Document::query()->with('chunks')->findOrFail($id);

        return response()->json(['ok' => true, 'document' => $doc]);
    }

    public function deleteDocument(string $id): JsonResponse
    {
        $doc = Document::query()->findOrFail($id);
        $doc->chunks()->delete();
        $doc->delete();

        return response()->json(['ok' => true]);
    }

    public function uploadDocument(Request $request, DocumentIngestService $ingestService): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:20480', 'mimes:pdf,docx,txt,md,csv'],
            'title' => ['nullable', 'string', 'max:255'],
            'namespace' => ['nullable', 'string', 'max:100'],
        ]);

        $file = $request->file('file');
        $title = $request->input('title', $file->getClientOriginalName());
        $namespace = $request->input('namespace', 'default');
        $tenantId = $this->resolveTenantId($request);

        $doc = $ingestService->ingestUploadedFile(
            file: $file,
            title: $title,
            namespace: $namespace,
            tenantId: $tenantId,
        );

        return response()->json(['ok' => true, 'document_id' => $doc->id, 'chunks' => $doc->chunk_count]);
    }

    public function chatStream(Request $request, AgentLoop $agentLoop, SseEmitter $sse): StreamedResponse
    {
        $request->validate([
            'message' => ['required', 'string'],
            'conversation_id' => ['nullable', 'string'],
        ]);

        $message = (string) $request->input('message');
        $conversationId = $request->input('conversation_id');
        // Admin chat always uses the sole configuration of this application;
        // any client-supplied persona_slug/persona_id is ignored.
        $personaId = AiConfiguration::persona()->id;
        $tenantId = $this->resolveTenantId($request);
        $userId = (string) ($request->user()?->row_id ?? '1');

        return response()->stream(function () use ($agentLoop, $sse, $message, $conversationId, $personaId, $tenantId, $userId): void {
            $sse->init();

            try {
                $agentLoop->run(
                    message: $message,
                    conversationId: $conversationId,
                    personaId: $personaId,
                    tenantId: $tenantId,
                    userId: $userId,
                    onToken: fn (string $token) => $sse->event('token', ['delta' => $token]),
                    onToolStart: fn (string $tool, array $args) => $sse->event('tool_start', ['tool' => $tool, 'args' => $args]),
                    onToolEnd: fn (string $tool, mixed $res) => $sse->event('tool_end', ['tool' => $tool, 'result' => $res]),
                    onDone: fn (string $reply, string $convId) => $sse->event('done', ['reply' => $reply, 'conversation_id' => $convId]),
                    onError: fn (string $err) => $sse->event('error', ['message' => $err]),
                );
            } catch (\Throwable $e) {
                $sse->event('error', ['message' => $e->getMessage()]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $conversations = Conversation::query()
            ->where('tenant_id', $tenantId)
            ->latest('updated_at')
            ->paginate((int) $request->input('per_page', 20))
            ->through(fn (Conversation $c) => [
                'id' => $c->id,
                'title' => $c->title,
                'persona_id' => $c->persona_id,
                'user_id' => $c->user_id,
                'created_at' => optional($c->created_at)->toIso8601String(),
                'updated_at' => optional($c->updated_at)->toIso8601String(),
            ]);

        return response()->json(['ok' => true, 'conversations' => $conversations]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::query();

        if ($request->filled('tenant_id')) {
            $query->where('tenant_id', $request->input('tenant_id'));
        }

        if ($request->filled('tool_name')) {
            $query->where('tool_name', $request->input('tool_name'));
        }

        $logs = $query->latest()
            ->paginate((int) $request->input('per_page', 50))
            ->through(fn (AuditLog $l) => [
                'id' => $l->id,
                'conversation_id' => $l->conversation_id,
                'user_id' => $l->user_id,
                'tenant_id' => $l->tenant_id,
                'tool_name' => $l->tool_name,
                'action_status' => $l->action_status,
                'tokens_used' => $l->tokens_used,
                'duration_ms' => $l->duration_ms,
                'error_message' => $l->error_message,
                'created_at' => optional($l->created_at)->toIso8601String(),
            ]);

        return response()->json(['ok' => true, 'audit_logs' => $logs]);
    }
}
