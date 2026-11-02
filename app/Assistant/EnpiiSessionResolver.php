<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Tenancy\TenantContext;
use Enpii\Assistant\Contracts\SessionResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves the current HTTP request into the assistant session context.
 *
 * - tenant_id  → TenantContext::id() (usage data stays tenant-scoped)
 * - external_user_id → authenticated user row_id (Auth::user() / impersonated)
 * - persona_slug → ALWAYS the sole persona of this application. A request
 *   `persona_slug` is ignored: SIDBM has exactly one AI configuration and
 *   never one persona per tenant/client.
 */
final class EnpiiSessionResolver implements SessionResolver
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Request $request,
    ) {}

    public function resolve(): array
    {
        $user = $this->request->user();
        $externalUserId = $user !== null
            ? (string) ($user->row_id ?? $user->id ?? '')
            : (string) ($this->request->attributes->get('impersonated_user_id') ?? 'guest');

        return [
            'tenant_id' => (string) $this->tenant->id(),
            'external_user_id' => $externalUserId,
            'persona_slug' => $this->solePersonaSlug(),
        ];
    }

    private function solePersonaSlug(): ?string
    {
        try {
            $applicationId = AiConfiguration::applicationId();

            // The sole persona of the current application, regardless of
            // is_active: selection must be stable and never fall back to
            // another application's persona.
            $query = DB::connection(AiConfiguration::connectionName())
                ->table('ai_personas');

            if (Schema::connection(AiConfiguration::connectionName())->hasColumn('ai_personas', 'application_id')) {
                $query->where('application_id', $applicationId);
            }

            $slug = $query->orderByDesc('is_default')->orderBy('created_at')->value('slug');

            if ($slug === null) {
                $slug = AiConfiguration::create()->slug;
            }

            return (string) $slug;
        } catch (\Throwable) {
            return null;
        }
    }
}
