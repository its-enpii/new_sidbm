<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;

/**
 * Mengunci 8 butir owner pada level sumber: tinggi kontrol seragam, label opsional,
 * urutan form jurnal, dan varian opsi SmartSelect. Tes ini membaca berkas Vue
 * sebagai teks — perilaku runtime diverifikasi terpisah lewat probe DOM + screenshot.
 */
final class ControlContractTest extends TestCase
{
    private string $components;

    private string $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->components = $root.'/resources/js/Components';
        $this->pages = $root.'/resources/js/Pages';
    }

    public function test_every_form_control_uses_single_height_40px(): void
    {
        $controls = [
            'AppInput.vue',
            'AppTextarea.vue',
            'SmartSelect.vue',
            'AppDatePicker.vue',
            'AppCurrencyInput.vue',
            'AppRadioGroup.vue',
            'AppSwitch.vue',
            'AppButton.vue',
        ];

        foreach ($controls as $name) {
            $source = (string) file_get_contents($this->components.'/'.$name);

            self::assertDoesNotMatchRegularExpression(
                '/(?<![a-z-])(?:min-h-1[1-9]|h-1[1-9]|h-\[(?:4[1-9]|[5-9][0-9])px\])/',
                $source,
                $name.' masih memakai tinggi selain 40px (h-10)'
            );
            self::assertMatchesRegularExpression(
                '/(?<![a-z-])(?:h-10|min-h-10)/',
                $source,
                $name.' tidak memakai h-10 sebagai tinggi dasar'
            );
        }
    }

    public function test_form_labels_are_optional_so_contextual_controls_can_hide_them(): void
    {
        $controls = ['AppInput.vue', 'AppTextarea.vue', 'SmartSelect.vue', 'AppDatePicker.vue', 'AppCurrencyInput.vue'];

        foreach ($controls as $name) {
            $source = (string) file_get_contents($this->components.'/'.$name);

            self::assertMatchesRegularExpression(
                '/label:\s*\{\s*type:\s*String,\s*(?:required:\s*false|default:)/',
                $source,
                $name.' masih mewajibkan prop label sehingga label tidak bisa dihilangkan'
            );
        }
    }

    public function test_journal_form_places_account_selectors_before_description(): void
    {
        foreach (['Create.vue', 'Edit.vue'] as $name) {
            $source = (string) file_get_contents($this->pages.'/Accounting/JournalEntries/'.$name);
            $templatePos = strpos($source, '<template>');
            self::assertIsInt($templatePos, $name.' tidak memuat blok template');
            $template = substr($source, $templatePos);

            $accountPos = strpos($template, 'form.sumber_dana_row_id');
            $descriptionPos = strpos($template, 'form.description');

            self::assertIsInt($accountPos, $name.' tidak memuat pemilih akun');
            self::assertIsInt($descriptionPos, $name.' tidak memuat keterangan');
            self::assertLessThan(
                $descriptionPos,
                $accountPos,
                $name.' masih menempatkan keterangan sebelum pemilihan akun'
            );
        }
    }

    public function test_smart_select_offers_option_layout_variants(): void
    {
        $source = (string) file_get_contents($this->components.'/SmartSelect.vue');

        self::assertMatchesRegularExpression(
            '/optionVariant:\s*\{/',
            $source,
            'SmartSelect tidak punya prop optionVariant'
        );
        foreach (['inline', 'two-line', 'stacked'] as $variant) {
            self::assertStringContainsString(
                "'".$variant."'",
                $source,
                'SmartSelect tidak mengenal varian '.$variant
            );
        }
    }

    public function test_currency_input_preserves_a_leading_minus(): void
    {
        $source = (string) file_get_contents($this->components.'/AppCurrencyInput.vue');

        self::assertMatchesRegularExpression(
            '/isNegative/',
            $source,
            'AppCurrencyInput tidak mendeteksi tanda negatif'
        );
        self::assertMatchesRegularExpression(
            '/normalizeMinus|\\x{2212}/u',
            $source,
            'AppCurrencyInput tidak menormalkan karakter minus'
        );
        self::assertDoesNotMatchRegularExpression(
            '/stepper|incrementButton|decrementButton/i',
            $source,
            'AppCurrencyInput kembali memakai tombol stepper (dilarang docs/design.md)'
        );
    }
}
