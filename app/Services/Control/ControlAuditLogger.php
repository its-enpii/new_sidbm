<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Http\Middleware\VerifyControlApiToken;
use App\Models\Platform\AuditLog;
use App\Models\Platform\Tenant;
use Illuminate\Http\Request;
use Throwable;

final class ControlAuditLogger
{
    /**
     * Rekam audit non-kritis tanpa menggagalkan respons utama.
     *
     * @param  array<string, mixed>  $properties
     */
    public function record(
        string $action,
        ?Tenant $tenant,
        ?string $subjectType = null,
        mixed $subjectId = null,
        string $description = '',
        array $properties = [],
    ): ?AuditLog {
        try {
            return $this->write(
                $action,
                $tenant,
                $subjectType,
                $subjectId,
                $description,
                $properties,
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Rekam audit di dalam transaksi pemanggil; kegagalan audit membatalkan aksi.
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordInTransaction(
        string $action,
        ?Tenant $tenant,
        ?string $subjectType = null,
        mixed $subjectId = null,
        string $description = '',
        array $properties = [],
    ): AuditLog {
        return $this->write(
            $action,
            $tenant,
            $subjectType,
            $subjectId,
            $description,
            $properties,
        );
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function write(
        string $action,
        ?Tenant $tenant,
        ?string $subjectType,
        mixed $subjectId,
        string $description,
        array $properties,
    ): AuditLog {
        /** @var Request|null $request */
        $request = app()->bound('request') ? app('request') : null;
        $scope = $request instanceof Request
            ? (string) $request->attributes->get(VerifyControlApiToken::ATTR_SCOPE, VerifyControlApiToken::SCOPE_FULL)
            : VerifyControlApiToken::SCOPE_FULL;

        return AuditLog::query()->create([
            'actor_id' => null,
            'actor_type' => 'control_api',
            'actor_name' => 'Control API',
            'tenant_id' => $tenant?->row_id,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId !== null ? (int) $subjectId : null,
            'description' => $description,
            'properties' => array_merge(['auth_scope' => $scope], $properties),
            'ip_address' => $request instanceof Request ? $request->ip() : null,
            'user_agent' => $request instanceof Request ? substr((string) $request->userAgent(), 0, 500) : null,
        ]);
    }
}
