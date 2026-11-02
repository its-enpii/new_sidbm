<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Models;

use App\Models\Tenant\TenantModel;

final class WhatsappMessage extends TenantModel
{
    public const TYPE_TEXT = 'text';

    public const TYPE_BILLING_NOTICE = 'billing_notice';

    public const TYPE_INSTALLMENT_RECEIPT = 'installment_receipt';

    public const TYPE_TEST = 'test';

    public const STATUS_SENT = 'sent';

    public const STATUS_PENDING = 'pending';

    public const STATUS_FAILED = 'failed';

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'tenant_id',
        'instance_id',
        'phone_number',
        'message_type',
        'content',
        'status',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
