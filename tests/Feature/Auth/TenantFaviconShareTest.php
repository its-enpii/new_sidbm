<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Middleware\HandleInertiaRequests;
use App\Tenancy\TenantContext;
use Tests\TestCase;

/**
 * Shell favicon app: `tenantFaviconUrl` hanya terisi bila TenantContext sudah
 * ter-resolve (logo tenant di shard); pra-login null sehingga fallback statis.
 */
final class TenantFaviconShareTest extends TestCase
{
    public function test_app_shell_renders_tenant_favicon_when_available(): void
    {
        view()->share('tenantFaviconUrl', 'https://cdn.example.test/logo.png');

        $html = view('app', ['page' => ['component' => 'Auth/Login', 'props' => []]])->render();

        self::assertStringContainsString('<link rel="icon" href="https://cdn.example.test/logo.png">', $html);
        self::assertStringContainsString('<link rel="icon" href="/favicon.svg" type="image/svg+xml">', $html);
    }

    public function test_app_shell_keeps_static_favicon_without_tenant(): void
    {
        self::assertFalse(app(TenantContext::class)->isInitialized());

        $method = new \ReflectionMethod(HandleInertiaRequests::class, 'resolveLogoPath');

        self::assertNull($method->invoke(app(HandleInertiaRequests::class)));
    }
}
