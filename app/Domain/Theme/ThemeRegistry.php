<?php

namespace App\Domain\Theme;

use App\Domain\Theme\Models\Theme;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ThemeRegistry
{
    public const CLASSIC = 'classic';

    public const DEFAULT_ALIAS = 'default';

    public function bundledRoot(): string
    {
        return base_path('themes');
    }

    public function installedRoot(): string
    {
        return (string) config('filesystems.disks.themes_packages.root', storage_path('app/themes'));
    }

    public function publicRoot(): string
    {
        return (string) config('filesystems.disks.themes_public.root', public_path('themes'));
    }

    public function canonical(?string $code): string
    {
        $code = strtolower(trim((string) $code));
        if ($code === '' || $code === self::DEFAULT_ALIAS) {
            return self::CLASSIC;
        }

        return $code;
    }

    public function path(string $code): ?string
    {
        $code = $this->canonical($code);
        $bundled = $this->bundledRoot().DIRECTORY_SEPARATOR.$code;
        if (is_dir($bundled) && is_file($bundled.DIRECTORY_SEPARATOR.'theme.json')) {
            return $bundled;
        }
        $installed = $this->installedRoot().DIRECTORY_SEPARATOR.$code;
        if (is_dir($installed) && is_file($installed.DIRECTORY_SEPARATOR.'theme.json')) {
            return $installed;
        }

        return null;
    }

    public function get(string $code): ?ThemeManifest
    {
        $code = $this->canonical($code);
        $path = $this->path($code);
        if (! $path) {
            return null;
        }

        return $this->read($path, $this->isBundled($code));
    }

    public function getOrClassic(?string $code): ThemeManifest
    {
        return $this->get((string) $code) ?: $this->classic();
    }

    public function classic(): ThemeManifest
    {
        $theme = $this->get(self::CLASSIC);
        if (! $theme) {
            throw new InvalidArgumentException('Bundled Classic theme is missing.');
        }

        return $theme;
    }

    public function isBundled(string $code): bool
    {
        $code = $this->canonical($code);
        $bundled = $this->bundledRoot().DIRECTORY_SEPARATOR.$code;

        return is_dir($bundled) && is_file($bundled.DIRECTORY_SEPARATOR.'theme.json');
    }

    /**
     * @return list<ThemeManifest>
     */
    public function all(): array
    {
        $found = [];
        foreach ([$this->bundledRoot(), $this->installedRoot()] as $root) {
            if (! is_dir($root)) {
                continue;
            }
            foreach (File::directories($root) as $dir) {
                $code = basename($dir);
                if (isset($found[$code]) || ! is_file($dir.DIRECTORY_SEPARATOR.'theme.json')) {
                    continue;
                }
                try {
                    $found[$code] = $this->read($dir, $root === $this->bundledRoot());
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        $list = array_values($found);
        usort($list, function (ThemeManifest $a, ThemeManifest $b) {
            if ($a->name === self::CLASSIC) {
                return -1;
            }
            if ($b->name === self::CLASSIC) {
                return 1;
            }

            return strcasecmp($a->displayName, $b->displayName);
        });

        return $list;
    }

    public function exists(string $code): bool
    {
        return $this->path($code) !== null;
    }

    public function read(string $path, bool $bundled = false): ThemeManifest
    {
        $file = $path.DIRECTORY_SEPARATOR.'theme.json';
        if (! is_file($file)) {
            throw new InvalidArgumentException('theme.json is missing.');
        }
        $raw = json_decode((string) File::get($file), true);
        if (! is_array($raw)) {
            throw new InvalidArgumentException('theme.json is not valid JSON.');
        }

        $schemaFile = $path.DIRECTORY_SEPARATOR.'settings_schema.json';
        if (! isset($raw['settings_schema']) && is_file($schemaFile)) {
            $schema = json_decode((string) File::get($schemaFile), true);
            if (is_array($schema)) {
                $raw['settings_schema'] = $schema;
            }
        }

        $manifest = ThemeManifest::fromArray($raw, $path, $bundled);
        if ($bundled === false && $manifest->name === self::CLASSIC) {
            throw new InvalidArgumentException('Classic cannot be replaced by an uploaded zip. Use a child theme or a different name.');
        }

        return $manifest;
    }

    /**
     * @return array<string, Theme>
     */
    public function recordsByCode(): array
    {
        if (! $this->hasThemesTable()) {
            return [];
        }

        return Theme::query()->get()->keyBy('code')->all();
    }

    public function record(string $code): ?Theme
    {
        if (! $this->hasThemesTable()) {
            return null;
        }

        return Theme::query()->where('code', $this->canonical($code))->first();
    }

    public function syncRecord(
        ThemeManifest $manifest,
        string $status = Theme::STATUS_DISABLED,
        ?string $checksum = null,
        ?string $installSource = null,
        ?string $previousVersion = null,
        ?string $rollbackTarget = null,
        ?string $errorLog = null,
    ): ?Theme {
        if (! $this->hasThemesTable()) {
            return null;
        }

        $existing = Theme::query()->where('code', $manifest->name)->first();
        $attrs = [
            'name' => $manifest->displayName,
            'version' => $manifest->version,
            'schema_version' => $manifest->schemaVersion,
            'package_type' => $manifest->packageType,
            'parent_code' => $manifest->parent,
            'status' => $status,
            'manifest_meta' => [
                'engine' => $manifest->engine,
                'min_wentocart_version' => $manifest->minWentocartVersion,
                'max_wentocart_version' => $manifest->maxWentocartVersion,
                'routes' => $manifest->routes,
                'required_apis' => $manifest->requiredApis,
                'required_modules' => $manifest->requiredModules,
                'capabilities' => $manifest->capabilities,
            ],
            'error_log' => $errorLog,
        ];

        if ($checksum !== null) {
            $attrs['checksum'] = $checksum;
        }
        if ($installSource !== null) {
            $attrs['install_source'] = $installSource;
        } elseif (! $existing) {
            $attrs['install_source'] = $manifest->bundled ? 'bundled' : 'zip';
        }
        if ($previousVersion !== null) {
            $attrs['previous_version'] = $previousVersion;
        }
        if ($rollbackTarget !== null) {
            $attrs['rollback_target'] = $rollbackTarget;
        }
        if (! $existing || ! $existing->installed_at) {
            $attrs['installed_at'] = now();
        }
        if ($status === Theme::STATUS_ACTIVE) {
            $attrs['activated_at'] = now();
        }

        return Theme::query()->updateOrCreate(['code' => $manifest->name], $attrs);
    }

    public function markPreviewed(string $code): void
    {
        if (! $this->hasThemesTable()) {
            return;
        }
        Theme::query()->where('code', $this->canonical($code))->update(['previewed_at' => now()]);
    }

    /**
     * Run a pre-activation health check on a theme.
     *
     * @return list<string>
     */
    public function healthCheck(string $code): array
    {
        $code = $this->canonical($code);
        $path = $this->path($code);
        if (! $path) {
            return ["Theme '{$code}' is not installed on disk."];
        }

        try {
            $manifest = $this->read($path, $this->isBundled($code));
        } catch (\Throwable $e) {
            return [$e->getMessage()];
        }

        $installed = [];
        foreach ($this->all() as $item) {
            $installed[$item->name] = $item;
        }

        $errors = $manifest->compatibilityErrors((string) config('wento.version', '1.0.0'), $installed);
        $errors = [...$errors, ...app(ThemeRouteRegistry::class)->conflicts($manifest->routes)];

        if ($manifest->parent && ! $this->exists($manifest->parent)) {
            $errors[] = "Parent theme '{$manifest->parent}' is missing.";
        }

        if ($manifest->engine === 'spa-dist' && ! $manifest->isChild()) {
            $hasIndex = is_file($path.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'index.html');
            $hasManifest = $manifest->assetManifest && is_file($path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $manifest->assetManifest));
            if (! $hasIndex && $manifest->js === [] && ! $hasManifest) {
                $errors[] = 'Compiled SPA bundle is missing dist/index.html, dist/manifest.json, or assets.js.';
            }
        }

        foreach (array_merge($manifest->css, $manifest->js) as $rel) {
            $full = $path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (! is_file($full)) {
                $errors[] = "Declared theme asset '{$rel}' is missing.";
            }
        }

        return $errors;
    }

    protected function hasThemesTable(): bool
    {
        try {
            return Schema::hasTable('themes');
        } catch (\Throwable) {
            return false;
        }
    }
}
