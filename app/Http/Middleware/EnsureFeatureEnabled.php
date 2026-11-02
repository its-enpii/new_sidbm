<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Features\Services\FeatureAccessService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gerbang kapasitas lisensi/bundle (feature gate).
 *
 * Menolak request bila token fitur yang diminta belum aktif untuk tenant.
 * Sumber gerbang: modul inti → lisensi valid; add-on (`ai`,
 * `whatsapp_gateway`) → bundle aktif (lihat `FeatureAccessService`).
 * Pesan & payload disesuaikan per token: add-on memakai pesan add-on,
 * token lain memakai pesan lisensi.
 */
final readonly class EnsureFeatureEnabled
{
    public function __construct(
        private FeatureAccessService $features,
        private TenantContext $context,
    ) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $tenantId = $this->context->isInitialized() ? $this->context->id() : null;

        if ($this->features->enabled($feature, $tenantId)) {
            return $next($request);
        }

        $isAi = $feature === 'ai';
        $isAddon = in_array($feature, ['ai', 'whatsapp_gateway'], true);

        $message = match (true) {
            $isAi => 'Add-on AI belum aktif untuk usaha ini.',
            $isAddon => 'Add-on ini belum aktif untuk usaha ini.',
            default => 'Lisensi aplikasi untuk usaha ini tidak aktif atau sudah kedaluwarsa. Silakan hubungi administrator Anda.',
        };

        // Route pengajuan akses hanya ada untuk AI; token lain -> null dan
        // JANGAN memanggil route() yang tidak terdaftar.
        $requestUrl = ($isAi && Route::has('assistant.access-request'))
            ? route('assistant.access-request', absolute: false)
            : null;

        if ($request->expectsJson() || $request->is('api/*') || $request->routeIs('assistant.*')) {
            return response()->json([
                'message' => $message,
                'status' => 'feature_disabled',
                'feature' => $feature,
                'request_url' => $requestUrl,
            ], 403);
        }

        return back()->with('error', $isAddon ? $message.' Silakan hubungi administrator Anda.' : $message);
    }
}
