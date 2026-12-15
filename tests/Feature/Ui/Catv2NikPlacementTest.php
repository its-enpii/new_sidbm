<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;

/**
 * Catatan V2 #5 dan #6:
 *  - NIK hanya tampil di kolom NIK, tidak diulang di slot nama tabel anggota.
 *  - SmartSelect pemilih anggota memakai opsi dua baris agar NIK tampil sebagai meta.
 */
final class Catv2NikPlacementTest extends TestCase
{
    private string $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pages = dirname(__DIR__, 3).'/resources/js/Pages';
    }

    public function test_member_name_cell_does_not_repeat_nik(): void
    {
        $source = (string) file_get_contents($this->pages.'/MasterData/Members/Index.vue');

        self::assertSame(
            1,
            preg_match('/<template\s+#cell-name="[^"]*">(.*?)<\/template>/s', $source, $match),
            'Members/Index.vue tidak memuat slot #cell-name'
        );

        self::assertStringContainsString('row.name', $match[1], 'Slot nama tidak merender row.name');
        self::assertDoesNotMatchRegularExpression(
            '/\bnik\b/i',
            $match[1],
            'Slot #cell-name mengulang NIK; NIK hanya boleh berada di kolom NIK'
        );
    }

    public function test_member_smart_selects_use_a_two_line_variant(): void
    {
        $memberOptions = ['memberOptions', 'selectedOptions', 'committeeOption', 'beneficiaryCandidateOptions'];
        $checked = 0;

        foreach (['MasterData/Groups/Form.vue', 'Lending/Loans/Form.vue'] as $page) {
            $source = (string) file_get_contents($this->pages.'/'.$page);
            preg_match_all('/<SmartSelect\b[^>]*\/>/s', $source, $tags);

            foreach ($tags[0] as $tag) {
                if (! preg_match('/:options="('.implode('|', $memberOptions).')"/', $tag)) {
                    continue;
                }

                $checked++;
                self::assertMatchesRegularExpression(
                    '/\boption-variant="(?:two-line|stacked)"/',
                    $tag,
                    $page.' memakai SmartSelect anggota dengan varian inline atau tanpa meta'
                );
            }
        }

        self::assertGreaterThan(0, $checked, 'Tidak ada SmartSelect anggota yang diperiksa');
    }

    public function test_member_options_keep_nik_as_meta(): void
    {
        $group = (string) file_get_contents(dirname(__DIR__, 3).'/app/Http/Controllers/MasterData/GroupController.php');
        $loan = (string) file_get_contents(dirname(__DIR__, 3).'/app/Http/Controllers/Lending/LoanController.php');

        self::assertStringContainsString(
            "'meta' => \$nik ? 'NIK: '.\$nik : ''",
            $group,
            'memberOption tidak lagi mengirim NIK sebagai meta'
        );
        self::assertStringContainsString(
            "'meta' => \$member->person?->national_identity_number ? 'NIK: '.",
            $loan,
            'Opsi anggota pinjaman tidak lagi mengirim NIK sebagai meta'
        );
    }
}
