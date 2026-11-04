<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Domain\Features\Services\FeatureAccessService;
use App\Models\Platform\Bundle;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceEntitlementEvent;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\TenantBundle;
use App\Services\Platform\PlatformServiceEntitlementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SATU-SATUNYA hook finalisasi hak akses setelah invoice lunas — dipanggil
 * dari `InvoiceService::refreshStatus()` sehingga berlaku untuk pembayaran
 * manual maupun semua callback gateway (Tripay/Duitku/Xendit).
 *
 * Idempoten per item via ledger `invoice_entitlement_events` (unique
 * `invoice_item_id`); retry callback tidak menerapkan ulang. Event hanya
 * ditulis setelah efek samping sukses, dan kegagalan me-rollback item
 * (status tetap pending) agar retry gateway benar-benar menerapkan ulang.
 *
 * Aturan:
 *  - `license_purchase`          → aktifkan SATU lisensi tenant+aplikasi;
 *                                  kapasitas WA bawaan dari produk.
 *  - `license_renewal`           → perpanjang dari max(expires_at, now)
 *                                  (+1 bulan / +1 tahun).
 *  - `ai_bundle`                 → bundle AI aktif sampai akhir lisensi.
 *  - `whatsapp_message_addon`    → tambah kuota pesan (quantity × message_quota)
 *                                  sampai akhir lisensi.
 *  - `whatsapp_instance_addon`   → tambah instance (quantity × instance_limit)
 *                                  sampai akhir lisensi.
 *  - item jasa                   → tidak mengubah entitlement.
 */
