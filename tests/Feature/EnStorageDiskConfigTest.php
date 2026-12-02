<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\UploadsDisk;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

final class EnStorageDiskConfigTest extends TestCase
{
    /**
     * @param  array<string, string|null>  $newEnv
     * @param  callable(): void  $callback
     */
    private function withEnv(array $newEnv, callable $callback): void
    {
        $backup = [];
        foreach ($newEnv as $key => $value) {
            $backup[$key] = [
                'getenv' => getenv($key),
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
            ];
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }

        try {
            $callback();
        } finally {
            foreach ($backup as $key => $saved) {
                if ($saved['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv("{$key}={$saved['getenv']}");
                }
                if ($saved['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $saved['env'];
                }
                if ($saved['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $saved['server'];
                }
            }
        }
    }

    /**
     * Env yang di-`putenv()` tidak terlihat oleh `env()` setelah config
     * ter-cache di proses yang sama; isolasi proses agar variabel ini terbaca.
     */
    #[RunInSeparateProcess]
    public function test_default_uploads_disk_is_public(): void
    {
        $this->assertSame('public', config('filesystems.uploads_disk'));
        $this->assertSame('public', UploadsDisk::name());
    }

    #[RunInSeparateProcess]
    public function test_enstorage_disk_configuration_structure_and_defaults(): void
    {
        $this->withEnv([
            'ENSTORAGE_KEY' => null,
            'ENSTORAGE_SECRET' => null,
            'ENSTORAGE_ACCESS_KEY' => null,
            'AWS_ACCESS_KEY_ID' => null,
            'AWS_SECRET_ACCESS_KEY' => null,
            'ENSTORAGE_REGION' => null,
            'ENSTORAGE_BUCKET' => null,
            'ENSTORAGE_ENDPOINT' => null,
            'ENSTORAGE_URL' => null,
            'AWS_DEFAULT_REGION' => null,
            'AWS_BUCKET' => null,
            'AWS_ENDPOINT' => null,
            'AWS_URL' => null,
        ], function (): void {
            $config = require base_path('config/filesystems.php');
            $enstorage = $config['disks']['enstorage'];

            $this->assertIsArray($enstorage);
            $this->assertSame('s3', $enstorage['driver']);
            $this->assertTrue($enstorage['use_path_style_endpoint']);
            $this->assertTrue($enstorage['throw']);
            $this->assertFalse($enstorage['serve'] ?? false);
            $this->assertSame('https://enstorage.enpiistudio.com/api/v1/s3', $enstorage['endpoint']);
            $this->assertSame('us-east-1', $enstorage['region']);
            $this->assertSame('public', $enstorage['bucket']);
            $this->assertNull($enstorage['key']);
            $this->assertNull($enstorage['secret']);
            $this->assertNull($enstorage['http']['headers']['X-API-Key']);
        });
    }

    #[RunInSeparateProcess]
    public function test_key_and_header_use_enstorage_key_while_secret_uses_enstorage_secret(): void
    {
        $this->withEnv([
            'UPLOADS_DISK' => 'enstorage',
            'ENSTORAGE_KEY' => 'full-dummy-key-value',
            'ENSTORAGE_SECRET' => 'secret-dummy-value',
            'ENSTORAGE_ACCESS_KEY' => 'legacy-access-key-should-be-ignored',
            'ENSTORAGE_ENDPOINT' => 'https://enstorage.enpiistudio.com/api/v1/s3',
            'ENSTORAGE_BUCKET' => 'sidbm',
        ], function (): void {
            $config = require base_path('config/filesystems.php');
            $enstorage = $config['disks']['enstorage'];
            $uploads = $config['disks']['uploads'];

            // (a) key and X-API-Key header point to the SAME variable (ENSTORAGE_KEY)
            $this->assertSame('full-dummy-key-value', $enstorage['key']);
            $this->assertSame('full-dummy-key-value', $enstorage['http']['headers']['X-API-Key']);
            $this->assertSame($enstorage['key'], $enstorage['http']['headers']['X-API-Key']);

            $this->assertSame('full-dummy-key-value', $uploads['key']);
            $this->assertSame('full-dummy-key-value', $uploads['http']['headers']['X-API-Key']);
            $this->assertSame($uploads['key'], $uploads['http']['headers']['X-API-Key']);

            // (b) secret points to ENSTORAGE_SECRET (different variable)
            $this->assertSame('secret-dummy-value', $enstorage['secret']);
            $this->assertNotSame($enstorage['key'], $enstorage['secret']);

            $this->assertSame('secret-dummy-value', $uploads['secret']);
            $this->assertNotSame($uploads['key'], $uploads['secret']);

            // (c) ENSTORAGE_ACCESS_KEY is ignored
            $this->assertNotSame('legacy-access-key-should-be-ignored', $enstorage['key']);
            $this->assertNotSame('legacy-access-key-should-be-ignored', $uploads['key']);

            // Check sibling akubumdes config matches the same pattern.
            // Repo ini bisa di-checkout sendirian (CI), sehingga saudara
            // `../akubumdes` tidak selalu ada: lewati paritas lintas-repo
            // alih-alih menggagalkan suite karena layout filesystem runner.
            $akubumdesConfigPath = base_path('../akubumdes/config/filesystems.php');

            if (is_file($akubumdesConfigPath)) {
                $akubumdesConfig = require $akubumdesConfigPath;
                $this->assertSame('full-dummy-key-value', $akubumdesConfig['disks']['enstorage']['key']);
                $this->assertSame('secret-dummy-value', $akubumdesConfig['disks']['enstorage']['secret']);
                $this->assertSame('full-dummy-key-value', $akubumdesConfig['disks']['enstorage']['http']['headers']['X-API-Key']);
            }
        });
    }

    #[RunInSeparateProcess]
    public function test_aws_fallback_applies_when_enstorage_env_is_not_set(): void
    {
        $this->withEnv([
            'ENSTORAGE_KEY' => null,
            'ENSTORAGE_SECRET' => null,
            'AWS_ACCESS_KEY_ID' => 'fallback-aws-key',
            'AWS_SECRET_ACCESS_KEY' => 'fallback-aws-secret',
        ], function (): void {
            $config = require base_path('config/filesystems.php');
            $enstorage = $config['disks']['enstorage'];

            $this->assertSame('fallback-aws-key', $enstorage['key']);
            $this->assertSame('fallback-aws-secret', $enstorage['secret']);
            $this->assertSame('fallback-aws-key', $enstorage['http']['headers']['X-API-Key']);
        });
    }

    public function test_enstorage_access_key_is_removed_from_all_configs_and_examples(): void
    {
        $filesToCheck = array_values(array_filter([
            base_path('config/filesystems.php'),
            base_path('.env.example'),
            // Repo saudara hanya ada pada checkout workspace gabungan; di CI
            // repo ini berdiri sendiri sehingga paritas lintas-repo dilewati.
            is_file(base_path('../akubumdes/config/filesystems.php')) ? base_path('../akubumdes/config/filesystems.php') : null,
            is_file(base_path('../akubumdes/.env.example')) ? base_path('../akubumdes/.env.example') : null,
        ]));

        foreach ($filesToCheck as $filePath) {
            $this->assertFileExists($filePath);
            $content = (string) file_get_contents($filePath);
            $this->assertStringNotContainsString(
                'ENSTORAGE_ACCESS_KEY',
                $content,
                "Deprecated ENSTORAGE_ACCESS_KEY found in {$filePath}"
            );
        }

        $configsToCheck = array_values(array_filter([
            base_path('config/filesystems.php'),
            is_file(base_path('../akubumdes/config/filesystems.php')) ? base_path('../akubumdes/config/filesystems.php') : null,
        ]));
        foreach ($configsToCheck as $filePath) {
            $content = (string) file_get_contents($filePath);
            $this->assertStringContainsString(
                'ENSTORAGE_SECRET',
                $content,
                "ENSTORAGE_SECRET missing in {$filePath}"
            );
        }
    }

    public function test_no_real_api_secrets_are_hardcoded_in_repo_config_and_env(): void
    {
        $secretPattern = '/en_[a-zA-Z0-9]{8}_[A-Za-z0-9]{10,}/';

        $filesToCheck = array_values(array_filter([
            base_path('config/filesystems.php'),
            base_path('.env.example'),
            base_path('tests/Feature/EnStorageDiskConfigTest.php'),
            is_file(base_path('../akubumdes/config/filesystems.php')) ? base_path('../akubumdes/config/filesystems.php') : null,
            is_file(base_path('../akubumdes/.env.example')) ? base_path('../akubumdes/.env.example') : null,
        ]));

        foreach ($filesToCheck as $filePath) {
            $this->assertFileExists($filePath);
            $content = (string) file_get_contents($filePath);
            $this->assertDoesNotMatchRegularExpression(
                $secretPattern,
                $content,
                "Real API key pattern found in {$filePath}"
            );
        }
    }
}
