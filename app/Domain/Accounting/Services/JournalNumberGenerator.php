<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services;

use App\Tenancy\Services\TenantSequenceService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final readonly class JournalNumberGenerator
{
    public function __construct(
        private TenantSequenceService $sequenceService,
        private TenantContext $context,
    ) {}

    public function next(DateTimeInterface|string $date): string
    {
        $prefix = CarbonImmutable::parse($date)->format('y');

        do {
            $sequence = $this->sequenceService->next('journal_number:'.$prefix);
            $number = $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        } while (DB::connection((string) config('tenancy.tenant_connection', 'tenant'))
            ->table('journal_entries')
            ->where('tenant_id', $this->context->id())
            ->where('journal_number', $number)
            ->exists());

        return $number;
    }
}
