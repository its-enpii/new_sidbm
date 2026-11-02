<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

/**
 * Outcome of copying one platform tenant into a shard `tenant_registry`.
 */
final readonly class RegistrySyncResult
{
    public function __construct(
        public int $tenantId,
        public bool $created,
        public bool $repairedLegacy,
    ) {}
}
