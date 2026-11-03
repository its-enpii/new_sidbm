<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Katalog produk lisensi per aplikasi.
 *
 * Kapasitas WhatsApp bawaan (`base_whatsapp_message_quota`,
 * `base_whatsapp_instance_limit`) hidup di produk — bukan di bundle — dan
 * ditambahkan ke kapasitas add-on saat menghitung nilai efektif.
 */
final class LicenseProduct extends PlatformModel
{
    public const CYCLE_MONTHLY = 'monthly';

    public const CYCLE_ANNUAL = 'annual';

    /** @var list<string> */
    public const CYCLES = [self::CYCLE_MONTHLY, self::CYCLE_ANNUAL];

    protected $table = 'license_products';

    protected $fillable = [
        'application_id',
        'code',
        'name',
        'initial_fee',
        'monthly_renewal_price',
        'annual_renewal_price',
        'base_whatsapp_message_quota',
        'base_whatsapp_instance_limit',
        'currency',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'initial_fee' => 'decimal:2',
            'monthly_renewal_price' => 'decimal:2',
            'annual_renewal_price' => 'decimal:2',
            'base_whatsapp_message_quota' => 'integer',
            'base_whatsapp_instance_limit' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class, 'application_id', 'id');
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(License::class, 'product_id', 'row_id');
    }

    public function renewalPrice(string $cycle): string
    {
        return match ($cycle) {
            self::CYCLE_ANNUAL => (string) $this->annual_renewal_price,
            default => (string) $this->monthly_renewal_price,
        };
    }

    /** @param  Builder<LicenseProduct>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
