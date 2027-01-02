<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Models\Platform\Tenant;

final readonly class ControlTenantResolver
{
    public function find(mixed $reference): ?Tenant
    {
        if ($reference instanceof Tenant) {
            return $reference;
        }

        if (! is_string($reference) && ! is_int($reference)) {
            return null;
        }

        $value = trim((string) $reference);
        if ($value === '') {
            return null;
        }

        $tenant = Tenant::query()->where('code', $value)->first();
        if ($tenant !== null) {
            return $tenant;
        }

        $tenant = Tenant::query()->where('public_id', $value)->first();
        if ($tenant !== null) {
            return $tenant;
        }

        if (ctype_digit($value)) {
            return Tenant::query()->where('row_id', (int) $value)->first();
        }

        return null;
    }
}
