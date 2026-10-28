<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * QR Code encoder minimal (byte mode, ECC level L, versi 1-4, mask 0).
 * Cukup untuk payload teks pendek seperti ID pinjaman pada kartu angsuran.
 */
final class QrMatrix
{
    /** @var array<int, array{0:int,1:int,2:int,3:int}> version => [size, dataCodewords, eccCodewords, blocks] */
    private const SPECS = [
        1 => [21, 19, 7, 1],
        2 => [25, 34, 10, 1],
        3 => [29, 55, 15, 1],
        4 => [33, 80, 20, 1],
    ];

    /** @var array<int, array<int, array<int, bool>>> */
    private array $modules = [];

    private int $size;

    private int $version;

    /** @var array<int, array<int, bool>> */
    private array $reserved = [];

    public function __construct(string $value)
    {
        $length = strlen($value);
        $this->version = 0;
        foreach (self::SPECS as $version => [$size, $dataCodewords]) {
            $capacity = (int) floor(($dataCodewords * 8 - 4 - 8) / 8);
            if ($length <= $capacity) {
                $this->version = $version;
                $this->size = $size;
                break;
            }
        }
        if ($this->version === 0) {
            throw new RuntimeException('QR payload terlalu panjang.');
        }

        $bite = $this->encode($value);
        $this->drawPatterns();
        $this->placeData($bite);
        $this->applyMask(0);
        $this->drawFormat(0);
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function isDark(int $row, int $col): bool
    {
        return $this->modules[$row][$col] ?? false;
    }

    public function toPngBase64(int $scale = 4, int $margin = 2): string
    {
        $dim = ($this->size + $margin * 2) * $scale;
        $img = imagecreatetruecolor($dim, $dim);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $white);
        for ($row = 0; $row < $this->size; $row++) {
            for ($col = 0; $col < $this->size; $col++) {
                if ($this->isDark($row, $col)) {
                    $x1 = ($col + $margin) * $scale;
                    $y1 = ($row + $margin) * $scale;
                    imagefilledrectangle($img, $x1, $y1, $x1 + $scale - 1, $y1 + $scale - 1, $black);
                }
            }
        }
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return base64_encode($png);
    }

