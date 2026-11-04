<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Platform\Bundle;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Invoice = tagihan umum. `items[]` adalah sumber kebenaran; `amount` hanya
 * fallback legacy (dinormalisasi menjadi satu item `other`).
 */
final class StoreInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_superadmin === true;
    }

    public function prepareForValidation(): void
    {
        $raw = $this->input('items');

        if (! is_array($raw)) {
            return;
        }

        $normalized = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                $normalized[] = $row;

                continue;
            }

            // Item jasa legacy: `custom_dev` → `custom_development`.
            $type = (string) ($row['type'] ?? '');
            if ($type === 'custom_dev') {
                $row['type'] = InvoiceItem::TYPE_CUSTOM_DEVELOPMENT;
            }

            $row['unit_price'] = $row['unit_price'] ?? ($row['price'] ?? null);
            $row['quantity'] = $row['quantity'] ?? 1;
            $normalized[] = $row;
        }

        $this->merge(['items' => $normalized]);
    }

    public function rules(): array
    {
        return [
            'tenant_id' => ['required', 'integer', Rule::exists('tenants', 'row_id')],
            'purpose' => ['nullable', 'string', Rule::in(array_keys(Invoice::PURPOSE_LABELS))],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.type' => ['required_with:items', Rule::in(InvoiceItem::TYPES)],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'min:0.01', 'max:1000000'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.application_id' => ['nullable', 'integer', Rule::exists('applications', 'id')],
            'items.*.license_id' => ['nullable', 'integer'],
            'items.*.bundle_id' => ['nullable', 'integer'],
            'items.*.billing_cycle' => ['nullable', Rule::in(LicenseProduct::CYCLES)],
            'items.*.period_start' => ['nullable', 'date'],
            'items.*.period_end' => ['nullable', 'date'],
            'items.*.metadata' => ['nullable', 'array'],
            'amount' => ['required_without:items', 'nullable', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in(['IDR', 'USD'])],
            'due_at' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(['draft', 'issued'])],
            'blocks_access' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Validasi semantik: referensi harus milik tenant & kombinasi tipe valid.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $tenantId = (int) $this->input('tenant_id');
                $items = $this->input('items');

                if (! is_array($items) || $items === []) {
                    return;
                }

                $hasPurchase = false;
                $purchaseAppIds = [];

                foreach ($items as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $type = (string) ($item['type'] ?? '');
                    $bundleId = isset($item['bundle_id']) ? (int) $item['bundle_id'] : null;
                    $licenseId = isset($item['license_id']) ? (int) $item['license_id'] : null;
                    $key = "items.{$index}";

                    if (! in_array($type, InvoiceItem::TYPES, true)) {
                        continue;
                    }

                    if ($licenseId !== null) {
                        $license = License::query()->whereKey($licenseId)->first();
                        if ($license === null || (int) $license->tenant_id !== $tenantId) {
                            $validator->errors()->add("{$key}.license_id", 'Lisensi tidak ditemukan untuk tenant ini.');
                        }
                    }

                    if (in_array($type, [InvoiceItem::TYPE_AI_BUNDLE, InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON, InvoiceItem::TYPE_WHATSAPP_INSTANCE_ADDON], true)) {
                        $bundle = $bundleId !== null ? Bundle::query()->find($bundleId) : null;

                        if ($bundle === null || ! $bundle->is_active) {
                            $validator->errors()->add("{$key}.bundle_id", 'Bundle add-on tidak ditemukan atau tidak aktif.');

                            continue;
                        }

                        $expected = match ($type) {
                            InvoiceItem::TYPE_AI_BUNDLE => $bundle->isAi(),
                            InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON => $bundle->isMessageBundle(),
                            default => $bundle->isInstanceBundle(),
                        };

                        if (! $expected) {
                            $validator->errors()->add("{$key}.bundle_id", 'Jenis bundle tidak sesuai dengan jenis item.');
                        }

                        if ($bundle->isWhatsapp() && ! self::isWhatsappApplication($bundle->application_id !== null ? (int) $bundle->application_id : null)) {
                            $validator->errors()->add("{$key}.bundle_id", 'Bundle WhatsApp hanya tersedia untuk aplikasi SIDBM.');
                        }
                    }

                    if (in_array($type, [InvoiceItem::TYPE_LICENSE_PURCHASE, InvoiceItem::TYPE_LICENSE_RENEWAL], true)) {
                        $productId = isset($item['metadata']['product_id']) ? (int) $item['metadata']['product_id'] : null;
                        $product = $productId !== null ? LicenseProduct::query()->find($productId) : null;

                        if ($productId !== null && ($product === null || ! $product->is_active)) {
                            $validator->errors()->add("{$key}.metadata.product_id", 'Produk lisensi tidak ditemukan atau tidak aktif.');
                        }

                        if ($product !== null && ApplicationSchema::isPlatformServiceApplicationId(
                            $product->application_id !== null ? (int) $product->application_id : null,
                        )) {
                            $validator->errors()->add("{$key}.metadata.product_id", 'Layanan platform tidak dapat dijual sebagai lisensi.');
                        }

                        $appId = $product?->application_id ?? ($item['application_id'] ?? null);

                        if ($appId !== null && ApplicationSchema::isPlatformServiceApplicationId((int) $appId)) {
                            $validator->errors()->add("{$key}.application_id", 'Layanan platform (holding/website) tidak dapat dijual sebagai lisensi.');
                        }

                        if ($type === InvoiceItem::TYPE_LICENSE_PURCHASE) {
                            if ($hasPurchase) {
                                $validator->errors()->add("{$key}.type", 'Satu invoice hanya boleh memuat satu pembelian lisensi.');
                            }
                            $hasPurchase = true;

                            if ($appId === null) {
                                $validator->errors()->add("{$key}.application_id", 'Pembelian lisensi wajib menyebutkan aplikasi.');
                            } elseif (isset($purchaseAppIds[(int) $appId])) {
                                $validator->errors()->add("{$key}.application_id", 'Pembelian lisensi hanya sekali per aplikasi dalam satu invoice.');
                            } else {
                                $purchaseAppIds[(int) $appId] = true;
                            }
                        } elseif (($item['billing_cycle'] ?? null) === null) {
                            $validator->errors()->add("{$key}.billing_cycle", 'Perpanjangan lisensi wajib menyebutkan siklus (bulanan/tahunan).');
                        }
                    }
                }

                if ($hasPurchase) {
                    foreach (array_keys($purchaseAppIds) as $appId) {
                        $existing = License::query()
                            ->where('tenant_id', $tenantId)
                            ->where('application_id', $appId)
                            ->where('is_active', true)
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '>', now())
                            ->exists();

                        if ($existing) {
                            $validator->errors()->add('items', 'Tenant sudah memiliki lisensi aktif untuk aplikasi ini; gunakan perpanjangan.');
                        }
                    }
                }
            },
        ];
    }

    private static function isWhatsappApplication(?int $applicationId): bool
    {
        $slug = (string) config('billing.application_slug', 'sidbm');

        if ($applicationId === null) {
            return $slug === 'sidbm';
        }

        $bundleSlug = (string) DB::connection('platform')
            ->table('applications')
            ->where('id', $applicationId)
            ->value('slug');

        return ($bundleSlug === '' ? $slug : $bundleSlug) === 'sidbm';
    }

    public function attributes(): array
    {
        return [
            'tenant_id' => 'tenant',
            'purpose' => 'keperluan',
            'items' => 'rincian tagihan',
            'items.*.type' => 'jenis item',
            'items.*.description' => 'deskripsi item',
            'items.*.quantity' => 'jumlah item',
            'items.*.unit_price' => 'harga satuan',
            'amount' => 'nominal',
            'due_at' => 'jatuh tempo',
            'description' => 'deskripsi',
            'blocks_access' => 'opsi blokir akses',
        ];
    }
}
