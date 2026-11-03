<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aktivasi bundle untuk tenant + aplikasi tertentu (control-plane).
 *
 * Riwayat dipertahankan: kedaluwarsa/cabut hanya mengubah `status`, baris
 * lama tidak dihapus agar aktivasi & pencabutan tetap dapat diaudit.
 * `quantity` = jumlah unit (kuota pesan / instance) yang dibeli.
 */
final class TenantBundle extends PlatformModel
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $table = 'tenant_bundles';

    protected $primaryKey = 'row_id';

    protected $fillable = [
        'tenant_id',
        'application_id',
        'bundle_id',
        'quantity',
        'starts_at',
        'ends_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'application_id' => 'integer',
            'bundle_id' => 'integer',
            'quantity' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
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

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class, 'bundle_id', 'row_id');
    }
}
