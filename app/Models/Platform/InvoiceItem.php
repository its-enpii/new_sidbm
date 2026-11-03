<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris tagihan. Harga satuan adalah SNAPSHOT saat invoice dibuat; `subtotal`
 * dihitung server-side (`quantity × unit_price`).
 */
final class InvoiceItem extends PlatformModel
{
    public const TYPE_LICENSE_PURCHASE = 'license_purchase';

    public const TYPE_LICENSE_RENEWAL = 'license_renewal';

    public const TYPE_AI_BUNDLE = 'ai_bundle';

    public const TYPE_WHATSAPP_MESSAGE_ADDON = 'whatsapp_message_addon';

    public const TYPE_WHATSAPP_INSTANCE_ADDON = 'whatsapp_instance_addon';

    public const TYPE_TRAINING = 'training';

    public const TYPE_IMPLEMENTATION = 'implementation';

    public const TYPE_DATA_MIGRATION = 'data_migration';

    public const TYPE_SUPPORT = 'support';

    public const TYPE_CUSTOM_DEVELOPMENT = 'custom_development';

    public const TYPE_MAINTENANCE = 'maintenance';

    public const TYPE_OTHER = 'other';

    /** Item yang mengubah entitlement saat invoice lunas. */
    public const ENTITLEMENT_TYPES = [
        self::TYPE_LICENSE_PURCHASE,
        self::TYPE_LICENSE_RENEWAL,
        self::TYPE_AI_BUNDLE,
        self::TYPE_WHATSAPP_MESSAGE_ADDON,
        self::TYPE_WHATSAPP_INSTANCE_ADDON,
    ];

    /** Item jasa — lunas TIDAK mengubah entitlement. */
    public const SERVICE_TYPES = [
        self::TYPE_TRAINING,
        self::TYPE_IMPLEMENTATION,
        self::TYPE_DATA_MIGRATION,
        self::TYPE_SUPPORT,
        self::TYPE_CUSTOM_DEVELOPMENT,
        self::TYPE_MAINTENANCE,
        self::TYPE_OTHER,
    ];

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_LICENSE_PURCHASE,
        self::TYPE_LICENSE_RENEWAL,
        self::TYPE_AI_BUNDLE,
        self::TYPE_WHATSAPP_MESSAGE_ADDON,
        self::TYPE_WHATSAPP_INSTANCE_ADDON,
        self::TYPE_TRAINING,
        self::TYPE_IMPLEMENTATION,
        self::TYPE_DATA_MIGRATION,
        self::TYPE_SUPPORT,
        self::TYPE_CUSTOM_DEVELOPMENT,
        self::TYPE_MAINTENANCE,
        self::TYPE_OTHER,
    ];

    public const FULFILLMENT_PENDING = 'pending';

    public const FULFILLMENT_APPLIED = 'applied';

    public const FULFILLMENT_NOT_APPLICABLE = 'not_applicable';

    public const FULFILLMENT_SKIPPED = 'skipped';

    protected $table = 'invoice_items';

    protected $fillable = [
        'public_id',
        'invoice_id',
        'tenant_id',
        'type',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'subtotal',
        'application_id',
        'license_id',
        'bundle_id',
        'billing_cycle',
        'period_start',
        'period_end',
        'metadata',
        'fulfillment_status',
        'fulfilled_at',
    ];

    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
            'tenant_id' => 'integer',
            'application_id' => 'integer',
            'license_id' => 'integer',
            'bundle_id' => 'integer',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'metadata' => 'array',
            'fulfilled_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'row_id');
    }

    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license_id', 'row_id');
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class, 'bundle_id', 'row_id');
    }

    public function isEntitlement(): bool
    {
        return in_array($this->type, self::ENTITLEMENT_TYPES, true);
    }
}
