<?php

declare(strict_types=1);

namespace App\Support\Features;

/**
 * Pembaca registry token kapasitas plan (`config/plan_features.php`).
 *
 * Registry dikunci per `applications.slug`. Token yang tidak dikenal
 * DIPERTAHANKAN (tidak pernah dibuang) agar data plan lama tetap utuh.
 */
final class PlanFeatureRegistry
{
    /** Alias token lama → token kanonik. */
    private const ALIASES = [
        'ai_enabled' => 'ai',
    ];

    /**
     * Seluruh registry.
     *
     * @return array<string, array<string, array{label:string,kind:string,default:mixed}>>
     */
    public static function all(): array
    {
        /** @var array<string, array<string, array{label:string,kind:string,default:mixed}>> $registry */
        $registry = config('plan_features', []);

        return is_array($registry) ? $registry : [];
    }

    /**
     * @return array<string, array{label:string,kind:string,default:mixed}>
     */
    public static function forApplication(?string $slug): array
    {
        if ($slug === null || $slug === '') {
            return [];
        }

        return self::all()[$slug] ?? [];
    }

    public static function canonicalToken(string $token): string
    {
        return self::ALIASES[$token] ?? $token;
    }

    /**
     * Normalisasi peta `features` sebuah plan.
     *
     * - Alias (`ai_enabled`) dipetakan ke token kanonik (`ai`). Bila keduanya
     *   ada, token kanonik menang.
     * - Nilai token yang dikenal diperbaiki ke bentuk kanonik (bool/int/period).
     * - Token tak dikenal disalin apa adanya (dipertahankan).
     *
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    public static function normalize(array $features, ?string $slug): array
    {
        $known = self::forApplication($slug);
        $normalized = [];

        foreach ($features as $token => $value) {
            $token = (string) $token;
            $canonical = self::canonicalToken($token);

            // Alias tidak menimpa token kanonik yang sudah hadir.
            if ($canonical !== $token && array_key_exists($canonical, $features)) {
                continue;
            }

            if (array_key_exists($canonical, $known)) {
                $normalized[$canonical] = self::coerce($known[$canonical]['kind'], $value, $known[$canonical]['default']);
            } else {
                $normalized[$canonical] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Nilai token dari `features` (ter-normalisasi), dengan fallback default
     * registry bila token tak diisi.
     *
     * @param  array<string, mixed>  $features
     */
    public static function value(array $features, string $token, ?string $slug): mixed
    {
        $normalized = self::normalize($features, $slug);
        $token = self::canonicalToken($token);

        if (array_key_exists($token, $normalized)) {
            return $normalized[$token];
        }

        $known = self::forApplication($slug);

        return $known[$token]['default'] ?? null;
    }

    /**
     * Ambil hanya token milik aplikasi $slug dari `features` (token asing
     * dibuang) — dipakai saat menyimpan plan agar isolasi antar-aplikasi.
     *
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    public static function filterForApplication(array $features, ?string $slug): array
    {
        $known = self::forApplication($slug);
        $out = [];

        foreach (self::normalize($features, $slug) as $token => $value) {
            if (array_key_exists($token, $known)) {
                $out[$token] = $value;
            }
        }

        return $out;
    }

    private static function coerce(string $kind, mixed $value, mixed $default): mixed
    {
        return match ($kind) {
            'bool' => self::asBool($value),
            'limit' => max(0, self::asInt($value, (int) ($default ?? 0))),
            'period' => self::asPeriod($value, (string) ($default ?? 'daily')),
            default => $value,
        };
    }

    private static function asBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }

    private static function asInt(mixed $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return is_numeric($value) ? (int) $value : $default;
    }

    private static function asPeriod(mixed $value, string $default): string
    {
        $value = is_string($value) ? strtolower($value) : '';

        return in_array($value, ['daily', 'weekly', 'monthly'], true) ? $value : $default;
    }
}
