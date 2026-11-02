<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Katalog bundle/add-on (control-plane).
 *
 * `kind = 'whatsapp'` membawa kuota (`quota_limit` + `quota_period`);
 * `kind = 'ai'` hanya on/off — tidak pernah menulis baris kuota.
 */
final class Bundle extends PlatformModel
{
    public const KIND_AI = 'ai';

    public const KIND_WHATSAPP = 'whatsapp';

    /** @var list<string> */
    public const KINDS = [self::KIND_AI, self::KIND_WHATSAPP];

    /** @var list<string> */
    public const PERIODS = ['daily', 'weekly', 'monthly'];

    protected $table = 'bundles';

    protected $primaryKey = 'row_id';

    protected $fillable = [
        'application_id',
        'code',
        'name',
        'kind',
        'quota_limit',
        'quota_period',
        'price_amount',
        'currency',
        'validity_days',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'quota_limit' => 'integer',
            'price_amount' => 'decimal:2',
            'validity_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class, 'application_id', 'id');
    }

    public function tenantBundles(): HasMany
    {
        return $this->hasMany(TenantBundle::class, 'bundle_id', 'row_id');
    }

    public function isWhatsapp(): bool
    {
        return $this->kind === self::KIND_WHATSAPP;
    }

    /**
     * Bundle yang bisa dipasarkan & diaktivasi.
     *
     * @param  Builder<Bundle>  $query
     * @return Builder<Bundle>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
