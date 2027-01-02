<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Domain\Billing\Services\SubscriptionGateService;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\InvoicePayment;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ControlApiPresenter
{
    public function __construct(
        private SubscriptionGateService $billingGate,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function success(
        mixed $data = null,
        ?string $message = null,
        int $status = 200,
        array $meta = [],
    ): JsonResponse {
        $payload = ['status' => 'success'];

        if ($message !== null && $message !== '') {
            $payload['message'] = $message;
        }

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        $payload['data'] = $data;

        return response()->json($payload, $status);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    public function error(
        string $code,
        string $message,
        int $status,
        array $errors = [],
    ): JsonResponse {
        $payload = [
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return [
            'service' => 'sidbm-control-api',
            'version' => 'v1',
            'status' => 'ok',
            'generated_at' => now()->toIso8601String(),
            'capabilities' => [
                'tenants' => true,
                'subscriptions' => true,
                'license_renewal' => true,
                'invoices' => true,
                'payments' => true,
                'cooperation' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function tenantCore(Tenant $tenant): array
    {
        return [
            'id' => (int) $tenant->row_id,
            'public_id' => (string) $tenant->public_id,
            'code' => (string) $tenant->code,
            'name' => (string) $tenant->name,
            'status' => (string) $tenant->status,
            'timezone' => (string) ($tenant->timezone ?? ''),
            'is_training' => $tenant->isTraining(),
            'district_code' => $tenant->district_code,
            'regency_code' => $tenant->regency_code,
            'regency_name' => $tenant->regency_name,
            'province_code' => $tenant->province_code,
            'province_name' => $tenant->province_name,
            'shard' => $tenant->relationLoaded('placement') ? $tenant->placement?->shard?->code : null,
            'provisioned_at' => $tenant->provisioned_at?->toIso8601String(),
            'suspended_at' => $tenant->suspended_at?->toIso8601String(),
            'created_at' => $tenant->created_at?->toIso8601String(),
            'updated_at' => $tenant->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, License>  $licenses
     * @return array<string, mixed>
     */
    public function tenantSummary(Tenant $tenant, Collection $licenses): array
    {
        $valid = $this->validLicenses($licenses);
        $current = $valid->first() ?? $licenses->first();
        $data = $this->tenantCore($tenant);

        $data['subscription'] = [
            'status' => $this->subscriptionStatus($licenses, $valid),
            'is_active' => $valid->isNotEmpty(),
            'license_count' => $licenses->count(),
            'active_license_count' => $valid->count(),
            'current_expires_at' => $current?->expires_at?->toIso8601String(),
        ];

        return $data;
    }

    /**
     * @param  Collection<int, License>  $licenses
     * @return array<string, mixed>
     */
    public function tenantDetail(Tenant $tenant, Collection $licenses): array
    {
        $subscription = $this->subscription($tenant, $licenses);
        unset($subscription['tenant']);

        $data = $this->tenantCore($tenant);
        $data['metadata'] = is_array($tenant->metadata) ? $tenant->metadata : [];
        $data['licenses'] = $subscription['licenses'];
        $data['subscription'] = $subscription;

        return $data;
    }

    /**
     * @param  Collection<int, License>  $licenses
     * @return array<string, mixed>
     */
    public function subscription(Tenant $tenant, Collection $licenses): array
    {
        $ordered = $licenses
            ->sortByDesc(fn (License $license): int => $license->expires_at?->getTimestamp() ?? 0)
            ->values();
        $valid = $this->validLicenses($ordered);
        $applications = $this->applicationMap($ordered);
        $presentedLicenses = $ordered
            ->map(fn (License $license): array => $this->license($license, $applications))
            ->values()
            ->all();

        return [
            'tenant' => $this->tenantCore($tenant),
            'status' => $this->subscriptionStatus($ordered, $valid),
            'is_active' => $valid->isNotEmpty(),
            'license_count' => $ordered->count(),
            'active_license_count' => $valid->count(),
            'current_license' => $valid->isNotEmpty()
                ? $this->license($valid->first(), $applications)
                : null,
            'licenses' => $presentedLicenses,
            'billing_gate' => $this->billingGate->check((int) $tenant->row_id),
        ];
    }

    /**
     * @param  array<int, object>  $applications
     * @return array<string, mixed>
     */
    public function license(License $license, array $applications = []): array
    {
        $applicationId = $license->application_id !== null ? (int) $license->application_id : null;
        $application = $applicationId !== null ? ($applications[$applicationId] ?? null) : null;

        if ($application === null && $applicationId !== null && $applications === []) {
            $application = $this->applicationMap(collect([$license]))[$applicationId] ?? null;
        }

        $product = $license->relationLoaded('product') ? $license->product : null;
        if ($product === null && $license->product_id !== null) {
            try {
                $product = $license->product()->first();
            } catch (Throwable) {
                $product = null;
            }
        }

        return [
            'id' => (int) $license->row_id,
            'tenant_id' => (int) $license->tenant_id,
            'application_id' => $applicationId,
            'application' => $application !== null ? [
                'id' => (int) $application->id,
                'name' => (string) $application->name,
                'slug' => (string) $application->slug,
                'type' => (string) ($application->type ?? ApplicationSchema::TYPE_BUSINESS_APP),
            ] : null,
            'product_id' => $license->product_id !== null ? (int) $license->product_id : null,
            'product' => $product instanceof LicenseProduct ? [
                'id' => (int) $product->row_id,
                'code' => (string) $product->code,
                'name' => (string) $product->name,
                'currency' => (string) $product->currency,
            ] : null,
            'billing_cycle' => $license->billing_cycle,
            'started_at' => $license->started_at?->toIso8601String(),
            'expires_at' => $license->expires_at?->toIso8601String(),
            'is_active' => (bool) $license->is_active,
            'is_valid' => $license->isValid(),
            'status' => $this->licenseStatus($license),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function invoiceSummary(Invoice $invoice): array
    {
        $tenant = $invoice->relationLoaded('tenant') ? $invoice->tenant : null;

        return [
            'id' => (int) $invoice->row_id,
            'public_id' => (string) $invoice->public_id,
            'number' => (string) $invoice->number,
            'tenant' => $tenant !== null ? [
                'id' => (int) $tenant->row_id,
                'code' => (string) $tenant->code,
                'name' => (string) $tenant->name,
                'status' => (string) $tenant->status,
            ] : null,
            'application_id' => $invoice->application_id !== null ? (int) $invoice->application_id : null,
            'subscription_id' => $invoice->subscription_id !== null ? (int) $invoice->subscription_id : null,
            'purpose' => (string) $invoice->purpose,
            'purpose_label' => $invoice->purposeLabel(),
            'status' => (string) $invoice->status,
            'status_label' => $invoice->statusLabel(),
            'blocks_access' => (bool) $invoice->blocks_access,
            'amount' => (string) $invoice->amount,
            'amount_paid' => (string) $invoice->amount_paid,
            'remaining' => $invoice->remainingAmount(),
            'currency' => (string) $invoice->currency,
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'due_at' => $invoice->due_at?->toDateString(),
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'description' => $invoice->description,
            'is_open' => $invoice->isOpen() && $invoice->status !== 'draft',
            'created_at' => $invoice->created_at?->toIso8601String(),
            'updated_at' => $invoice->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function invoiceDetail(Invoice $invoice): array
    {
        $invoice->loadMissing(['tenant', 'items', 'payments']);
        $data = $this->invoiceSummary($invoice);
        $data['notes'] = $invoice->notes;
        $data['metadata'] = is_array($invoice->metadata) ? $invoice->metadata : [];
        $data['created_by'] = $invoice->created_by !== null ? (int) $invoice->created_by : null;
        $data['items'] = $invoice->items
            ->map(fn (InvoiceItem $item): array => $this->invoiceItem($item))
            ->values()
            ->all();
        $data['payments'] = $invoice->payments
            ->sortByDesc('row_id')
            ->values()
            ->map(fn (InvoicePayment $payment): array => $this->payment($payment))
            ->all();

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function invoiceItem(InvoiceItem $item): array
    {
        return [
            'id' => (int) $item->row_id,
            'public_id' => (string) $item->public_id,
            'type' => (string) $item->type,
            'description' => (string) $item->description,
            'quantity' => (string) $item->quantity,
            'unit' => (string) $item->unit,
            'unit_price' => (string) $item->unit_price,
            'subtotal' => (string) $item->subtotal,
            'application_id' => $item->application_id !== null ? (int) $item->application_id : null,
            'license_id' => $item->license_id !== null ? (int) $item->license_id : null,
            'bundle_id' => $item->bundle_id !== null ? (int) $item->bundle_id : null,
            'billing_cycle' => $item->billing_cycle,
            'period_start' => $item->period_start?->toIso8601String(),
            'period_end' => $item->period_end?->toIso8601String(),
            'metadata' => is_array($item->metadata) ? $item->metadata : [],
            'fulfillment_status' => (string) $item->fulfillment_status,
            'fulfilled_at' => $item->fulfilled_at?->toIso8601String(),
            'is_entitlement' => $item->isEntitlement(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payment(InvoicePayment $payment): array
    {
        return [
            'id' => (int) $payment->row_id,
            'public_id' => (string) $payment->public_id,
            'invoice_id' => (int) $payment->invoice_id,
            'tenant_id' => (int) $payment->tenant_id,
            'method' => (string) $payment->method,
            'status' => (string) $payment->status,
            'amount' => (string) $payment->amount,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'reference' => $payment->reference,
            'notes' => $payment->notes,
            'created_at' => $payment->created_at?->toIso8601String(),
            'updated_at' => $payment->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, License>  $licenses
     * @return Collection<int, License>
     */
    private function validLicenses(Collection $licenses): Collection
    {
        return $licenses
            ->filter(fn (License $license): bool => $license->isValid()
                && ! ApplicationSchema::isPlatformServiceApplicationId(
                    $license->application_id !== null ? (int) $license->application_id : null,
                ))
            ->values();
    }

    /**
     * @param  Collection<int, License>  $licenses
     * @param  Collection<int, License>  $valid
     */
    private function subscriptionStatus(Collection $licenses, Collection $valid): string
    {
        if ($valid->isNotEmpty()) {
            return 'active';
        }

        if ($licenses->contains(fn (License $license): bool => (bool) $license->is_active
            && $license->expires_at !== null
            && ! $license->expires_at->isFuture())) {
            return 'expired';
        }

        if ($licenses->isNotEmpty() && $licenses->every(fn (License $license): bool => ! $license->is_active)) {
            return 'revoked';
        }

        return 'inactive';
    }

    private function licenseStatus(License $license): string
    {
        if (! $license->is_active) {
            return License::STATUS_REVOKED;
        }

        return $license->isValid() ? License::STATUS_ACTIVE : License::STATUS_EXPIRED;
    }

    /**
     * @param  Collection<int, License>  $licenses
     * @return array<int, object>
     */
    private function applicationMap(Collection $licenses): array
    {
        $ids = $licenses
            ->pluck('application_id')
            ->filter(fn (mixed $id): bool => $id !== null)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($ids === [] || ! ApplicationSchema::hasApplicationsTable()) {
            return [];
        }

        try {
            $columns = ['id', 'name', 'slug'];
            if (ApplicationSchema::hasApplicationTypeColumn()) {
                $columns[] = 'type';
            }

            $rows = DB::connection(ApplicationSchema::connection())
                ->table('applications')
                ->whereIn('id', $ids)
                ->get($columns);
        } catch (Throwable) {
            return [];
        }

        $mapped = [];
        foreach ($rows as $row) {
            $mapped[(int) $row->id] = $row;
        }

        return $mapped;
    }
}
