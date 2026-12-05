<?php

declare(strict_types=1);

namespace App\Tenancy\Services;

use App\Services\RegionalCodeApi;
use InvalidArgumentException;

final readonly class RegencyLocationResolver
{
    public function __construct(private RegionalCodeApi $regions) {}

    public function fromDistrict(string $districtCode, ?string $regencyCode = null, ?string $provinceCode = null): array
    {
        if (! preg_match('/\A[0-9]{6}\z/', $districtCode)) {
            throw new InvalidArgumentException('District code must contain six digits.');
        }

        $derivedRegency = substr($districtCode, 0, 4);
        if (($regencyCode !== null && $this->normalizeRegencyCode($regencyCode) !== $derivedRegency)
            || ($provinceCode !== null && $provinceCode !== substr($districtCode, 0, 2))) {
            throw new InvalidArgumentException('District, regency and province codes do not match.');
        }

        $location = $this->fromRegency($derivedRegency);
        if (collect($this->regions->districts($derivedRegency))->firstWhere('code', $districtCode) === null) {
            throw new InvalidArgumentException("Unknown district [{$districtCode}] in regency [{$derivedRegency}].");
        }

        return $location;
    }

    public function fromRegency(string $regencyCode): array
    {
        $regencyCode = $this->normalizeRegencyCode($regencyCode);
        $provinceCode = substr($regencyCode, 0, 2);
        $province = collect($this->regions->provinces())->firstWhere('code', $provinceCode);
        $regency = collect($this->regions->regencies($provinceCode))->firstWhere('code', $regencyCode);

        if ($province === null || $regency === null
            || preg_match('/\A(?:KABUPATEN (?:PUSAT|UTARA)|KOTA PUSAT) [0-9]{2}\z/', $regency['name'])) {
            throw new InvalidArgumentException("Unknown regency [{$regencyCode}].");
        }

        return [
            'province_code' => $provinceCode,
            'province_name' => $province['name'],
            'regency_code' => $regencyCode,
            'regency_name' => $regency['name'],
        ];
    }

    public function normalizeRegencyCode(string $code): string
    {
        if (! preg_match('/\A[0-9]{2}\.?[0-9]{2}\z/', $code)) {
            throw new InvalidArgumentException('Regency code must contain four digits.');
        }

        return str_replace('.', '', $code);
    }
}
