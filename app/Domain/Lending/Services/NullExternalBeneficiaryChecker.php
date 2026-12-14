<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services;

use App\Domain\Lending\Contracts\ExternalBeneficiaryChecker;
use App\Domain\Lending\Models\Loan;

/**
 * Legacy parity for cross-district beneficiary checks is intentionally deferred.
 *
 * The current shard has no path to another tenant/district's loan data. Do not
 * invent a cross-tenant table: item (2) waits for owner direction on the source
 * of truth for external beneficiary membership.
 */
final class NullExternalBeneficiaryChecker implements ExternalBeneficiaryChecker
{
    public function check(Loan $loan): array
    {
        return [];
    }
}
