<?php

namespace App\Domain\Ops\Models;

use App\Domain\Ops\WebhookCatalog;
use App\Domain\Store\Concerns\ShopOwned;
use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class WebserviceKey extends Model
{
    use ShopOwned;

    protected static string $shopFamily = 'settings';

    public const PREFIX = 'wntk_';

    protected $hidden = ['key_hash'];

    protected $fillable = [
        'store_id', 'name', 'key_prefix', 'key_hash', 'scopes', 'allowed_ips',
        'is_enabled', 'expires_at', 'last_used_at', 'last_ip', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'allowed_ips' => 'array',
            'is_enabled' => 'boolean',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return array{model: self, plain: string}
     */
    public static function issue(array $attributes, string $plain): array
    {
        $hash = self::hashKey($plain);
        $row = static::query()->create(array_merge($attributes, [
            'key_prefix' => substr($plain, 0, 12),
            'key_hash' => $hash,
        ]));

        return ['model' => $row, 'plain' => $plain];
    }

    public static function generatePlain(): string
    {
        return self::PREFIX.bin2hex(random_bytes(32));
    }

    public static function hashKey(string $plain): string
    {
        return hash_hmac('sha256', $plain, (string) config('app.key'));
    }

    public static function findByPlain(string $plain): ?self
    {
        if (! str_starts_with($plain, self::PREFIX) || strlen($plain) < 20) {
            return null;
        }
        $row = static::query()->where('key_hash', self::hashKey($plain))->first();
        if (! $row) {
            hash_equals(self::hashKey('missing'), self::hashKey($plain));

            return null;
        }

        return $row;
    }

    /**
     * Whether the key may use this scope now: the scope is on the key and, for keys with
     * a recorded creator, that admin is still enabled and still holds the permission
     * the scope stands for (WebhookCatalog::scopePermissions()).
     */
    public function hasScope(string $scope): bool
    {
        if (! in_array($scope, $this->scopes ?? [], true)) {
            return false;
        }
        if ($this->isLegacyOwnerless()) {
            return true;
        }

        return WebhookCatalog::adminMayUseScope($this->creatorAdmin(), $scope);
    }

    /**
     * Security: keys made before creators were checked have no created_by. They keep
     * working so live integrations do not break silently; the admin key list flags them
     * and a super admin (or an admin holding every scope) can take ownership.
     */
    public function isLegacyOwnerless(): bool
    {
        return $this->created_by === null;
    }

    /** Why the key's creator can no longer vouch for it, or null when fine. */
    public function ownerProblem(): ?string
    {
        if ($this->isLegacyOwnerless()) {
            return null;
        }
        $admin = $this->creatorAdmin();
        if (! $admin instanceof Admin) {
            return 'The admin who created this key no longer exists.';
        }
        if (! $admin->is_enabled) {
            return 'The admin who created this key is disabled.';
        }

        return null;
    }

    private ?Admin $creatorCache = null;

    private bool $creatorLoaded = false;

    public function creatorAdmin(): ?Admin
    {
        if (! $this->creatorLoaded) {
            $this->creatorCache = $this->created_by
                ? Admin::query()->with(['roles.permissions', 'profile.permissions'])->find($this->created_by)
                : null;
            $this->creatorLoaded = true;
        }

        return $this->creatorCache;
    }

    public function allowsIp(?string $ip): bool
    {
        $allowed = array_values(array_filter(array_map('trim', $this->allowed_ips ?? [])));
        if ($allowed === []) {
            return true;
        }
        $ip = trim((string) $ip);
        if ($ip === '') {
            return false;
        }
        foreach ($allowed as $rule) {
            if (hash_equals($rule, $ip)) {
                return true;
            }
        }

        return false;
    }

    public function isUsable(): bool
    {
        if (! $this->is_enabled) {
            return false;
        }
        if ($this->expires_at && $this->expires_at->isPast()) {
            return false;
        }

        return true;
    }

    public function touchUsage(?string $ip): void
    {
        $this->forceFill([
            'last_used_at' => now(),
            'last_ip' => $ip ? Str::limit($ip, 45, '') : $this->last_ip,
        ])->save();
    }
}
