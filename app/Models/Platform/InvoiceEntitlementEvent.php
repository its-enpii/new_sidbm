<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ledger idempotensi finalisasi entitlement: satu event per item invoice
 * (unique `invoice_item_id`). Retry callback tidak menerapkan ulang.
 */
final class InvoiceEntitlementEvent extends PlatformModel
{
    protected $table = 'invoice_entitlement_events';

    protected $fillable = [
        'public_id',
        'invoice_id',
        'invoice_item_id',
        'event',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
            'invoice_item_id' => 'integer',
            'payload' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'row_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_id', 'row_id');
    }
}
