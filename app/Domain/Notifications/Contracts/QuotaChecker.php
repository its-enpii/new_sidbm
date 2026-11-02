<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Contracts;

use App\Domain\Notifications\Models\WhatsappMessage;

/**
 * Seam untuk pengecekan & pencatatan kuota WhatsApp yang dipakai
 * WhatsappGatewayService. Implementasi produksi: WhatsappQuotaService.
 */
interface QuotaChecker
{
    /**
     * @return array{allowed:bool,reason?:?string,period?:string,period_label?:string,limit?:int,used?:int,remaining?:int}
     */
    public function canSend(int $tenantId, int $count = 1): array;

    public function recordMessage(
        int $tenantId,
        string $phone,
        string $content,
        string $type,
        string $status,
        ?string $error = null,
        ?int $instanceId = null,
    ): WhatsappMessage;
}
