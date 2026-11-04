<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Features\Services\FeatureAccessService;
use App\Http\Requests\Admin\StoreInvoiceRequest;
use App\Models\Platform\Bundle;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Services\Admin\AuditLogger;
use App\Services\Billing\InvoiceEmailService;
use App\Services\Billing\InvoiceService;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class InvoiceController
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $perPage = in_array((int) $request->query('per_page'), [15, 30, 50, 100], true)
            ? (int) $request->query('per_page')
            : 15;
        $sort = in_array($request->query('sort'), ['number', 'due_at', 'amount', 'status', 'issued_at'], true)
            ? (string) $request->query('sort')
            : 'row_id';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        $invoices = Invoice::query()
            ->with('tenant:row_id,name,code')
            ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('number', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhereHas('tenant', fn ($t) => $t
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%"))))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->orderBy($sort, $direction)
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (Invoice $invoice): array => [
                'row_id' => $invoice->row_id,
                'number' => $invoice->number,
                'purpose' => $invoice->purpose,
                'status' => $invoice->status,
                'blocks_access' => (bool) $invoice->blocks_access,
                'amount' => $invoice->amount,
                'amount_paid' => $invoice->amount_paid,
                'currency' => $invoice->currency,
                'due_at' => $invoice->due_at?->toDateString(),
                'issued_at' => $invoice->issued_at?->toDateTimeString(),
                'description' => $invoice->description,
                'tenant' => $invoice->tenant?->only(['row_id', 'name', 'code']),
            ]);

        return Inertia::render('Admin/Invoices/Index', compact('invoices', 'search', 'status', 'perPage', 'sort', 'direction'));
    }

    public function create(Request $request): Response
    {
        $tenantId = $request->query('tenant_id');

        return Inertia::render('Admin/Invoices/Create', [
            'tenants' => Tenant::query()->orderBy('name')->get(['row_id', 'code', 'name']),
            'selected_tenant_id' => $tenantId ? (int) $tenantId : null,
            'catalog' => $this->catalog(),
            'selected_tenant_entitlements' => $tenantId ? $this->tenantEntitlementSummary((int) $tenantId) : null,
            'item_types' => $this->itemTypes(),
        ]);
    }

    public function store(StoreInvoiceRequest $request, InvoiceService $invoices): RedirectResponse
    {
        $data = $request->validated();
        $tenant = Tenant::query()->findOrFail($data['tenant_id']);
        $invoice = $invoices->create($tenant, $data, $request->user());

        return to_route('admin.invoices.show', $invoice)->with('success', 'Invoice diterbitkan.');
    }

    public function show(Invoice $invoice): Response
    {
        $invoice->load([
            'tenant:row_id,code,name',
            'payments' => fn ($q) => $q->latest('row_id'),
            'creator:row_id,name',
            'items',
        ]);

        return Inertia::render('Admin/Invoices/Show', [
            'invoice' => [
                'row_id' => $invoice->row_id,
                'public_id' => $invoice->public_id,
                'number' => $invoice->number,
                'purpose' => $invoice->purpose,
                'status' => $invoice->status,
                'blocks_access' => (bool) $invoice->blocks_access,
                'amount' => $invoice->amount,
                'amount_paid' => $invoice->amount_paid,
                'remaining' => $invoice->remainingAmount(),
                'currency' => $invoice->currency,
                'description' => $invoice->description,
                'notes' => $invoice->notes,
                'issued_at' => $invoice->issued_at?->toDateTimeString(),
                'due_at' => $invoice->due_at?->toDateString(),
                'paid_at' => $invoice->paid_at?->toDateTimeString(),
                'tenant' => $invoice->tenant?->only(['row_id', 'code', 'name']),
                'subscription' => null,
                'creator' => $invoice->creator?->only(['name']),
                'is_open' => $invoice->isOpen() && $invoice->status !== 'draft',
                'purpose_label' => $invoice->purposeLabel(),
                'status_label' => $invoice->statusLabel(),
                'formatted_amount' => $invoice->formattedAmount(),
                'legacy_label' => $invoice->metadata['legacy_label'] ?? null,
            ],
            'items' => $invoice->items->map(fn (InvoiceItem $item): array => $this->itemProps($item))->values(),
            'entitlements' => $this->tenantEntitlementSummary((int) $invoice->tenant_id),
            'payments' => $invoice->payments->map(fn ($p) => [
                'row_id' => $p->row_id,
                'method' => $p->method,
                'status' => $p->status,
                'amount' => $p->amount,
                'paid_at' => $p->paid_at?->toDateTimeString(),
                'reference' => $p->reference,
                'tripay_reference' => $p->tripay_reference,
                'tripay_checkout_url' => $p->tripay_checkout_url,
                'notes' => $p->notes,
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemProps(InvoiceItem $item): array
    {
        return [
            'row_id' => $item->row_id,
            'type' => $item->type,
            'description' => $item->description,
            'quantity' => $item->quantity,
            'unit' => $item->unit,
            'unit_price' => $item->unit_price,
            'subtotal' => $item->subtotal,
            'application_id' => $item->application_id,
            'license_id' => $item->license_id,
            'bundle_id' => $item->bundle_id,
            'billing_cycle' => $item->billing_cycle,
            'period_start' => $item->period_start?->toDateTimeString(),
            'period_end' => $item->period_end?->toDateTimeString(),
            'metadata' => $item->metadata ?? [],
            'fulfillment_status' => $item->fulfillment_status,
            'fulfilled_at' => $item->fulfilled_at?->toDateTimeString(),
            'is_entitlement' => $item->isEntitlement(),
        ];
    }

    /**
     * Katalog produk lisensi + bundle add-on aplikasi ini.
     *
     * @return array<string, mixed>
     */
    private function catalog(): array
    {
        $applicationId = ApplicationSchema::representationIdForCurrentApp();
        $slug = (string) config('billing.application_slug', 'sidbm');

        // Hanya PRODUK BERBAYAR (`business_app`) yang boleh jadi opsi.
        // Fasilitas platform (admin/holding/website) tidak pernah dijual.
        $billableApplicationIds = array_map(
            static fn (array $application): int => $application['id'],
            ApplicationSchema::activeBusinessApplications(),
        );
        $isBillable = $applicationId !== null && in_array($applicationId, $billableApplicationIds, true);

        $products = LicenseProduct::query()
            ->active()
            ->when($applicationId !== null, fn ($q) => $q->where(fn ($inner) => $inner
                ->where('application_id', $applicationId)
                ->orWhereNull('application_id')))
            ->when(! $isBillable, fn ($q) => $q->whereRaw('1 = 0'))
            ->orderBy('name')
            ->get()
            ->map(fn (LicenseProduct $product): array => [
                'row_id' => $product->row_id,
                'application_id' => $product->application_id,
                'code' => $product->code,
                'name' => $product->name,
                'initial_fee' => $product->initial_fee,
                'monthly_renewal_price' => $product->monthly_renewal_price,
                'annual_renewal_price' => $product->annual_renewal_price,
                'base_whatsapp_message_quota' => $product->base_whatsapp_message_quota,
                'base_whatsapp_instance_limit' => $product->base_whatsapp_instance_limit,
                'currency' => $product->currency,
            ])
            ->values()
            ->all();

        $bundles = Bundle::query()
            ->active()
            ->when($applicationId !== null, fn ($q) => $q->where(fn ($inner) => $inner
                ->where('application_id', $applicationId)
                ->orWhereNull('application_id')))
            ->when($slug !== 'sidbm', fn ($q) => $q->where('kind', Bundle::KIND_AI))
            ->orderBy('kind')
            ->orderBy('name')
            ->get()
            ->map(fn (Bundle $bundle): array => [
                'row_id' => $bundle->row_id,
                'application_id' => $bundle->application_id,
                'code' => $bundle->code,
                'name' => $bundle->name,
                'kind' => $bundle->kind,
                'billing_cycle' => $bundle->cycle(),
                'message_quota' => $bundle->messageCapacityPerUnit(),
                'instance_limit' => $bundle->instanceCapacityPerUnit(),
                'quota_period' => $bundle->quota_period,
                'price_amount' => $bundle->price_amount,
                'currency' => $bundle->currency,
                'validity_days' => $bundle->validity_days,
            ])
            ->values()
            ->all();

        return [
            'application_id' => $applicationId,
            'application_slug' => $slug,
            'whatsapp_available' => $slug === 'sidbm',
            'license_products' => $products,
            'bundles' => $bundles,
            'licenses' => License::query()
                ->where('is_active', true)
                ->orderByDesc('row_id')
                ->get(['row_id', 'tenant_id', 'application_id', 'product_id', 'billing_cycle', 'expires_at'])
                ->map(fn (License $license): array => [
                    'row_id' => $license->row_id,
                    'tenant_id' => $license->tenant_id,
                    'application_id' => $license->application_id,
                    'product_id' => $license->product_id,
                    'billing_cycle' => $license->billing_cycle,
                    'expires_at' => $license->expires_at?->toDateTimeString(),
                    'is_valid' => $license->isValid(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Lisensi & bundle aktif + kapasitas efektif WhatsApp tenant.
     *
     * @return array<string, mixed>
     */
    private function tenantEntitlementSummary(int $tenantId): array
    {
        /** @var FeatureAccessService $features */
        $features = app(FeatureAccessService::class);
        $features->flush();

        $license = $features->activeLicense($tenantId);

        return [
            'license' => $license === null ? null : [
                'row_id' => $license->row_id,
                'application_id' => $license->application_id,
                'product_id' => $license->product_id,
                'billing_cycle' => $license->billing_cycle,
                'started_at' => $license->started_at?->toDateTimeString(),
                'expires_at' => $license->expires_at?->toDateTimeString(),
                'is_valid' => $license->isValid(),
            ],
            'bundles' => $features->activeBundles($tenantId),
            'whatsapp' => $features->whatsappCapacity($tenantId),
        ];
    }

    /**
     * @return list<array{value:string,label:string,group:string}>
     */
    private function itemTypes(): array
    {
        $labels = [
            InvoiceItem::TYPE_LICENSE_PURCHASE => 'Pembelian Lisensi',
            InvoiceItem::TYPE_LICENSE_RENEWAL => 'Perpanjangan Lisensi',
            InvoiceItem::TYPE_AI_BUNDLE => 'Add-on AI',
            InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON => 'Add-on Kuota Pesan WhatsApp',
            InvoiceItem::TYPE_WHATSAPP_INSTANCE_ADDON => 'Add-on Instance WhatsApp',
            InvoiceItem::TYPE_TRAINING => 'Pelatihan',
            InvoiceItem::TYPE_IMPLEMENTATION => 'Implementasi',
            InvoiceItem::TYPE_DATA_MIGRATION => 'Migrasi Data',
            InvoiceItem::TYPE_SUPPORT => 'Dukungan',
            InvoiceItem::TYPE_CUSTOM_DEVELOPMENT => 'Pengembangan Custom',
            InvoiceItem::TYPE_MAINTENANCE => 'Pemeliharaan',
            InvoiceItem::TYPE_OTHER => 'Lainnya',
        ];

        $rows = [];
        foreach ($labels as $value => $label) {
            $rows[] = [
                'value' => $value,
                'label' => $label,
                'group' => in_array($value, InvoiceItem::ENTITLEMENT_TYPES, true) ? 'Entitlement' : 'Jasa',
            ];
        }

        return $rows;
    }

    public function sendEmail(Request $request, Invoice $invoice, InvoiceEmailService $emails): RedirectResponse
    {
        $request->validate([
            'recipient' => ['nullable', 'email', 'max:190'],
        ]);

        $recipient = $request->input('recipient');
        $result = $emails->sendInvoice($invoice, is_string($recipient) && $recipient !== '' ? $recipient : null);

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function void(Invoice $invoice, InvoiceService $invoices, AuditLogger $audit): RedirectResponse
    {
        $invoices->void($invoice);

        $audit->record(
            'invoice.void',
            $invoice->tenant,
            Invoice::class,
            $invoice->row_id,
            sprintf('Invoice [%s] dibatalkan.', $invoice->number),
            ['amount' => (float) $invoice->amount],
        );

        return back()->with('success', 'Invoice dibatalkan.');
    }

    public function toggleBlocking(Invoice $invoice, AuditLogger $audit): RedirectResponse
    {
        $invoice->blocks_access = ! $invoice->blocks_access;
        $invoice->save();

        $statusText = $invoice->blocks_access ? 'diaktifkan (akses tenant diblokir sampai lunas)' : 'dinonaktifkan';

        $audit->record(
            'invoice.toggle_blocking',
            $invoice->tenant,
            Invoice::class,
            $invoice->row_id,
            sprintf('Blokir akses invoice [%s] %s.', $invoice->number, $statusText),
            ['blocks_access' => (bool) $invoice->blocks_access],
        );

        return back()->with('success', "Opsi blokir akses invoice {$invoice->number} {$statusText}.");
    }
}
