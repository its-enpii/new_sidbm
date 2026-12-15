<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;

final class LoanTableCompactLayoutTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function loanColumnBlocks(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Http/Controllers/Lending/LoanController.php');
        $start = strpos($source, 'private function columnsFor');
        self::assertNotFalse($start, 'columnsFor tidak ditemukan');
        $source = substr($source, $start);

        $blocks = [];
        foreach (['proposal', 'verifikasi', 'waiting', 'aktif', 'lunas'] as $tab) {
            $needle = "'{$tab}' => [";
            $position = strpos($source, $needle);
            self::assertNotFalse($position, "columnsFor tab {$tab} tidak ditemukan");

            $open = $position + strlen($needle) - 1;
            $depth = 0;
            $close = null;
            $length = strlen($source);
            for ($index = $open; $index < $length; $index++) {
                if ($source[$index] === '[') {
                    $depth++;
                } elseif ($source[$index] === ']') {
                    $depth--;
                    if ($depth === 0) {
                        $close = $index;
                        break;
                    }
                }
            }

            self::assertNotNull($close, "columnsFor tab {$tab} tidak tertutup");
            $blocks[$tab] = substr($source, $open + 1, $close - $open - 1);
        }

        return $blocks;
    }

    public function test_loan_columns_have_no_duplicate_keys_per_tab(): void
    {
        foreach ($this->loanColumnBlocks() as $tab => $block) {
            preg_match_all("/'key'\\s*=>\\s*'([^']+)'/", $block, $matches);
            $keys = $matches[1];

            self::assertNotEmpty($keys, "columnsFor tab {$tab} tidak memuat kolom");
            self::assertSame(
                array_values(array_unique($keys)),
                $keys,
                "columnsFor tab {$tab} memuat kolom duplikat"
            );
        }
    }

    public function test_smart_data_table_uses_compact_padding_for_header_and_cells(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/Components/SmartDataTable.vue');

        self::assertMatchesRegularExpression(
            "/const cellPadding = 'px-2';/",
            $source,
            'Padding tabel harus kompak memakai px-2'
        );
        self::assertMatchesRegularExpression(
            '/<th\\b[^>]+:class="\\[column\\.class, cellPadding\\]"/',
            $source,
            'Header tabel harus memakai cellPadding kompak'
        );
        self::assertMatchesRegularExpression(
            '/<td\\b[^>]+:class="\\[column\\.class, cellPadding\\]"/',
            $source,
            'Sel tabel harus memakai cellPadding kompak'
        );
        self::assertStringContainsString('class="text-base text-outline"', $source, 'Ikon sort harus kompak');
    }
}
