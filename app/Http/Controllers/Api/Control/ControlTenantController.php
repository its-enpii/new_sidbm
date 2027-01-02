<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Control;

use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Services\Control\ControlApiPresenter;
use App\Services\Control\ControlLicenseRenewalService;
use App\Services\Control\ControlTenantResolver;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ControlTenantController
{
    public function __construct(
        private ControlTenantResolver $tenants,
        private ControlApiPresenter $presenter,
        private ControlLicenseRenewalService $renewals,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Tenant::query()
            ->with(['placement.shard'])
            ->orderBy('name');

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $statuses = array_values(array_filter(array_map('trim', explode(',', $status))));
            if ($statuses !== []) {
                $query->whereIn('status', $statuses);
            }
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($inner) use ($search): void {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('public_id', 'like', "%{$search}%");
            });
        }

        if ($request->filled('application_id')) {
            $applicationId = (int) $request->query('application_id');
            $query->whereIn(
                'row_id',
                License::query()
                    ->where('application_id', $applicationId)
                    ->select('tenant_id'),
            );
        }

        $hasActiveLicense = filter_var(
            $request->query('has_active_license'),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE,
        );

        if ($hasActiveLicense !== null && $request->filled('has_active_license')) {
            $platformServiceCache = [];
            $activeTenantIds = License::query()
                ->where('is_active', true)
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', now())
                ->get(['tenant_id', 'application_id'])
                ->filter(function (License $license) use (&$platformServiceCache): bool {
                    $applicationId = $license->application_id !== null ? (int) $license->application_id : null;
                    if ($applicationId === null) {
                        return true;
                    }

                    if (! array_key_exists($applicationId, $platformServiceCache)) {
                        $platformServiceCache[$applicationId] = ApplicationSchema::isPlatformServiceApplicationId($applicationId);
                    }

                    return ! $platformServiceCache[$applicationId];
                })
                ->pluck('tenant_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $hasActiveLicense
                ? $query->whereIn('row_id', $activeTenantIds)
                : $query->whereNotIn('row_id', $activeTenantIds);
        }

        $tenants = $query->get();
        $licenses = $this->licensesForTenants($tenants->pluck('row_id')->map(fn ($id): int => (int) $id)->all());
        $data = $tenants
            ->map(fn (Tenant $tenant): array => $this->presenter->tenantSummary(
                $tenant,
                $licenses->get((int) $tenant->row_id, collect()),
            ))
            ->values()
            ->all();

        return $this->presenter->success($data, null, 200, [
            'total' => count($data),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    public function show(string $tenant): JsonResponse
    {
        $resolved = $this->tenants->find($tenant);
        if ($resolved === null) {
            return $this->tenantNotFound();
        }

        $resolved->loadMissing(['placement.shard']);

        return $this->presenter->success(
            $this->presenter->tenantDetail($resolved, $this->licensesForTenant($resolved)),
        );
    }

    public function subscription(string $tenant): JsonResponse
    {
        $resolved = $this->tenants->find($tenant);
        if ($resolved === null) {
            return $this->tenantNotFound();
        }

        $resolved->loadMissing(['placement.shard']);

        return $this->presenter->success(
            $this->presenter->subscription($resolved, $this->licensesForTenant($resolved)),
        );
    }

    public function renewLicense(Request $request, string $tenant): JsonResponse
    {
        $resolved = $this->tenants->find($tenant);
        if ($resolved === null) {
            return $this->tenantNotFound();
        }

        $input = $request->all();
        if (($input['billing_cycle'] ?? null) === null && isset($input['cycle'])) {
            $input['billing_cycle'] = $input['cycle'];
        }
        if (($input['periods'] ?? null) === null) {
            if (isset($input['cycles'])) {
                $input['periods'] = $input['cycles'];
            } elseif (isset($input['period'])) {
                $input['periods'] = $input['period'];
            }
        }

        $validator = Validator::make($input, [
            'license_id' => ['nullable', 'integer', 'min:1'],
            'application_id' => ['nullable', 'integer', 'min:1'],
            'billing_cycle' => ['nullable', Rule::in(LicenseProduct::CYCLES)],
            'periods' => ['nullable', 'integer', 'min:1', 'max:60'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'billing_cycle.in' => 'Siklus harus monthly atau annual.',
            'periods.integer' => 'Jumlah periode harus berupa bilangan bulat.',
            'periods.min' => 'Jumlah periode minimal 1.',
            'periods.max' => 'Jumlah periode maksimal 60.',
        ]);

        if ($validator->fails()) {
            return $this->presenter->error(
                'CONTROL_VALIDATION_FAILED',
                'Data perpanjangan lisensi tidak valid.',
                422,
                $validator->errors()->toArray(),
            );
        }

        try {
            $result = $this->renewals->renew($resolved, $validator->validated());
        } catch (NotFoundHttpException $e) {
            return $this->presenter->error(
                'LICENSE_NOT_FOUND',
                $e->getMessage() !== '' ? $e->getMessage() : 'Lisensi tenant tidak ditemukan.',
                404,
            );
        } catch (InvalidArgumentException $e) {
            return $this->presenter->error(
                'LICENSE_RENEWAL_REJECTED',
                $e->getMessage(),
                422,
            );
        }

        $data = $this->presenter->license($result['license']);
        $data['renewed_from'] = $result['renewed_from'];
        $data['periods'] = $result['periods'];

        return $this->presenter->success(
            $data,
            'Lisensi diperpanjang.',
            200,
            [
                'tenant_id' => (int) $resolved->row_id,
                'tenant_code' => (string) $resolved->code,
            ],
        );
    }

    /**
     * @return Collection<int, License>
     */
    private function licensesForTenant(Tenant $tenant): Collection
    {
        return License::query()
            ->with('product')
            ->where('tenant_id', (int) $tenant->row_id)
            ->orderByDesc('expires_at')
            ->orderByDesc('row_id')
            ->get();
    }

    /**
     * @param  list<int>  $tenantIds
     * @return Collection<int, Collection<int, License>>
     */
    private function licensesForTenants(array $tenantIds): Collection
    {
        if ($tenantIds === []) {
            return collect();
        }

        return License::query()
            ->with('product')
            ->whereIn('tenant_id', $tenantIds)
            ->orderByDesc('expires_at')
            ->orderByDesc('row_id')
            ->get()
            ->groupBy('tenant_id');
    }

    private function tenantNotFound(): JsonResponse
    {
        return $this->presenter->error(
            'TENANT_NOT_FOUND',
            'Tenant tidak ditemukan.',
            404,
        );
    }
}
