<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use PHPUnit\Framework\TestCase;

final class FontWeightPolicyTest extends TestCase
{
    private const BOLD_WEIGHT_PATTERN = '/\bfont-(bold|semibold|extrabold|black)\b/';

    public function test_pages_use_no_bold_weights_outside_tabular_kpi_exceptions(): void
    {
        $projectPath = dirname(__DIR__, 3);
        $pagesPath = $projectPath.'/resources/js/Pages';
        $violations = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($pagesPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'vue') {
                continue;
            }

            $path = $file->getPathname();
            $isExceptionFile = str_contains($path, 'Dashboard') || str_contains($path, 'Reports');
            $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];

            foreach ($lines as $index => $line) {
                if ($isExceptionFile && str_contains($line, 'tabular-nums')) {
                    continue;
                }

                if (preg_match(self::BOLD_WEIGHT_PATTERN, $line, $matches) === 1) {
                    $violations[] = sprintf(
                        '%s:%d contains %s',
                        str_replace($projectPath.DIRECTORY_SEPARATOR, '', $path),
                        $index + 1,
                        $matches[0],
                    );
                }
            }
        }

        $this->assertSame([], $violations, "Bold font weights must stay at 400/500 outside tabular KPI exceptions:\n".implode("\n", $violations));
    }
}
