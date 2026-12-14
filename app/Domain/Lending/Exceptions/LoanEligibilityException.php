<?php

declare(strict_types=1);

namespace App\Domain\Lending\Exceptions;

use RuntimeException;

final class LoanEligibilityException extends RuntimeException
{
    public const MEMBER_HAS_OPEN_LOAN = 'eligibility.member_has_open_loan';

    public const GROUP_HAS_OPEN_LOAN = 'eligibility.group_has_open_loan';

    public const EXTERNAL_BENEFICIARY = 'eligibility.external_beneficiary';

    /**
     * @param  array<int, array<string, mixed>>  $blockers
     */
    public function __construct(
        string $message,
        private readonly string $reasonCode,
        private readonly array $blockers,
    ) {
        parent::__construct($message);
    }

    public static function forReason(string $reasonCode, string $message, array $blockers): self
    {
        return new self($message, $reasonCode, $blockers);
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function blockers(): array
    {
        return $this->blockers;
    }
}
