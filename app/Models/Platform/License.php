<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lisensi tenant per aplikasi.
 *
 * `licenses.tenant_id` UNIQUE lama tidak lagi berlaku; satu tenant dapat
 * memegang satu lisensi per aplikasi (`tenant_id` + `application_id`).
 * `secret_hash` nullable untuk lisensi yang diterbitkan via billing.
 */
final class License extends PlatformModel
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $table = 'licenses';

    protected $fillable = [
        'tenant_id',
        'application_id',
        'product_id',
        'billing_cycle',
        'started_at',
        'secret_hash',
        'is_active',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'application_id' => 'integer',
            'product_id' => 'integer',
            'started_at' => 'datetime',
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', 'row_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class, 'application_id', 'id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(LicenseProduct::class, 'product_id', 'row_id');
    }

    public function isValid(): bool
    {
        return (bool) $this->is_active
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    /**
     * Lisensi valid; `$applicationId` null = aplikasi deployment saat ini
     * (atau baris lama tanpa aplikasi bila deployment tidak terdaftar).
     *
     * @param  Builder<License>  $query
     * @return Builder<License>
     */
    public function scopeValid(Builder $query, ?int $applicationId = null): Builder
    {
        return $query
            ->where('is_active', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->when($applicationId !== null, fn (Builder $q) => $q->where(function (Builder $inner) use ($applicationId): void {
                $inner->where('application_id', $applicationId)->orWhereNull('application_id');
            }));
    }
}
