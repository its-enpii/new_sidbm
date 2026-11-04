<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\Tenant;
use App\Models\User;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class InvoiceService
{
    public function __construct(private InvoiceEntitlementFinalizer $finalizer) {}

    /**
     * Invoice adalah tagihan UMUM: dapat mencampur item entitlement + jasa.
     * Total (`amount`) SELALU dihitung server-side dari sum subtotal item.
     * Kompatibilitas lama: tanpa `items[]`, `amount` dipakai sebagai satu
     * item `other` bertanda `legacy=true` (label lama tetap terbaca).
     */
    public function create(Tenant $tenant, array $data, ?User $actor = null): Invoice
    {
        return DB::connection('platform')->transaction(function () use ($tenant, $data, $actor): Invoice {
            $status = $data['status'] ?? 'issued';
            $issuedAt = $status === 'draft' ? null : now();
            $items = $this->normalizeItems($data);
            $amount = $this->sumSubtotals($items);

            $purpose = $this->resolvePurpose($data, $items);

            $invoice = Invoice::query()->create([
                'public_id' => (string) Str::ulid(),
                'number' => $this->nextNumber(),
                'tenant_id' => $tenant->row_id,
                'application_id' => $data['application_id'] ?? null,
                'subscription_id' => $data['subscription_id'] ?? null,
                'purpose' => $purpose,
                'status' => $status,
                'blocks_access' => (bool) ($data['blocks_access'] ?? false),
                'amount' => $amount,
                'amount_paid' => 0,
                'currency' => $data['currency'] ?? 'IDR',
                'issued_at' => $issuedAt,
                'due_at' => $data['due_at'] ?? null,
                'description' => $data['description'] ?? null,
                'notes' => $data['notes'] ?? null,
                'metadata' => [
                    'legacy_purpose' => $data['purpose'] ?? null,
                    'legacy_amount' => $data['amount'] ?? null,
                    'legacy_label' => $data['legacy_label'] ?? null,
                ],
                'created_by' => $actor?->row_id,
            ]);

            foreach ($items as $item) {
                InvoiceItem::query()->create([
                    'public_id' => (string) Str::ulid(),
                    'invoice_id' => $invoice->row_id,
                    'tenant_id' => $tenant->row_id,
                    'type' => $item['type'],
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit' => $item['unit'],
                    'unit_price' => $item['unit_price'],
                    'subtotal' => $item['subtotal'],
                    'application_id' => $item['application_id'],
                    'license_id' => $item['license_id'],
                    'bundle_id' => $item['bundle_id'],
                    'billing_cycle' => $item['billing_cycle'],
                    'period_start' => $item['period_start'] ?? null,
                    'period_end' => $item['period_end'] ?? null,
                    'metadata' => $item['metadata'],
                    'fulfillment_status' => InvoiceItem::FULFILLMENT_PENDING,
                ]);
            }

            return $invoice->fresh(['items']) ?? $invoice;
        });
    }

    /**
     * Hitung ulang total dari item (server-side). Invoice tanpa item
     * (data lama) tidak diubah.
     */
    public function syncAmountFromItems(Invoice $invoice): Invoice
    {
        $invoice->loadMissing('items');

        if ($invoice->items->isEmpty()) {
            return $invoice;
        }

        $total = '0.00';
        foreach ($invoice->items as $item) {
            $total = bcadd($total, (string) $item->subtotal, 2);
        }

        $invoice->forceFill(['amount' => $total])->save();

        return $invoice->fresh(['items']) ?? $invoice;
    }

    public function void(Invoice $invoice): Invoice
    {
        if (in_array($invoice->status, ['paid', 'void'], true)) {
            throw new RuntimeException('Invoice tidak dapat dibatalkan.');
        }

        if (bccomp((string) $invoice->amount_paid, '0', 2) === 1) {
            throw new RuntimeException('Invoice yang sudah dibayar sebagian tidak dapat dibatalkan.');
        }

        $invoice->forceFill(['status' => 'void'])->save();

        return $invoice->fresh();
    }

    /**
     * SATU-SATUNYA titik transisi status. Saat invoice menjadi `paid`,
     * finalisasi entitlement dijalankan tepat sekali melalui
     * `InvoiceEntitlementFinalizer` (idempoten per item) — dipakai pembayaran
     * manual dan semua callback gateway.
     */
    public function refreshStatus(Invoice $invoice): Invoice
    {
        $paid = (string) $invoice->amount_paid;
        $amount = (string) $invoice->amount;

        if (bccomp($paid, '0', 2) === 0) {
            $status = $invoice->status === 'draft' ? 'draft' : 'issued';
            if ($invoice->due_at !== null && $invoice->due_at->isPast() && $status === 'issued') {
                $status = 'overdue';
            }
            $invoice->forceFill(['status' => $status, 'paid_at' => null])->save();

            return $invoice->fresh();
        }

        if (bccomp($paid, $amount, 2) >= 0) {
            $invoice->forceFill([
                'status' => 'paid',
                'amount_paid' => $amount,
                'paid_at' => $invoice->paid_at ?? now(),
            ])->save();

            $fresh = $invoice->fresh() ?? $invoice;
            $this->finalizer->finalize($fresh);

            return $fresh->fresh() ?? $fresh;
        }

        $invoice->forceFill([
            'status' => 'partially_paid',
            'paid_at' => null,
        ])->save();

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(array $data): array
    {
        $raw = is_array($data['items'] ?? null) ? $data['items'] : [];

        if ($raw === []) {
            $amount = (string) ($data['amount'] ?? '0');

            return [[
                'type' => 'other',
                'description' => (string) ($data['description'] ?? 'Tagihan '.($data['purpose'] ?? 'other')),
                'quantity' => '1.00',
                'unit' => 'tagihan',
                'unit_price' => bcadd($amount, '0', 2),
                'subtotal' => bcadd($amount, '0', 2),
                'application_id' => isset($data['application_id']) ? (int) $data['application_id'] : null,
                'license_id' => null,
                'bundle_id' => null,
                'billing_cycle' => null,
                'period_start' => null,
                'period_end' => null,
                'metadata' => ['legacy' => true],
            ]];
        }

        $items = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }

            $quantity = bcadd((string) ($row['quantity'] ?? '1'), '0', 2);
            $unitPrice = bcadd((string) ($row['unit_price'] ?? '0'), '0', 2);
            $subtotal = bcmul($quantity, $unitPrice, 2);

            $type = (string) $row['type'];
            $applicationId = isset($row['application_id']) ? (int) $row['application_id'] : null;

            // Fasilitas platform (admin/holding/website) bukan produk berbayar:
            // tidak boleh menjadi penerima item entitlement lisensi.
            if (in_array($type, InvoiceItem::ENTITLEMENT_TYPES, true)
                && ApplicationSchema::isPlatformServiceApplicationId($applicationId)) {
                throw new RuntimeException('Layanan platform tidak dapat dijual sebagai lisensi.');
            }

            $items[] = [
                'type' => $type,
                'description' => (string) ($row['description'] ?? ''),
                'quantity' => $quantity,
                'unit' => (string) ($row['unit'] ?? 'unit'),
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'application_id' => $applicationId,
                'license_id' => isset($row['license_id']) ? (int) $row['license_id'] : null,
                'bundle_id' => isset($row['bundle_id']) ? (int) $row['bundle_id'] : null,
                'billing_cycle' => isset($row['billing_cycle']) ? (string) $row['billing_cycle'] : null,
                'period_start' => $row['period_start'] ?? null,
                'period_end' => $row['period_end'] ?? null,
                'metadata' => is_array($row['metadata'] ?? null) ? $row['metadata'] : [],
            ];
        }

        if ($items === []) {
            throw new RuntimeException('Invoice wajib memiliki minimal satu item.');
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function sumSubtotals(array $items): string
    {
        $total = '0.00';
        foreach ($items as $item) {
            $total = bcadd($total, (string) $item['subtotal'], 2);
        }

        if (bccomp($total, '0', 2) !== 1) {
            throw new RuntimeException('Total invoice harus lebih dari 0.');
        }

        return $total;
    }

    /**
     * Purpose kanonik dari tipe item; bila hanya jasa, purpose legacy yang
     * dikirim tetap dipertahankan untuk kompatibilitas pembacaan.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $items
     */
    private function resolvePurpose(array $data, array $items): string
    {
        $types = array_map(fn (array $item): string => (string) $item['type'], $items);
        $entitlement = array_values(array_filter($types, fn (string $type): bool => in_array($type, InvoiceItem::ENTITLEMENT_TYPES, true)));

        if ($entitlement !== []) {
            return Invoice::purposeForItems($entitlement);
        }

        if (isset($data['purpose']) && is_string($data['purpose']) && $data['purpose'] !== '') {
            return (string) $data['purpose'];
        }

        return Invoice::purposeForItems($types);
    }

    private function nextNumber(): string
    {
        $prefix = 'INV-'.now()->format('Ym').'-';

        $last = Invoice::query()
            ->where('number', 'like', $prefix.'%')
            ->orderByDesc('number')
            ->value('number');

        $seq = 1;
        if (is_string($last) && preg_match('/(\d+)$/', $last, $matches) === 1) {
            $seq = (int) $matches[1] + 1;
        }

        return $prefix.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }
}
