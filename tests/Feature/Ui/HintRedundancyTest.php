<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use Tests\TestCase;

/**
 * Catatan #5 (docs/design.md §4): hint dilarang mengulang label. Placeholder hanya
 * contoh format, bukan instruksi. Tes ini mengunci dua hal:
 *  1. frasa hint redundan yang sudah dihapus tidak boleh muncul kembali;
 *  2. tidak ada kontrol form di seluruh `Pages/` yang hint-nya identik dengan labelnya.
 */
final class HintRedundancyTest extends TestCase
{
    private const PAGES = __DIR__.'/../../../resources/js/Pages';

    /** Frasa yang dinilai hanya mengulang label; sudah dihapus, tidak boleh kembali. */
    private const REMOVED_HINTS = [
        'Pilih pinjaman yang sedang berjalan',
        'Diisi jika status berubah',
        'Pilih status pinjaman terkini',
    ];

    public function test_removed_redundant_hints_do_not_reappear(): void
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

    public function test_no_control_repeats_its_label_as_hint(): void
    {
        $offenders = [];

        foreach ($this->pageSources() as $path => $source) {
            preg_match_all('/<(AppInput|AppTextarea|AppCurrencyInput|SmartSelect|AppDatePicker)\b[^>]*>/s', $source, $tags);

            foreach ($tags[0] as $tag) {
                $label = $this->attribute($tag, 'label');
                $hint = $this->attribute($tag, 'hint');

                if ($label === null || $hint === null) {
                    continue;
                }
                if ($this->normalise($label) === $this->normalise($hint)) {
                    $offenders[] = basename($path).' → '.$label;
                }
            }
        }

        $this->assertSame([], $offenders, 'Hint identik dengan label: '.implode('; ', $offenders));
    }

    /** @return array<string, string> */
    private function pageSources(): array
    {
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::PAGES));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'vue') {
                $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        $this->assertNotEmpty($sources, 'Tidak ada halaman Vue yang terbaca.');

        return $sources;
    }

    private function attribute(string $tag, string $name): ?string
    {
        if (! preg_match('/\b'.$name.'="([^"]*)"/', $tag, $match)) {
            return null;
        }

        return trim($match[1]);
    }

    private function normalise(string $value): string
    {
        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $value) ?? '');
    }
}
