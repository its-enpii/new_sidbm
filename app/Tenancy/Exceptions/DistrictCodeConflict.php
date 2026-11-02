<?php

declare(strict_types=1);

namespace App\Tenancy\Exceptions;

use RuntimeException;

/**
 * Thrown when a district_code is requested for a tenant but
 * `tenants.uq_tenants_district_code` (UNIQUE) already assigns it elsewhere.
 *
 * Callers (e.g. bootstrap-local) catch this to print a clear, actionable
 * message instead of a raw SQLSTATE[23000] stack trace.
 */
final class DistrictCodeConflict extends RuntimeException
{
    public static function for(string $districtCode, ?string $holderCode, ?int $holderRowId): self
    {
        $holder = $holderCode !== null
            ? " (dipakai tenant [{$holderCode}]".($holderRowId !== null ? ", row_id={$holderRowId}" : '').')'
            : '';

        return new self(
            "district_code [{$districtCode}] sudah dipakai tenant lain{$holder}. "
            .'Gunakan kode distrik lain atau --tenant yang berbeda.',
        );
    }
}
