<?php

namespace App\Domain\Theme\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Persisted lifecycle record for installed and bundled themes.
 */
class Theme extends Model
{
    public const STATUS_INSTALLING = 'installing';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DISABLED = 'disabled';

    protected $table = 'themes';

    protected $fillable = [
        'code',
        'name',
        'version',
        'schema_version',
        'package_type',
        'parent_code',
        'checksum',
        'install_source',
        'status',
        'previous_version',
        'rollback_target',
        'previewed_at',
        'installed_at',
        'activated_at',
        'enabled_stores',
        'manifest_meta',
        'error_log',
    ];

    protected $casts = [
        'schema_version' => 'integer',
        'enabled_stores' => 'array',
        'manifest_meta' => 'array',
        'previewed_at' => 'datetime',
        'installed_at' => 'datetime',
        'activated_at' => 'datetime',
    ];
}
