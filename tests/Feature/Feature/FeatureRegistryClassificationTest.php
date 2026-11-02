<?php

declare(strict_types=1);

namespace Tests\Feature\Feature;

use App\Support\Features\PlanFeatureRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * BRIEF-f17-w3 — registry `config('plan_features')` tetap menjadi daftar
 * token + klasifikasi inti vs add-on. Isi registry tidak berubah.
 */
final class FeatureRegistryClassificationTest extends TestCase
{
    /**
     * @return array<string, array{0: string}> token => [grup]
     */
    public static function addonTokenProvider(): array
    {
        return [
            'ai' => ['ai'],
            'whatsapp_gateway' => ['whatsapp_gateway'],
        ];
    }

    #[DataProvider('addonTokenProvider')]
    public function test_addon_tokens_live_in_addon_group(string $token): void
    {
        foreach (['sidbm', 'akubumdes'] as $slug) {
            self::assertSame(
                'Add-on Berbayar',
                PlanFeatureRegistry::forApplication($slug)[$token]['group'] ?? null,
                "Token {$token} di {$slug} harus add-on (jalur bundle).",
            );
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function coreTokenProvider(): array
    {
        return [
            'journals' => ['journals'],
            'accounts' => ['accounts'],
            'reports_core' => ['reports_core'],
            'master_data' => ['master_data'],
        ];
    }

    #[DataProvider('coreTokenProvider')]
    public function test_core_tokens_are_not_addons(string $token): void
    {
        foreach (['sidbm', 'akubumdes'] as $slug) {
            $entry = PlanFeatureRegistry::forApplication($slug)[$token] ?? null;
            self::assertIsArray($entry);
            self::assertNotSame('Add-on Berbayar', $entry['group'], "Token {$token} ({$slug}) harus jalur lisensi.");
        }
    }

    public function test_registry_still_exposes_quota_tokens(): void
    {
        self::assertSame('sidbm', array_key_first(PlanFeatureRegistry::all()));
        self::assertArrayHasKey('whatsapp_quota_limit', PlanFeatureRegistry::forApplication('sidbm'));
        self::assertArrayHasKey('whatsapp_quota_period', PlanFeatureRegistry::forApplication('sidbm'));
    }
}