final readonly class InvoiceEntitlementFinalizer
{
    public function __construct(
        private FeatureAccessService $features,
        private PlatformServiceEntitlementService $platformServices,
    ) {}

    public function finalize(Invoice $invoice): void
    {
        if ((string) $invoice->status !== 'paid') {
            return;
        }

        DB::connection('platform')->transaction(function () use ($invoice): void {
            $invoice = Invoice::query()->lockForUpdate()->find($invoice->row_id);
            if ($invoice === null || (string) $invoice->status !== 'paid') {
                return;
            }

            $items = InvoiceItem::query()
                ->where('invoice_id', $invoice->row_id)
                ->orderBy('row_id')
                ->get();

            foreach ($items as $item) {
                $this->applyItem($invoice, $item);
            }
        });

        $this->features->flush();
    }

    /**
     * Satu item = satu event. Semua efek samping item dijalankan lebih dulu
     * dalam transaksi yang sama; event baru ditulis SETELAH sukses. Kegagalan
     * dilempar ulang (rollback) agar callback/job bisa retry — tidak ada
     * ledger `skipped=error` yang membuat kegagalan tampak "sudah diterapkan".
     */
    private function applyItem(Invoice $invoice, InvoiceItem $item): void
    {
        if (! $item->isEntitlement()) {
            $this->mark($item, InvoiceItem::FULFILLMENT_NOT_APPLICABLE);

            return;
        }

        if (InvoiceEntitlementEvent::query()->where('invoice_item_id', $item->row_id)->exists()) {
            $this->mark($item, InvoiceItem::FULFILLMENT_APPLIED);

            return;
        }

        $result = match ($item->type) {
            InvoiceItem::TYPE_LICENSE_PURCHASE => $this->applyPurchase($invoice, $item),
            InvoiceItem::TYPE_LICENSE_RENEWAL => $this->applyRenewal($invoice, $item),
            InvoiceItem::TYPE_AI_BUNDLE => $this->applyAiBundle($invoice, $item),
            InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON => $this->applyWhatsappAddon($invoice, $item, Bundle::KIND_WHATSAPP_MESSAGES),
            InvoiceItem::TYPE_WHATSAPP_INSTANCE_ADDON => $this->applyWhatsappAddon($invoice, $item, Bundle::KIND_WHATSAPP_INSTANCES),
            default => ['skipped' => 'unsupported_type'],
        };

        try {
            InvoiceEntitlementEvent::query()->create([
                'public_id' => (string) Str::ulid(),
                'invoice_id' => $invoice->row_id,
                'invoice_item_id' => $item->row_id,
                'event' => (string) $item->type,
                'payload' => $result,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Race callback paralel: event milik pihak lain menang. Aman hanya
            // bila baris sudah benar-benar ada; selain itu tetap gagal.
            if (! InvoiceEntitlementEvent::query()->where('invoice_item_id', $item->row_id)->exists()) {
                throw $e;
            }

            $this->mark($item, InvoiceItem::FULFILLMENT_APPLIED);

            return;
        }

        $this->mark($item, isset($result['skipped']) ? InvoiceItem::FULFILLMENT_SKIPPED : InvoiceItem::FULFILLMENT_APPLIED);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyPurchase(Invoice $invoice, InvoiceItem $item): array
    {
        $license = $this->licenseFor($invoice, $item);
        $product = $this->productFor($item);
        $cycle = $this->cycleFor($item);
        $start = CarbonImmutable::now();

        // Pembelian tidak pernah menambah siklus kedua pada lisensi yang sudah
        // aktif (satu siklus per pembelian; perpanjangan lewat renewal).
        $expiry = $license->expires_at !== null && $license->expires_at->isFuture()
            ? CarbonImmutable::parse($license->expires_at)
            : $this->addCycle($license->expires_at !== null ? CarbonImmutable::parse($license->expires_at) : $start, $cycle);

        $license->forceFill([
            'product_id' => $license->product_id ?? $product?->row_id,
            'billing_cycle' => $cycle,
            'application_id' => $license->application_id ?? $item->application_id,
            'started_at' => $license->started_at ?? $start,
            'is_active' => true,
            'expires_at' => $expiry,
        ])->save();

        $this->linkWorkItem($item, $license->row_id);

        // Fasilitas platform (holding/website) mengikuti jumlah aplikasi
        // business aktif — bukan lisensi berkala. Idempoten.
        $this->platformServices->syncForTenant((int) $invoice->tenant_id);

        return [
            'license_id' => (int) $license->row_id,
            'application_id' => $license->application_id !== null ? (int) $license->application_id : null,
            'billing_cycle' => $cycle,
            'expires_at' => $license->expires_at?->toIso8601String(),
            'base_whatsapp_message_quota' => (int) ($product?->base_whatsapp_message_quota ?? 0),
            'base_whatsapp_instance_limit' => (int) ($product?->base_whatsapp_instance_limit ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyRenewal(Invoice $invoice, InvoiceItem $item): array
    {
        $license = $this->licenseFor($invoice, $item);
        $cycle = $this->cycleFor($item);
        $now = CarbonImmutable::now();
        $from = $license->expires_at !== null && $license->expires_at->isFuture()
            ? CarbonImmutable::parse($license->expires_at)
            : $now;

        $license->forceFill([
            'application_id' => $license->application_id ?? $item->application_id,
            'billing_cycle' => $cycle,
            'started_at' => $license->started_at ?? $now,
            'is_active' => true,
            'expires_at' => $this->addCycle($from, $cycle),
        ])->save();

        $this->linkWorkItem($item, $license->row_id);

        return [
            'license_id' => (int) $license->row_id,
            'billing_cycle' => $cycle,
            'renewed_from' => $from->toIso8601String(),
            'expires_at' => $license->expires_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyAiBundle(Invoice $invoice, InvoiceItem $item): array
    {
        $license = $this->licenseFor($invoice, $item);
        $bundle = $this->bundleFor($item, Bundle::KIND_AI);

        $tenantBundle = TenantBundle::query()->create([
            'tenant_id' => (int) $invoice->tenant_id,
            'application_id' => (int) ($item->application_id ?? $license->application_id),
            'bundle_id' => (int) $bundle->row_id,
            'quantity' => max(1, (int) round((float) $item->quantity)),
            'starts_at' => now(),
            'ends_at' => $this->licenseEnd($license),
            'status' => TenantBundle::STATUS_ACTIVE,
        ]);

        $this->linkWorkItem($item, $license->row_id);

        return [
            'license_id' => (int) $license->row_id,
            'tenant_bundle_id' => (int) $tenantBundle->row_id,
            'bundle_id' => (int) $bundle->row_id,
            'ends_at' => $tenantBundle->ends_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyWhatsappAddon(Invoice $invoice, InvoiceItem $item, string $kind): array
    {
        $license = $this->licenseFor($invoice, $item);
        $bundle = $this->bundleFor($item, $kind);
        $quantity = max(1, (int) round((float) $item->quantity));
        $capacity = $kind === Bundle::KIND_WHATSAPP_MESSAGES
            ? $bundle->messageCapacityPerUnit()
            : $bundle->instanceCapacityPerUnit();

        $tenantBundle = TenantBundle::query()->create([
            'tenant_id' => (int) $invoice->tenant_id,
            'application_id' => (int) ($item->application_id ?? $license->application_id),
            'bundle_id' => (int) $bundle->row_id,
            'quantity' => $quantity,
            'starts_at' => now(),
            'ends_at' => $this->licenseEnd($license),
            'status' => TenantBundle::STATUS_ACTIVE,
        ]);

        $this->linkWorkItem($item, $license->row_id);

        return [
            'license_id' => (int) $license->row_id,
            'tenant_bundle_id' => (int) $tenantBundle->row_id,
            'bundle_id' => (int) $bundle->row_id,
            'kind' => $kind,
            'quantity' => $quantity,
            'capacity_added' => $capacity * $quantity,
            'ends_at' => $tenantBundle->ends_at?->toIso8601String(),
        ];
    }

    private function licenseFor(Invoice $invoice, InvoiceItem $item): License
    {
        $applicationId = $item->application_id;

        $query = License::query()->where('tenant_id', (int) $invoice->tenant_id);

        if ($applicationId !== null) {
            $query->where(function ($q) use ($applicationId): void {
                $q->where('application_id', (int) $applicationId)->orWhereNull('application_id');
            })->orderByRaw('CASE WHEN application_id IS NULL THEN 1 ELSE 0 END');
        }

        $license = $item->license_id !== null
            ? License::query()->whereKey((int) $item->license_id)->first()
            : $query->orderBy('row_id')->first();

        if ($license !== null) {
            return $license;
        }

        return new License([
            'tenant_id' => (int) $invoice->tenant_id,
            'application_id' => $applicationId,
            'secret_hash' => hash('sha256', random_bytes(32)),
        ]);
    }

    private function licenseEnd(License $license): CarbonImmutable
    {
        if ($license->expires_at !== null && $license->expires_at->isFuture()) {
            return CarbonImmutable::parse($license->expires_at);
        }

        return CarbonImmutable::now()->addMonth();
    }

    private function productFor(InvoiceItem $item): ?LicenseProduct
    {
        $productId = $item->license_id !== null
            ? License::query()->whereKey((int) $item->license_id)->value('product_id')
            : null;

        $productId = $productId ?? ($item->metadata['product_id'] ?? null);

        return $productId !== null ? LicenseProduct::query()->find((int) $productId) : null;
    }

    private function bundleFor(InvoiceItem $item, string $kind): Bundle
    {
        $bundle = $item->bundle_id !== null ? Bundle::query()->find((int) $item->bundle_id) : null;

        if ($bundle === null || ! $this->kindMatches($bundle, $kind)) {
            throw new \RuntimeException("Bundle {$kind} tidak ditemukan pada item #{$item->row_id}.");
        }

        return $bundle;
    }

    private function kindMatches(Bundle $bundle, string $kind): bool
    {
        return match ($kind) {
            Bundle::KIND_WHATSAPP_MESSAGES => $bundle->isMessageBundle(),
            Bundle::KIND_WHATSAPP_INSTANCES => $bundle->isInstanceBundle(),
            default => $bundle->kind === $kind,
        };
    }

    private function cycleFor(InvoiceItem $item): string
    {
        $cycle = (string) ($item->billing_cycle ?? '');

        if (! in_array($cycle, LicenseProduct::CYCLES, true)) {
            $cycle = (string) ($item->metadata['billing_cycle'] ?? '');
        }

        return in_array($cycle, LicenseProduct::CYCLES, true) ? $cycle : LicenseProduct::CYCLE_MONTHLY;
    }

    private function addCycle(CarbonImmutable $from, string $cycle): CarbonImmutable
    {
        return $cycle === LicenseProduct::CYCLE_ANNUAL
            ? $from->addYearNoOverflow()
            : $from->addMonthNoOverflow();
    }

    private function linkWorkItem(InvoiceItem $item, int $licenseId): void
    {
        if ($item->license_id !== null) {
            return;
        }

        $item->forceFill(['license_id' => $licenseId])->save();
    }

    private function mark(InvoiceItem $item, string $status): void
    {
        $item->forceFill([
            'fulfillment_status' => $status,
            'fulfilled_at' => $status === InvoiceItem::FULFILLMENT_SKIPPED ? $item->fulfilled_at : now(),
        ])->save();
    }
}