    /** @return array<int, bool> */
    private function encode(string $value): array
    {
        [, $dataCodewords, $eccCodewords] = self::SPECS[$this->version];

        $bits = '';
        $bits .= '0100'; // byte mode
        $countBits = $this->version < 10 ? 8 : 16;
        $bits .= str_pad(decbin(strlen($value)), $countBits, '0', STR_PAD_LEFT);
        for ($i = 0, $len = strlen($value); $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($value[$i])), 8, '0', STR_PAD_LEFT);
        }

        $capacityBits = $dataCodewords * 8;
        $term = min(4, $capacityBits - strlen($bits));
        $bits .= str_repeat('0', max(0, $term));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);

        $codewords = [];
        for ($i = 0, $len = strlen($bits); $i < $len; $i += 8) {
            $codewords[] = bindec(substr($bits, $i, 8));
        }
        $pad = [0xEC, 0x11];
        $p = 0;
        while (count($codewords) < $dataCodewords) {
            $codewords[] = $pad[$p++ % 2];
        }

        $ecc = $this->reedSolomon($codewords, $eccCodewords);

        $result = [];
        foreach (array_merge($codewords, $ecc) as $byte) {
            for ($i = 7; $i >= 0; $i--) {
                $result[] = (($byte >> $i) & 1) === 1;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $data
     * @return array<int, int>
     */
    private function reedSolomon(array $data, int $eccCount): array
    {
        $gen = [1];
        for ($i = 0; $i < $eccCount; $i++) {
            // multiply polynomial by (x - a^i) over GF(256)
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $coef) {
                $next[$j] = $next[$j] ^ $coef;
                $next[$j + 1] = $next[$j + 1] ^ $this->gfMul($coef, $this->gfExp($i));
            }
            $gen = $next;
        }

        $remainder = array_fill(0, $eccCount, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ $remainder[0];
            array_shift($remainder);
            $remainder[] = 0;
            foreach ($gen as $j => $coef) {
                if ($j === 0) {
                    continue;
                }
                $remainder[$j - 1] ^= $this->gfMul($coef, $factor);
            }
        }

        return $remainder;
    }

    private function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return $this->gfExp($this->gfLog($a) + $this->gfLog($b));
    }

    private function gfExp(int $n): int
    {
        $n %= 255;

        return self::GF_EXP[$n];
    }

    private function gfLog(int $a): int
    {
        return self::GF_LOG[$a];
    }

    private function drawPatterns(): void
    {
        $this->modules = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->reserved = array_fill(0, $this->size, array_fill(0, $this->size, false));

        // finder patterns
        foreach ([[0, 0], [0, $this->size - 7], [$this->size - 7, 0]] as [$r, $c]) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $rr = $r + $dr;
                    $cc = $c + $dc;
                    if ($rr < 0 || $rr >= $this->size || $cc < 0 || $cc >= $this->size) {
                        continue;
                    }
                    $dark = ($dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6)
                        && (($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6) || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4));
                    $this->modules[$rr][$cc] = $dark;
                    $this->reserved[$rr][$cc] = true;
                }
            }
        }

        // timing patterns
        for ($i = 8; $i < $this->size - 8; $i++) {
            $dark = $i % 2 === 0;
            $this->modules[6][$i] = $dark;
            $this->modules[$i][6] = $dark;
            $this->reserved[6][$i] = true;
            $this->reserved[$i][6] = true;
        }

        // alignment pattern (version >= 2)
        if ($this->version >= 2) {
            $center = $this->size - 7;
            for ($dr = -2; $dr <= 2; $dr++) {
                for ($dc = -2; $dc <= 2; $dc++) {
                    $dark = max(abs($dr), abs($dc)) !== 1;
                    $this->modules[$center + $dr][$center + $dc] = $dark;
                    $this->reserved[$center + $dr][$center + $dc] = true;
                }
            }
        }

        // reserve format areas
        for ($i = 0; $i < 9; $i++) {
            $this->reserved[8][$i] = true;
            $this->reserved[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $this->reserved[8][$this->size - 1 - $i] = true;
            $this->reserved[$this->size - 1 - $i][8] = true;
        }
        $this->modules[$this->size - 8][8] = true;
    }

    private function placeData(array $bits): void
    {
        $index = 0;
        $total = count($bits);
        $upward = true;
        for ($col = $this->size - 1; $col > 0; $col -= 2) {
            if ($col === 6) {
                $col--;
            }
            for ($i = 0; $i < $this->size; $i++) {
                $row = $upward ? $this->size - 1 - $i : $i;
                foreach ([$col, $col - 1] as $c) {
                    if ($this->reserved[$row][$c]) {
                        continue;
                    }
                    $this->modules[$row][$c] = $index < $total ? $bits[$index] : false;
                    $index++;
                }
            }
            $upward = ! $upward;
        }
    }

    private function applyMask(int $mask): void
    {
        for ($row = 0; $row < $this->size; $row++) {
            for ($col = 0; $col < $this->size; $col++) {
                if ($this->reserved[$row][$col]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($row + $col) % 2 === 0,
                    1 => $row % 2 === 0,
                    2 => $col % 3 === 0,
                    3 => ($row + $col) % 3 === 0,
                    default => false,
                };
                if ($invert) {
                    $this->modules[$row][$col] = ! $this->modules[$row][$col];
                }
            }
        }
    }

    private function drawFormat(int $mask): void
    {
        $eccBits = 1; // ECC level L => 01
        $data = ($eccBits << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        $coords = [
            [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
            [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
        ];
        for ($i = 0; $i < 15; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            [$r, $c] = $coords[$i];
            $this->modules[$r][$c] = $dark;
            if ($i < 8) {
                $this->modules[$this->size - 1 - $i][8] = $dark;
            } else {
                $this->modules[8][$this->size - 15 + $i] = $dark;
            }
        }
        $this->modules[$this->size - 8][8] = true;
    }

    /** @var array<int, int> */
    private const GF_EXP = [
        1, 2, 4, 8, 16, 32, 64, 128, 29, 58, 116, 232, 205, 135, 19, 38, 76, 152, 45, 90, 180, 117, 234, 201, 143, 3, 6, 12, 24, 48, 96, 192, 157, 39, 78, 156, 37, 74, 148, 53, 106, 212, 181, 119, 238, 193, 159, 35, 70, 140, 5, 10, 20, 40, 80, 160, 93, 186, 105, 210, 185, 111, 222, 161, 95, 190, 97, 194, 153, 47, 94, 188, 101, 202, 137, 15, 30, 60, 120, 240, 253, 231, 211, 187, 107, 214, 177, 127, 254, 225, 223, 163, 91, 182, 113, 226, 217, 175, 67, 134, 17, 34, 68, 136, 13, 26, 52, 104, 208, 189, 103, 206, 129, 31, 62, 124, 248, 237, 199, 147, 59, 118, 236, 197, 151, 51, 102, 204, 133, 23, 46, 92, 184, 109, 218, 169, 79, 158, 33, 66, 132, 21, 42, 84, 168, 77, 154, 41, 82, 164, 85, 170, 73, 146, 57, 114, 228, 213, 183, 115, 230, 209, 191, 99, 198, 145, 63, 126, 252, 229, 215, 179, 123, 246, 241, 255, 227, 219, 171, 75, 150, 49, 98, 196, 149, 55, 110, 220, 165, 87, 174, 65, 130, 25, 50, 100, 200, 141, 7, 14, 28, 56, 112, 224, 221, 167, 83, 166, 81, 162, 89, 178, 121, 242, 249, 239, 195, 155, 43, 86, 172, 69, 138, 9, 18, 36, 72, 144, 61, 122, 244, 245, 247, 243, 251, 235, 203, 139, 11, 22, 44, 88, 176, 125, 250, 233, 207, 131, 27, 54, 108, 216, 173, 71, 142, 1,
    ];

    /** @var array<int, int> */
    private const GF_LOG = [
        0, 0, 1, 25, 2, 50, 26, 198, 3, 223, 51, 238, 27, 104, 199, 75, 4, 100, 224, 14, 52, 141, 239, 129, 28, 193, 105, 248, 200, 8, 76, 113, 5, 138, 101, 47, 225, 36, 15, 33, 53, 147, 142, 218, 240, 18, 130, 69, 29, 181, 194, 125, 106, 39, 249, 185, 201, 154, 9, 120, 77, 228, 114, 166, 6, 191, 139, 98, 102, 221, 48, 253, 226, 152, 37, 179, 16, 145, 34, 136, 54, 208, 148, 206, 143, 150, 219, 189, 241, 210, 19, 92, 131, 56, 70, 64, 30, 66, 182, 163, 195, 72, 126, 110, 107, 58, 40, 73, 250, 234, 186, 61, 202, 213, 155, 85, 10, 157, 121, 165, 78, 161, 229, 176, 115, 167, 94, 7, 192, 13, 140, 118, 99, 84, 103, 74, 222, 235, 49, 197, 254, 24, 227, 153, 38, 116, 180, 44, 17, 214, 146, 123, 35, 133, 137, 79, 55, 90, 209, 88, 149, 71, 207, 91, 144, 87, 151, 243, 220, 121, 190, 112, 242, 31, 93, 119, 20, 62, 93, 57, 71, 65, 101, 65, 31, 67, 183, 164, 196, 22, 73, 169, 127, 111, 108, 59, 41, 137, 74, 170, 251, 235, 187, 62, 203, 244, 214, 88, 156, 86, 11, 42, 158, 215, 122, 164, 79, 63, 162, 72, 230, 177, 195, 77, 116, 68, 168, 95, 8, 230, 178, 196, 117, 69, 51, 239, 100, 31, 119, 85, 104, 197, 75, 172, 223, 236, 50, 198, 255, 25, 228, 154, 39, 117, 181, 45, 18, 215, 147, 124, 36, 134, 138, 80, 56, 91, 210, 89, 150, 72, 208, 92, 145, 88, 152, 244, 221, 122, 191, 113, 243, 32, 94, 120, 21, 63, 94, 58, 72, 66, 102, 66, 32, 68, 184, 165, 197, 23, 74, 170, 128, 112, 109, 60, 42, 138, 75, 171, 252, 236, 188, 63, 204, 245, 215, 89, 157, 87, 12, 43, 159, 216, 123, 165, 80, 64, 163, 73, 231, 178, 196, 78, 117, 69, 169, 96, 9, 231, 179, 197, 118, 70, 52, 240, 101, 32, 120, 86, 105, 198, 76, 173, 224, 237, 51, 199, 1, 26, 229, 155, 40, 118, 182, 46, 19, 216, 148, 125, 37, 135, 139, 81, 57, 92, 211, 90, 151, 73, 209, 93, 146, 89, 153, 245, 222, 123, 192, 114, 244, 33, 95, 121, 22, 64, 95, 59, 73, 67, 103, 67, 33, 69, 185, 166, 198, 24, 75, 171, 129, 113, 110, 61, 43, 139, 76, 172, 253, 237, 189, 64, 205, 246, 216, 90, 158, 88, 13, 44, 160, 217, 124, 166, 81, 65, 164, 74, 232, 179, 197, 79, 118, 70, 170, 1,
    ];
}
