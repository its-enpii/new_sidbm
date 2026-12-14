<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Catv2HintRemovalTest extends TestCase
{
    private const PAGES = __DIR__.'/../../resources/js/Pages';

    private const BASELINE_HINT_COUNT = 38;

    private const REMOVED_HINTS = [
        'Nama yang ditampilkan pada widget chat.',
        'Dihitung otomatis: jumlah unit × harga satuan',
        'Otomatis: unit × harga satuan',
        'Otomatis dari tanggal; pilih pinjaman untuk melihat daftar',
        'Digunakan saat login ke sistem.',
    ];

    public function test_redundant_hints_are_removed_from_pages(): void
    {
        $count = 0;
        $offenders = [];

        foreach ($this->pageSources() as $path => $source) {
            $count += substr_count($source, 'hint="');

            foreach (self::REMOVED_HINTS as $hint) {
                if (str_contains($source, $hint)) {
                    $offenders[] = str_replace(dirname(__DIR__, 2).'/', '', $path).' → '.$hint;
                }
            }
        }

        self::assertLessThan(self::BASELINE_HINT_COUNT, $count);
        self::assertSame([], $offenders, "Hint redundan muncul kembali:\n".implode("\n", $offenders));
    }

    /** @return array<string, string> */
    private function pageSources(): array
    {
        $sources = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::PAGES, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'vue') {
                $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        self::assertNotEmpty($sources, 'Tidak ada halaman Vue yang terbaca.');

        return $sources;
    }
}
