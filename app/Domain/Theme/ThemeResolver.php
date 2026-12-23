<?php

namespace App\Domain\Theme;

use App\Domain\Catalog\Services\ResponsiveImages;
use App\Domain\Localization\Money;
use App\Domain\Store\Models\Store;
use App\Domain\Store\StoreContext;
use App\Support\WebBase;

class ThemeResolver
{
    public function __construct(protected ThemeRegistry $themes) {}

    public function active(?Store $store = null): ThemeManifest
    {
        $resolved = $this->resolveActiveWithStatus($store);
        if ($resolved['theme'] instanceof ThemeManifest) {
            return $resolved['theme'];
        }

        return $this->themes->classic();
    }

    /**
     * Resolve the active theme without silent fallback to Classic.
     *
     * @return array{theme: ?ThemeManifest, requested: string, error: ?string}
     */
    public function resolveActiveWithStatus(?Store $store = null): array
    {
        $store ??= app(StoreContext::class)->store();
        $code = $this->themes->canonical($store?->theme);
        $preview = request()->cookie('theme_preview');
        if (is_string($preview) && $preview !== '' && auth('admin')->check() && $this->themes->exists($preview)) {
            $code = $this->themes->canonical($preview);
        }

        $theme = $this->themes->get($code);
        if (! $theme) {
            return [
                'theme' => null,
                'requested' => $code,
                'error' => "Active theme '{$code}' is missing or could not be loaded.",
            ];
        }

        return [
            'theme' => $theme,
            'requested' => $code,
            'error' => null,
        ];
    }

    /**
     * Merge defaults → theme.json chain → shop theme_settings. Shop wins.
     *
     * @return array<string, mixed>
     */
    public function settings(?ThemeManifest $theme = null, ?Store $store = null): array
    {
        $store ??= app(StoreContext::class)->store();
        $theme ??= $this->active($store);
        $merged = $this->baseDefaults($theme);
        $chain = array_reverse($this->chain($theme));
        foreach ($chain as $item) {
            $merged = $this->mergeSettings($merged, $item->settings);
        }

        $overlay = $store?->theme_settings;
        if (is_array($overlay) && $overlay !== []) {
            $merged = $this->mergeSettings($merged, $overlay);
        }

        if (isset($merged['colors']) && is_array($merged['colors'])) {
            $merged['colors'] = ThemeSettingsCatalog::ensureReadableContrast($merged['colors']);
        }
        if (isset($merged['home']['hero']) && is_array($merged['home']['hero'])) {
            $merged['home']['hero'] = ThemeSettingsCatalog::sanitizeHeroForDisplay($merged['home']['hero']);
        }

        $logoUrl = is_string($merged['logo_url'] ?? null) ? trim($merged['logo_url']) : '';
        if (ThemeSettingsCatalog::isBundledDefaultLogo($logoUrl)) {
            $merged['logo_url'] = ThemeSettingsCatalog::DEFAULT_LOGO_URL;
        }
        $faviconUrl = is_string($merged['favicon_url'] ?? null) ? trim($merged['favicon_url']) : '';
        if (ThemeSettingsCatalog::isBundledDefaultFavicon($faviconUrl)) {
            $merged['favicon_url'] = ThemeSettingsCatalog::DEFAULT_FAVICON_URL;
        }

        return ThemeSettingsCatalog::presentFooter($merged);
    }

    /**
     * Public CSS URLs, parent first then child.
     *
     * @return list<string>
     */
    public function cssUrls(?ThemeManifest $theme = null): array
    {
        $theme ??= $this->active();
        $urls = [];
        foreach (array_reverse($this->chain($theme)) as $item) {
            foreach ($item->css as $rel) {
                $urls[] = $this->publicUrl($item->name, $rel);
            }
            if (is_file($item->path.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'overrides.css')) {
                $urls[] = $this->publicUrl($item->name, 'assets/overrides.css');
            }
        }

        return array_values(array_unique(array_filter($urls)));
    }

