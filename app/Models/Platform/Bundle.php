<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Katalog bundle/add-on (control-plane).
 *
 * Kind eksplisit:
 *  - `ai`                  → menyala sampai akhir lisensi (tanpa kuota).
 *  - `whatsapp_messages`   → tambahan kuota pesan (`message_quota` × quantity).
 *  - `whatsapp_instances`  → tambahan jumlah instance (`instance_limit` × quantity).
 *
 * Kind lama `whatsapp` (= kuota pesan) dipertahankan sebagai alias baca.
 * WhatsApp hanya untuk aplikasi SIDBM (`billing.application_slug`).
 */
final class Bundle extends PlatformModel
{
    public const KIND_AI = 'ai';

    public const KIND_WHATSAPP_MESSAGES = 'whatsapp_messages';

    public const KIND_WHATSAPP_INSTANCES = 'whatsapp_instances';

    /** Alias legacy untuk kuota pesan. */
    public const KIND_WHATSAPP = 'whatsapp';

    /** @var list<string> */
    public const KINDS = [self::KIND_AI, self::KIND_WHATSAPP_MESSAGES, self::KIND_WHATSAPP_INSTANCES];

    /** @var list<string> */
    public const PERIODS = ['daily', 'weekly', 'monthly'];

    public const CYCLE_MONTHLY = 'monthly';

    public const CYCLE_ANNUAL = 'annual';

    /** @var list<string> */
    public const CYCLES = [self::CYCLE_MONTHLY, self::CYCLE_ANNUAL];

    protected $table = 'bundles';

    protected $primaryKey = 'row_id';

    protected $fillable = [
        'application_id',
        'code',
        'name',
        'kind',
        'billing_cycle',
        'quota_limit',
        'quota_period',
        'message_quota',
        'instance_limit',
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
            'message_quota' => 'integer',
            'instance_limit' => 'integer',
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
        return $this->isMessageBundle() || $this->isInstanceBundle();
    }

    public function isMessageBundle(): bool
    {
        return in_array($this->kind, [self::KIND_WHATSAPP, self::KIND_WHATSAPP_MESSAGES], true);
    }

    public function isInstanceBundle(): bool
    {
        return $this->kind === self::KIND_WHATSAPP_INSTANCES;
    }

    public function isAi(): bool
    {
        return $this->kind === self::KIND_AI;
    }

    /** Kuota pesan per unit (fallback kolom lama `quota_limit`). */
    public function messageCapacityPerUnit(): int
    {
        return max(0, (int) ($this->message_quota ?? $this->quota_limit ?? 0));
    }

    public function instanceCapacityPerUnit(): int
    {
        return max(0, (int) ($this->instance_limit ?? 0));
    }

    public function cycle(): string
    {
        $cycle = (string) $this->billing_cycle;

        return in_array($cycle, self::CYCLES, true) ? $cycle : self::CYCLE_MONTHLY;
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
