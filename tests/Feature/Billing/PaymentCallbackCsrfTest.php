<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Regression: payment provider callbacks must not be blocked by CSRF (419).
 * Signature verification must be the first line of defence (403 for bad signature).
 *
 * NOTE: Laravel's CSRF middleware short-circuits (via runningUnitTests()) when the
 * app environment is `testing`, so no feature-test POST can ever produce a 419 —
 * such a test would pass even without the fix. Therefore the primary proof is the
 * live test (curl against the running server: POST /duitku/callback and
 * POST /xendit/callback must return 403, not 419). This test locks the CSRF
 * exclusion list at the configuration level: `validateCsrfTokens(except:)` stores
 * its entries in PreventRequestForgery::$neverVerify, which is surfaced on a
 * resolved middleware instance through getExcludedPaths().
 */
final class PaymentCallbackCsrfTest extends TestCase
{
    public function test_payment_callbacks_are_excluded_from_csrf_verification(): void
    {
        $middleware = app(PreventRequestForgery::class);
        $excluded = array_map(
            static fn (string $path): string => trim($path, '/'),
            $middleware->getExcludedPaths(),
        );

        foreach (['duitku/callback', 'tripay/callback', 'xendit/callback'] as $callback) {
            $this->assertContains(
                $callback,
                $excluded,
                "POST /{$callback} is not excluded from CSRF verification (would be 419 in production)",
            );
        }

        // The matching requests must actually be recognised as excluded.
        foreach (['/duitku/callback', '/tripay/callback', '/xendit/callback'] as $uri) {
            $request = Request::create($uri, 'POST');
            $request->headers->set('Host', 'sidbm.test');
            $request->server->set('SERVER_NAME', 'sidbm.test');

            $this->assertTrue(
                (new \ReflectionMethod($middleware, 'inExceptArray'))->invoke($middleware, $request),
                "POST {$uri} is still subject to CSRF verification",
            );
        }
    }
}
