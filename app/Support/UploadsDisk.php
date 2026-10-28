<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Titik tunggal pemilihan disk untuk unggahan (logo, foto KTP, tanda
 * tangan, dst.). Diatur lewat `config('filesystems.uploads_disk')` /
 * env `UPLOADS_DISK` — default `public` sehingga perilaku lama tidak
 * berubah. Set `UPLOADS_DISK=s3` untuk memindahkan unggahan ke object
 * storage S3-compatible tanpa mengubah kode.
 */
final class UploadsDisk
{
    public const CONFIG_KEY = 'filesystems.uploads_disk';

    public const DEFAULT_DISK = 'public';

    public static function name(): string
    {
        $disk = config(self::CONFIG_KEY, self::DEFAULT_DISK);

        return is_string($disk) && $disk !== '' ? $disk : self::DEFAULT_DISK;
    }

    public static function disk(?string $name = null): Filesystem
    {
        return Storage::disk($name ?? self::name());
    }

    /**
     * URL publik untuk path yang tersimpan di disk unggahan.
     */
    public static function url(?string $path, ?string $disk = null): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $path = ltrim($path, '/');
        $disk = $disk ?? self::name();

        try {
            $url = Storage::disk($disk)->url($path);
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($url) || $url === '') {
            return null;
        }

        // Disk lokal (`public`) di-serve lewat symlink `public/storage`,
        // jadi URL relatif harus dipastikan absolut.
        if (! preg_match('#^(https?:)?//#i', $url)) {
            $url = ltrim($url, '/');
            $url = str_starts_with($url, 'storage/') ? $url : 'storage/'.$url;

            return url($url);
        }

        return $url;
    }
}
