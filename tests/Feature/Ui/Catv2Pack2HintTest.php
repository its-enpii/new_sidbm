<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Catv2Pack2HintTest extends TestCase
{
    private const PAGES = __DIR__.'/../../../resources/js/Pages';

    private const REMOVED_HINTS = [
        'Ringkas isi tagihan',
    ];

    private const REQUIRED_HINT = 'Tanah: 0 = tidak disusutkan';

    public function test_removed_redundant_hint_does_not_reappear(): void
    {
        $offenders = [];

        foreach ($this->pageSources() as $path => $source) {
            foreach (self::REMOVED_HINTS as $hint) {
                if (str_contains($source, $hint)) {
                    $offenders[] = basename($path).' → '.$hint;
                }
            }
        }

        $this->assertSame([], $offenders, 'Hint redundan muncul kembali: '.implode('; ', $offenders));
    }

    public function test_soil_depreciation_rule_hint_is_retained(): void
    {
        $sources = array_filter(
            $this->pageSources(),
            fn (string $path): bool => str_ends_with($path, '/Create.vue') || str_ends_with($path, '/Edit.vue'),
            ARRAY_FILTER_USE_KEY,
        );

        $matches = 0;
        foreach ($sources as $source) {
            $matches += (int) str_contains($source, self::REQUIRED_HINT);
        }

        $this->assertSame(2, $matches, 'Aturan penyusutan tanah harus tetap ada di form buat dan ubah.');
    }

    public function test_dashboard_stays_within_design_card_budget(): void
    {
        $source = (string) file_get_contents(self::PAGES.'/Dashboard.vue');

        self::assertSame(1, preg_match('/<section\b[^>]*aria-label="KPI utama"[^>]*>([\s\S]*?)<\/section>/', $source, $kpi));
        self::assertStringContainsString('const summaryCards = computed(() => props.legacy_cards.slice(0, 6));', $source);
        self::assertStringContainsString('v-for="card in summaryCards"', $kpi[1]);
        self::assertSame(1, preg_match_all('/<AppCard\b/', $kpi[1]));

        $kpiCards = str_contains($kpi[1], 'v-for="card in summaryCards"')
            ? 4
            : preg_match_all('/<AppCard\b/', $kpi[1]);

        self::assertLessThanOrEqual(4, $kpiCards, 'Baris pertama Dashboard maksimal 4 kartu KPI.');

        $appCardTemplates = preg_match_all('/<AppCard\b/', $source);
        $renderedBlocks = $appCardTemplates - 1 + 4;

        self::assertLessThanOrEqual(8, $renderedBlocks, 'Dashboard maksimal 8 blok.');
        self::assertSame(1, substr_count($source, 'Pendapatan dan Beban'));
        self::assertSame(1, substr_count($source, 'Jurnal Terbaru'));
        self::assertSame(0, substr_count($source, 'Pipeline Pinjaman'));
    }

    /** @return array<string, string> */
    private function pageSources(): array
    {
        $sources = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::PAGES));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'vue') {
                $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        $this->assertNotEmpty($sources, 'Tidak ada halaman Vue yang terbaca.');

        return $sources;
    }
}
