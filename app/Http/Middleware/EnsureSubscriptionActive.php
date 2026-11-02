<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Features\Services\FeatureAccessService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gerbang status langganan → kini PEMERIKSAAN LISENSI (BRIEF-f17-w3).
 *
 * Nama kelas & alias middleware (`subscription.active`) dipertahankan agar
 * rute tidak berubah, tetapi isinya memanggil `resolveLicense()`:
 * `licenses.tenant_id` cocok + `is_active` + `expires_at > now()`.
 * Satu lisensi per tenant menaungi semua aplikasinya (tidak difilter
 * `application_id`). Fail-closed: tanpa lisensi valid → ditolak.
 */
final readonly class EnsureSubscriptionActive
{
    public function __construct(
        private FeatureAccessService $features,
        private TenantContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->context->isInitialized() ? $this->context->tenant() : null;
        if ($tenant === null) {
            return $next($request);
        }

        // Jangan blokir rute billing, profile, auth, atau webhook
        if ($request->routeIs('billing.*') || $request->routeIs('profile.*') || $request->is('logout') || $request->is('api/*') || $request->routeIs('admin.*')) {
            return $next($request);
        }

        if ($this->features->resolveLicense((int) $tenant->row_id)) {
            return $next($request);
        }

        $message = 'Lisensi aplikasi untuk usaha ini tidak aktif atau sudah kedaluwarsa. Silakan hubungi administrator untuk memperbarui lisensi.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'status' => 'license_inactive',
            ], 403);
        }

        return back()->with('error', $message);
    }
}
