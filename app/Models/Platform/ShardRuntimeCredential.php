<?php

declare(strict_types=1);

namespace App\Models\Platform;

final class ShardRuntimeCredential extends PlatformModel
{
    protected $table = 'sidbm_shard_credentials';

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'encrypted'];
    }
}
