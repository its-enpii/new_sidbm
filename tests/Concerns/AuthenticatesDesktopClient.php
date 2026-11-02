<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * Helpers for feature tests that exercise the desktop sync API, which now
 * requires a desktop client credential (or an authenticated session).
 */
trait AuthenticatesDesktopClient
{
    protected string $desktopClientKey = 'test-desktop-secret-token';

    /**
     * Configure the desktop sync client secret used by the middleware.
     */
    protected function configureDesktopClientKey(?string $key = null): void
    {
        config()->set('services.desktop.api_key', $key ?? $this->desktopClientKey);
    }

    /**
     * @return array<string, string>
     */
    protected function desktopClientHeaders(?string $key = null): array
    {
        return ['X-Desktop-Key' => $key ?? $this->desktopClientKey];
    }

    protected function getDesktopJson(string $url, ?string $key = null): TestResponse
    {
        return $this->withHeaders($this->desktopClientHeaders($key))->getJson($url);
    }

    protected function postDesktopJson(string $url, array $data = [], ?string $key = null): TestResponse
    {
        return $this->withHeaders($this->desktopClientHeaders($key))->postJson($url, $data);
    }
}