    /**
     * @return list<string>
     */
    public function jsUrls(?ThemeManifest $theme = null): array
    {
        $theme ??= $this->active();
        $leaf = $this->leaf($theme);
        $urls = [];
        foreach ($leaf->js as $rel) {
            $urls[] = $this->publicUrl($leaf->name, $rel);
        }

        return array_values(array_unique(array_filter($urls)));
    }

    public function engine(?ThemeManifest $theme = null): string
    {
        $theme ??= $this->active();
        $leaf = $this->leaf($theme);
        if ($leaf->engine === 'spa-dist' && ! $leaf->isChild()) {
            return 'spa-dist';
        }

        return 'react-vite';
    }

    public function previewUrl(ThemeManifest $theme): ?string
    {
        $file = $theme->preview ?: 'preview.svg';
        $public = public_path('themes/'.$theme->name.'/'.$file);
        $source = $theme->path.DIRECTORY_SEPARATOR.$file;
        if (is_file($public) || is_file($source)) {
            return WebBase::url('themes/'.$theme->name.'/'.$file);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function bootPayload(?Store $store = null): array
    {
        $resolved = $this->resolveActiveWithStatus($store);
        $theme = $resolved['theme'];
        if (! $theme) {
            return [
                'name' => $resolved['requested'],
                'display_name' => $resolved['requested'],
                'parent' => null,
                'engine' => 'spa-dist',
                'version' => '0.0.0',
                'schema_version' => 1,
                'settings' => [],
                'settings_schema' => null,
                'css' => [],
                'js' => [],
                'routes' => [],
                'extends_classic' => false,
                'bundle_error' => $resolved['error'],
            ];
        }

        $settings = $this->settings($theme, $store);
        $engine = $this->engine($theme);
        $css = $this->cssUrls($theme);
        $js = $this->jsUrls($theme);
        $bundleError = null;

        if ($engine === 'spa-dist') {
            $dist = $this->resolveDistAssets($theme);
            if ($dist['css'] !== []) {
                $css = array_values(array_unique(array_merge($css, $dist['css'])));
            }
            if ($dist['js'] !== []) {
                $js = array_values(array_unique(array_merge($js, $dist['js'])));
            }
            if ($js === []) {
                $bundleError = $dist['error'] ?? "Compiled JS entry for theme '{$theme->name}' could not be found.";
            }
        }

        // Bundled theme PNGs became WebP masters in 1.1.0: point saved settings at them,
        // then expose srcset data for every local image the settings reference.
        $publicSettings = WebBase::prefixPublicMedia(ResponsiveImages::upgradeLegacyUrls($settings));
        try {
            $images = app(ResponsiveImages::class)->presentSettings($publicSettings);
        } catch (\Throwable) {
            $images = [];
        }

        return [
            'name' => $theme->name,
            'display_name' => $theme->displayName,
            'parent' => $theme->parent,
            'engine' => $engine,
            'version' => $theme->version,
            'schema_version' => $theme->schemaVersion,
            'settings' => Money::convertDisplayCopy($publicSettings),
            'images' => (object) $images,
            'settings_schema' => $theme->hasSettingsSchema() ? $theme->settingsSchema : null,
            'css' => $css,
            'js' => $js,
            'routes' => $theme->routes,
            'extends_classic' => $theme->name === ThemeRegistry::CLASSIC || $theme->parent === ThemeRegistry::CLASSIC,
            'bundle_error' => $bundleError,
        ];
    }

    /**
     * Resolve compiled CSS/JS from dist/manifest.json or dist/index.html.
     *
     * @return array{css: list<string>, js: list<string>, error: ?string}
     */
    public function resolveDistAssets(ThemeManifest $theme): array
    {
        $css = [];
        $js = [];
        $manifestRel = $theme->assetManifest ?: 'dist/manifest.json';
        $manifestPath = $theme->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $manifestRel);

        if (is_file($manifestPath)) {
            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            if (is_array($decoded)) {
                $baseDir = trim(dirname($manifestRel), '.');
                $prefix = $baseDir !== '' ? $baseDir.'/' : '';
                foreach ($decoded as $chunk) {
                    if (! is_array($chunk) || empty($chunk['isEntry'])) {
                        continue;
                    }
                    if (! empty($chunk['file']) && is_string($chunk['file'])) {
                        $js[] = $this->publicUrl($theme->name, $prefix.ltrim($chunk['file'], '/'));
                    }
                    foreach ((array) ($chunk['css'] ?? []) as $cssFile) {
                        if (is_string($cssFile) && $cssFile !== '') {
                            $css[] = $this->publicUrl($theme->name, $prefix.ltrim($cssFile, '/'));
                        }
                    }
                }
            }
        }

        if ($js === []) {
            $indexHtml = $theme->path.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'index.html';
            if (is_file($indexHtml)) {
                $html = (string) file_get_contents($indexHtml);
                if (preg_match_all('/<script[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
                    foreach ($m[1] as $src) {
                        $rel = ltrim((string) preg_replace('#^/?themes/'.preg_quote($theme->name, '#').'/#', '', $src), '/');
                        if (! str_starts_with($rel, 'dist/')) {
                            $rel = 'dist/'.$rel;
                        }
                        $js[] = $this->publicUrl($theme->name, $rel);
                    }
                }
                if (preg_match_all('/<link[^>]+rel=["\']stylesheet["\'][^>]+href=["\']([^"\']+)["\']/i', $html, $m)) {
                    foreach ($m[1] as $href) {
                        $rel = ltrim((string) preg_replace('#^/?themes/'.preg_quote($theme->name, '#').'/#', '', $href), '/');
                        if (! str_starts_with($rel, 'dist/')) {
                            $rel = 'dist/'.$rel;
                        }
                        $css[] = $this->publicUrl($theme->name, $rel);
                    }
                }
            }
        }

        return [
            'css' => array_values(array_unique($css)),
            'js' => array_values(array_unique($js)),
            'error' => $js === [] ? "Missing compiled dist entry for theme '{$theme->name}'." : null,
        ];
    }

    /**
     * Theme-authored settings use their own defaults; Classic keeps the catalog defaults.
     *
     * @return array<string, mixed>
     */
    protected function baseDefaults(ThemeManifest $theme): array
    {
        if ($theme->hasSettingsSchema()) {
            return [];
        }

        $layout = (string) (($theme->settings['home']['layout'] ?? '') ?: '');
        if ($layout !== '' && $layout !== 'classic') {
            return [];
        }

        return ThemeSettingsCatalog::defaults();
    }

    /**
     * Merged theme.json defaults without shop overlay (for admin + normalization).
     *
     * @return array<string, mixed>
     */
    public function themeDefaults(?ThemeManifest $theme = null, ?Store $store = null): array
    {
        $store ??= app(StoreContext::class)->store();
        $theme ??= $this->active($store);
        $merged = $this->baseDefaults($theme);
        foreach (array_reverse($this->chain($theme)) as $item) {
            $merged = $this->mergeSettings($merged, $item->settings);
        }

        if (isset($merged['colors']) && is_array($merged['colors'])) {
            $merged['colors'] = ThemeSettingsCatalog::ensureReadableContrast($merged['colors']);
        }

        return $merged;
    }

    /**
     * @return list<ThemeManifest>
     */
    public function chain(ThemeManifest $theme): array
    {
        $chain = [];
        $guard = 0;
        $current = $theme;
        while ($current && $guard < 4) {
            $chain[] = $current;
            if (! $current->parent) {
                break;
            }
            $parent = $this->themes->get($current->parent);
            if (! $parent || $parent->name === $current->name) {
                break;
            }
            $current = $parent;
            $guard++;
        }

        return $chain;
    }

    protected function leaf(ThemeManifest $theme): ThemeManifest
    {
        return $theme;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
     * @return array<string, mixed>
     */
    protected function mergeSettings(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && ! array_is_list($value)) {
                $base[$key] = $this->mergeSettings($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    protected function publicUrl(string $theme, string $rel): string
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        $url = WebBase::url('themes/'.$theme.'/'.$rel);
        foreach ([public_path('themes/'.$theme.'/'.$rel), base_path('themes/'.$theme.'/'.$rel)] as $file) {
            if (is_file($file)) {
                return $url.'?v='.filemtime($file);
            }
        }

        return $url;
    }
}
