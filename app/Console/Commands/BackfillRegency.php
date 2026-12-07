<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Tenancy\Services\RegencyLocationResolver;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

final class BackfillRegency extends Command
{
    use ConfirmableTrait;

    protected $signature = 'tenancy:backfill-regency {--force : Run in production}';

    protected $description = 'Backfill tenant and shard region metadata without provisioning or renaming databases.';

    public function handle(RegencyLocationResolver $locations): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $tenantsUpdated = 0;
        $shardsUpdated = 0;

        Tenant::query()->orderBy('row_id')->chunkById(100, function ($tenants) use ($locations, &$tenantsUpdated): void {
            foreach ($tenants as $tenant) {
                $district = (string) $tenant->district_code;
                if (! preg_match('/\A[0-9]{6}\z/', $district)) {
                    continue;
                }

                $regency = (string) $tenant->regency_code;
                $regencyCode = $regency === '' || str_contains($regency, '.') ? substr($district, 0, 4) : $regency;

                if ($regency === $regencyCode
                    && $tenant->province_code === substr($district, 0, 2)
                    && $tenant->province_name !== null
                    && $tenant->regency_name !== null) {
                    continue;
                }

                $tenant->forceFill($locations->fromRegency($regencyCode));
                if ($tenant->isDirty()) {
                    $tenant->save();
                    $tenantsUpdated++;
                }
            }
        }, 'row_id');

        DatabaseShard::query()->where(function ($query): void {
            $query->whereNull('regency_code')->orWhere('regency_code', 'like', '%.%');
        })->orderBy('row_id')->chunkById(100, function ($shards) use ($locations, &$shardsUpdated): void {
            foreach ($shards as $shard) {
                $placement = $shard->placements()->with('tenant')->orderBy('row_id')->get()
                    ->first(fn ($placement): bool => preg_match('/\A[0-9]{2}\.?[0-9]{2}\z/', (string) $placement->tenant?->regency_code) === 1);

                if ($placement === null) {
                    continue;
                }

                $shard->forceFill($locations->fromRegency((string) $placement->tenant->regency_code));
                if ($shard->isDirty()) {
                    $shard->save();
                    $shardsUpdated++;
                }
            }
        }, 'row_id');

        $this->info("tenants_updated={$tenantsUpdated} shards_updated={$shardsUpdated}");

        return self::SUCCESS;
    }
}
