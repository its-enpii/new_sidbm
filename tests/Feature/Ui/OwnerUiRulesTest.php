<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class OwnerUiRulesTest extends TestCase
{
    private string $projectPath;

    private string $components;

    private string $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectPath = dirname(__DIR__, 3);
        $this->components = $this->projectPath.'/resources/js/Components';
        $this->pages = $this->projectPath.'/resources/js/Pages';
    }

    public function test_horizontal_tabs_fill_the_container_proportionally(): void
    {
        $source = (string) file_get_contents($this->components.'/AppTabs.vue');
        $wrapperClass = $this->block($source, 'const wrapperClass = {');
        $tabBase = $this->block($source, 'const tabBase = {');

        self::assertMatchesRegularExpression(
            "/(?:'underline'|underline):\\s*'[^']*\\bw-full\\b[^']*'/",
            $wrapperClass,
            'Varian underline tidak memakai lebar penuh.'
        );
        self::assertMatchesRegularExpression(
            "/(?:'pills-bar'|pills-bar):\\s*'[^']*\\bw-full\\b[^']*'/",
            $wrapperClass,
            'Varian pills-bar tidak memakai lebar penuh.'
        );

        foreach (['underline', 'pills-bar'] as $variant) {
            $key = preg_quote($variant, '/');
            self::assertMatchesRegularExpression(
                "/(?:'".$key."'|".$key."):\\s*'[^']*\\bflex-1\\b[^']*\\bbasis-0\\b[^']*'/",
                $tabBase,
                'Tab '.$variant.' tidak memakai flex-1 basis-0.'
            );
        }

        self::assertDoesNotMatchRegularExpression(
            "/'pills-bar':\\s*'inline-flex/",
            $tabBase,
            'Varian pills-bar masih mengunci lebar ke isi dengan inline-flex.'
        );
        self::assertStringNotContainsString('flex-wrap', $source, 'Tab horizontal masih memakai flex-wrap.');
    }

    public function test_page_headers_keep_at_most_two_direct_actions(): void
    {
        $violations = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->pages, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'vue') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/<header\\b[\\s\\S]*?<\\/header>/', $source, $headers);

            foreach ($headers[0] as $header) {
                if (str_contains($header, '<AppHeaderActions')) {
                    continue;
                }

                $count = preg_match_all('/<App(?:Icon)?Button\\b/', $header);
                if ($count > 2) {
                    $violations[] = sprintf(
                        '%s has %d direct header actions',
                        str_replace($this->projectPath.DIRECTORY_SEPARATOR, '', $file->getPathname()),
                        $count,
                    );
                }
            }
        }

        self::assertSame([], $violations, "Header actions must be capped at two:\n".implode("\n", $violations));
    }

    public function test_header_actions_component_exposes_items_and_overflow_menu(): void
    {
        $path = $this->components.'/AppHeaderActions.vue';
        self::assertFileExists($path);

        $source = (string) file_get_contents($path);
        self::assertMatchesRegularExpression(
            '/items:\\s*\\{\\s*type:\\s*Array,\\s*required:\\s*true\\s*\\}/',
            $source,
            'AppHeaderActions tidak mengekspor prop items.'
        );
        self::assertStringContainsString('Aksi lain', $source);
        self::assertStringContainsString('maxVisible', $source);
    }

    public function test_design_document_records_label_and_tab_policies(): void
    {
        $source = (string) file_get_contents($this->projectPath.'/docs/design.md');

        self::assertStringContainsString('## 12. Kebijakan label kontrol', $source);
        self::assertStringContainsString('## 13. Nav tabs', $source);
        self::assertStringContainsString('Label WAJIB', $source);
        self::assertStringContainsString('flex-1 basis-0', $source);
    }

    private function block(string $source, string $start): string
    {
        $startPos = strpos($source, $start);
        self::assertIsInt($startPos, 'Blok tidak ditemukan: '.$start);

        $endPos = strpos($source, '};', $startPos);
        self::assertIsInt($endPos, 'Blok tidak ditutup: '.$start);

        return substr($source, $startPos, $endPos - $startPos);
    }
}
