<?php

declare(strict_types=1);

namespace App\Assistant;

use Enpii\Assistant\Models\Persona;
use Enpii\Assistant\Models\Tool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Single source of truth for the ONE AI configuration of this application.
 *
 * Configuration data (persona/system prompt/tool selection) is scoped by
 * `application_id` (stable, from config/assistant.php) — never by tenant.
 * Usage data (conversations/messages/tool executions) stays tenant-scoped.
 */
final class AiConfiguration
{
    public const DEFAULT_SLUG = 'sidbm-assistant';

    public static function applicationId(): string
    {
        $configured = trim((string) config('assistant.application_id', ''));

        return $configured !== '' ? $configured : 'sidbm';
    }

    /**
     * @return Builder<Persona>
     */
    public static function personaQuery(): Builder
    {
        $query = Persona::query();

        // Configuration tables are application-scoped; a deployment that has not
        // run the consolidation migration yet (only in tests/tools that bypass
        // migrations) cannot be filtered by a missing column.
        if (self::hasApplicationColumn('ai_personas')) {
            $query->where('application_id', self::applicationId());
        }

        return $query;
    }

    private static function hasApplicationColumn(string $table): bool
    {
        try {
            return Schema::connection(self::connectionName())->hasColumn($table, 'application_id');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return Builder<Tool>
     */
    public static function toolQuery(): Builder
    {
        $query = Tool::query();

        if (self::hasApplicationColumn('ai_tools')) {
            $query->where('application_id', self::applicationId());
        }

        return $query;
    }

    public static function connectionName(): ?string
    {
        try {
            return (new Persona)->getConnectionName();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function persona(): Persona
    {
        return self::personaQuery()->first() ?? self::create();
    }

    public static function create(): Persona
    {
        // slug stays GLOBALLY unique (package set by reference): unique(application_id, slug).
        $slug = self::DEFAULT_SLUG.'-'.Str::lower(Str::random(6));

        // Package model $fillable predates application_id; fill it explicitly so
        // the sole configuration is always stamped with the current application.
        return Persona::query()->forceCreate([
            'application_id' => self::applicationId(),
            'slug' => $slug,
            'name' => 'Asisten SIDBM',
            'system_prompt' => (string) config('assistant.system_prompt', ''),
            'is_default' => true,
            'is_active' => true,
        ]);
    }
}
