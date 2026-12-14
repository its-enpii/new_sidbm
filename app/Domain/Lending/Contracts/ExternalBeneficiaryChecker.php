<?php

declare(strict_types=1);

namespace App\Domain\Lending\Contracts;

use App\Domain\Lending\Models\Loan;

interface ExternalBeneficiaryChecker
{
    /**
     * Return external beneficiary blockers for the loan.
     *
     * Each blocker follows the LoanEligibilityGuard payload shape and should use
     * the `external` type. The default implementation is intentionally a no-op.
     *
     * @return array<int, array<string, mixed>>
     */
    public function check(Loan $loan): array;
}
