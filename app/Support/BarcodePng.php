<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Barcode & QR generator berbasis GD (tanpa paket composer tambahan).
 * Barcode: Code 128 subset B/C (auto), dirender 2px per modul.
 * QR: QR versi 2 (25x25) ECC-L byte mode via Reed-Solomon GF(256), dirender PNG base64.
 */
final class BarcodePng
{
    public static function code128(string $value, int $height = 40, int $moduleWidth = 2): ?string
    {
        $pattern = self::code128Pattern($value);
        if ($pattern === null) {
            return null;
        }

        $modules = strlen($pattern) * 11;
        $width = max(1, $modules * $moduleWidth);
        $img = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $white);

        $x = 0;
        for ($i = 0, $len = strlen($pattern); $i < $len; $i++) {
            $bar = $pattern[$i] === '1';
            $next = $i + 1 < $len ? $pattern[$i + 1] : '0';
            if (! $bar && $next === '1') {
                // run of zeros -> nothing
            }
            if ($bar) {
                $run = 1;
                while ($i + $run < $len && $pattern[$i + $run] === '1') {
                    $run++;
                }
                imagefilledrectangle($img, $x * $moduleWidth, 0, ($x + $run) * $moduleWidth - 1, $height - 1, $black);
                $x += $run;
                $i += $run - 1;
            } else {
                $run = 1;
                while ($i + $run < $len && $pattern[$i + $run] === '0') {
                    $run++;
                }
                $x += $run;
                $i += $run - 1;
            }
        }

        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return base64_encode($png);
    }

    public static function qrCode(string $value): string
    {
        $qr = new QrMatrix($value);

        return $qr->toPngBase64(4, 2);
    }

    private static function code128Pattern(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $codes = [];
        if (preg_match('/^[0-9]{4,}$/', $value) === 1 && strlen($value) % 2 === 0) {
            // Code C
            $codes[] = 105;
            foreach (str_split($value, 2) as $pair) {
                $codes[] = (int) $pair;
            }
        } else {
            // Code B
            $codes[] = 104;
            for ($i = 0, $len = strlen($value); $i < $len; $i++) {
                $ord = ord($value[$i]);
                if ($ord < 32 || $ord > 126) {
                    return null;
                }
                $codes[] = $ord - 32;
            }
        }

        $checksum = $codes[0];
        for ($i = 1, $len = count($codes); $i < $len; $i++) {
            $checksum += $codes[$i] * $i;
        }
        $codes[] = $checksum % 103;
        $codes[] = 106; // stop

        $pattern = '';
        foreach ($codes as $code) {
            $pattern .= self::CODE128[$code % 107];
        }

        return $pattern;
    }

    /** @var array<int, string> Code 128 bar/space pattern table */
    private const CODE128 = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];
}
