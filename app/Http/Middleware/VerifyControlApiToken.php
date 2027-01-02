<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyControlApiToken
{
    public const ATTR_SCOPE = 'control.auth.scope';

    public const SCOPE_FULL = 'full';

    public const SCOPE_READ = 'read';

    public function handle(Request $request, Closure $next): Response
    {
        if (config('services.control.enabled', true) === false) {
            return $this->error('CONTROL_API_DISABLED', 'Control API sedang dinonaktifkan.', 403);
        }

        $fullKey = trim((string) config('services.control.api_key', ''));
        $readKey = trim((string) config('services.control.read_key', ''));

        if ($fullKey === '' && $readKey === '') {
            return $this->error(
                'CONTROL_API_UNAUTHORIZED',
                'Control API token belum dikonfigurasi.',
                401,
            );
        }

        $providedKey = $this->extractToken($request);
        if ($providedKey === '') {
            return $this->error(
                'CONTROL_API_UNAUTHORIZED',
                'Token Control API wajib dikirim melalui header.',
                401,
            );
        }

        if ($fullKey !== '' && hash_equals($fullKey, $providedKey)) {
            $request->attributes->set(self::ATTR_SCOPE, self::SCOPE_FULL);

            return $next($request);
        }

        if ($readKey !== '' && hash_equals($readKey, $providedKey)) {
            if (! in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return $this->error(
                    'CONTROL_API_READ_ONLY',
                    'Token baca hanya mengizinkan akses baca (GET).',
                    403,
                );
            }

            $request->attributes->set(self::ATTR_SCOPE, self::SCOPE_READ);

            return $next($request);
        }

        return $this->error('CONTROL_API_UNAUTHORIZED', 'Token Control API tidak valid.', 401);
    }

    private function extractToken(Request $request): string
    {
        $bearer = trim((string) $request->bearerToken());
        if ($bearer !== '') {
            return $bearer;
        }

        $controlKey = trim((string) ($request->header('X-Control-Key') ?? ''));
        if ($controlKey !== '') {
            return $controlKey;
        }

        return trim((string) ($request->header('X-API-Key') ?? ''));
    }

    private function error(string $code, string $message, int $status): Response
    {
        return response()->json([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ], $status);
    }
}
