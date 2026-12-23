<?php

namespace App\Domain\Theme;

use InvalidArgumentException;

class ThemeManifest
{
    public function __construct(
        public readonly string $name,
        public readonly string $displayName,
        public readonly string $version,
        public readonly string $author,
        public readonly ?string $parent,
        public readonly string $engine,
        public readonly string $description,
        public readonly ?string $preview,
        public readonly array $layouts,
        public readonly array $slots,
        public readonly array $settings,
        /** @var array<string, mixed> */
        public readonly array $settingsSchema,
        public readonly array $css,
        public readonly array $js,
        /** live = storefront reads merged settings; admin_only = admin saves only (static storefront). */
        public readonly string $storefrontSettingsApply,
        public readonly string $path,
        public readonly bool $bundled,
        public readonly int $schemaVersion = 1,
        public readonly ?string $minWentocartVersion = null,
        public readonly ?string $maxWentocartVersion = null,
        public readonly string $packageType = 'spa-dist',
        public readonly ?string $parentVersion = null,
        public readonly ?string $entry = null,
        public readonly ?string $assetManifest = null,
        /** @var list<string> */
        public readonly array $routes = [],
        /** @var list<string> */
        public readonly array $requiredApis = [],
        /** @var list<string> */
        public readonly array $requiredModules = [],
        /** @var list<string> */
        public readonly array $capabilities = [],
    ) {}

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw, string $path, bool $bundled = false): self
    {
        $name = strtolower(trim((string) ($raw['name'] ?? '')));
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,40}$/', $name)) {
            throw new InvalidArgumentException('theme.json name must be a lowercase slug.');
        }

        $engine = strtolower(trim((string) ($raw['engine'] ?? '')));
        $parent = self::nullableString($raw['parent'] ?? null);
        if ($engine === '') {
            $engine = is_dir($path.DIRECTORY_SEPARATOR.'dist') ? 'spa-dist' : 'react-vite';
        }
        if (! in_array($engine, ['react-vite', 'spa-dist'], true)) {
            throw new InvalidArgumentException('theme.json engine must be react-vite or spa-dist.');
        }

        $assets = is_array($raw['assets'] ?? null) ? $raw['assets'] : [];
        $schemaVersion = (int) ($raw['schema_version'] ?? 1);
        $maxSchema = (int) config('wento.themes.manifest_schema_version', 1);
        if ($schemaVersion < 1 || $schemaVersion > $maxSchema) {
            throw new InvalidArgumentException("Unsupported theme.json schema_version '{$schemaVersion}'. Supported: 1..{$maxSchema}.");
        }

        $packageType = strtolower(trim((string) ($raw['package_type'] ?? '')));
        if ($packageType === '') {
            $packageType = ($parent !== null && $parent !== '') ? 'child-theme' : ($engine === 'spa-dist' ? 'spa-dist' : 'react-vite');
        }
        $allowedTypes = $bundled ? ['spa-dist', 'child-theme', 'react-vite'] : ['spa-dist', 'child-theme'];
        if (! in_array($packageType, $allowedTypes, true)) {
            throw new InvalidArgumentException('theme.json package_type must be spa-dist or child-theme.');
        }

        $minVersion = self::nullableRawString($raw['min_wentocart_version'] ?? null);
        $maxVersion = self::nullableRawString($raw['max_wentocart_version'] ?? null);
        foreach (['min_wentocart_version' => $minVersion, 'max_wentocart_version' => $maxVersion] as $label => $ver) {
            if ($ver !== null && ! preg_match('/^\d+\.\d+\.\d+/', $ver)) {
                throw new InvalidArgumentException("theme.json {$label} must be a semantic version (e.g. 1.1.0).");
            }
        }

        $entry = self::safeRelativePath($raw['entry'] ?? ($assets['entry'] ?? null));
        $assetManifest = self::safeRelativePath($raw['asset_manifest'] ?? ($assets['manifest'] ?? null));
        if ($assetManifest === null && $engine === 'spa-dist' && is_file($path.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'manifest.json')) {
            $assetManifest = 'dist/manifest.json';
        }

        return new self(
            name: $name,
            displayName: trim((string) ($raw['display_name'] ?? $raw['displayName'] ?? $name)) ?: $name,
            version: trim((string) ($raw['version'] ?? '1.0.0')) ?: '1.0.0',
            author: trim((string) ($raw['author'] ?? '')) ?: 'Unknown',
            parent: $parent,
            engine: $engine,
            description: trim((string) ($raw['description'] ?? '')),
            preview: self::nullableString($raw['preview'] ?? null),
            layouts: array_values(array_filter((array) ($raw['layouts'] ?? []), fn ($v) => is_string($v) && $v !== '')),
            slots: array_values(array_filter((array) ($raw['slots'] ?? []), fn ($v) => is_string($v) && $v !== '')),
            settings: is_array($raw['settings'] ?? null) ? $raw['settings'] : [],
            settingsSchema: is_array($raw['settings_schema'] ?? null) ? $raw['settings_schema'] : [],
            css: self::assetList($assets['css'] ?? []),
            js: self::assetList($assets['js'] ?? []),
            storefrontSettingsApply: self::storefrontSettingsApply($raw['storefront_settings_apply'] ?? null),
            path: $path,
            bundled: $bundled,
            schemaVersion: $schemaVersion,
            minWentocartVersion: $minVersion,
            maxWentocartVersion: $maxVersion,
            packageType: $packageType,
            parentVersion: self::nullableRawString($raw['parent_version'] ?? null),
            entry: $entry,
            assetManifest: $assetManifest,
            routes: self::routeList($raw['routes'] ?? []),
            requiredApis: self::stringList($raw['required_apis'] ?? []),
            requiredModules: self::stringList($raw['required_modules'] ?? []),
            capabilities: self::stringList($raw['capabilities'] ?? []),
        );
    }

    public function appliesSettingsOnStorefront(): bool
    {
        return $this->storefrontSettingsApply !== 'admin_only';
    }

    public function isChild(): bool
    {
        return $this->parent !== null && $this->parent !== '';
    }

    public function isFullOverride(): bool
    {
        return ! $this->isChild() && $this->engine === 'spa-dist';
    }

    public function hasSettingsSchema(): bool
    {
        return $this->settingsSchema !== [] && is_array($this->settingsSchema['groups'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'display_name' => $this->displayName,
            'version' => $this->version,
            'author' => $this->author,
            'parent' => $this->parent,
            'engine' => $this->engine,
            'description' => $this->description,
            'preview' => $this->preview,
            'layouts' => $this->layouts,
            'slots' => $this->slots,
            'settings' => $this->settings,
            'settings_schema' => $this->settingsSchema,
            'css' => $this->css,
            'js' => $this->js,
            'storefront_settings_apply' => $this->storefrontSettingsApply,
            'schema_version' => $this->schemaVersion,
            'min_wentocart_version' => $this->minWentocartVersion,
            'max_wentocart_version' => $this->maxWentocartVersion,
            'package_type' => $this->packageType,
            'parent_version' => $this->parentVersion,
            'entry' => $this->entry,
            'asset_manifest' => $this->assetManifest,
            'routes' => $this->routes,
            'required_apis' => $this->requiredApis,
            'required_modules' => $this->requiredModules,
            'capabilities' => $this->capabilities,
            'bundled' => $this->bundled,
            'path' => $this->path,
        ];
    }

    /**
     * Validate platform & parent version compatibility.
     *
     * @param  array<string, ThemeManifest>  $installed
     * @return list<string>
     */
    public function compatibilityErrors(string $platformVersion, array $installed = []): array
    {
        $errors = [];
        if ($this->minWentocartVersion !== null && version_compare($platformVersion, $this->minWentocartVersion, '<')) {
            $errors[] = "Theme '{$this->displayName}' requires WentoCart {$this->minWentocartVersion} or newer (current: {$platformVersion}).";
        }
        if ($this->maxWentocartVersion !== null && version_compare($platformVersion, $this->maxWentocartVersion, '>')) {
            $errors[] = "Theme '{$this->displayName}' only supports WentoCart up to {$this->maxWentocartVersion} (current: {$platformVersion}).";
        }
        if ($this->parent !== null && $this->parent !== '' && $this->parentVersion !== null) {
            $parentTheme = $installed[$this->parent] ?? null;
            if ($parentTheme && ! self::satisfiesConstraint($parentTheme->version, $this->parentVersion)) {
                $errors[] = "Theme '{$this->displayName}' requires parent '{$this->parent}' {$this->parentVersion} (installed: {$parentTheme->version}).";
            }
        }

        return $errors;
    }

    public static function satisfiesConstraint(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }
        if (preg_match('/^(>=|<=|>|<|==|=)\s*(\d+\.\d+\.\d+.*)$/', $constraint, $m)) {
            $op = $m[1] === '=' ? '==' : $m[1];

            return version_compare($version, $m[2], $op);
        }

        return version_compare($version, $constraint, '>=');
    }

    protected static function storefrontSettingsApply(mixed $value): string
    {
        $mode = is_string($value) ? strtolower(trim($value)) : 'live';

        return in_array($mode, ['live', 'admin_only'], true) ? $mode : 'live';
    }

    protected static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    protected static function nullableRawString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    protected static function safeRelativePath(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $item = str_replace('\\', '/', trim($value));
        if (str_contains($item, '..') || str_starts_with($item, '/')) {
            return null;
        }

        return ltrim($item, './');
    }

    /**
     * @return list<string>
     */
    protected static function routeList(mixed $value): array
    {
        $out = [];
        foreach ((array) $value as $item) {
            if (! is_string($item)) {
                continue;
            }
            $route = '/'.ltrim(trim($item), '/');
            if ($route === '/' || str_contains($route, '..')) {
                continue;
            }
            $out[] = $route;
        }

        return array_values(array_unique($out));
    }

    /**
     * @return list<string>
     */
    protected static function stringList(mixed $value): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($v) => is_string($v) ? trim($v) : '', (array) $value),
            fn (string $v) => $v !== ''
        )));
    }

    /**
     * @return list<string>
     */
    protected static function assetList(mixed $value): array
    {
        $out = [];
        foreach ((array) $value as $item) {
            if (! is_string($item) || $item === '') {
                continue;
            }
            $item = str_replace('\\', '/', $item);
            if (str_contains($item, '..') || str_starts_with($item, '/')) {
                continue;
            }
            $out[] = ltrim($item, './');
        }

        return array_values(array_unique($out));
    }
}
