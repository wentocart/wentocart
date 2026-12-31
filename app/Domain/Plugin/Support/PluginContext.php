<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\PluginManifest;

class PluginContext
{
    public function __construct(protected PluginManifest $manifest) {}

    public function id(): string
    {
        return $this->manifest->id();
    }

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function settings(): PluginSettings
    {
        return new PluginSettings($this->manifest);
    }

    /** Shop name, URLs, locale, currency, and the current visitor's customer and cart. */
    public function shop(): ModuleShop
    {
        return new ModuleShop($this->manifest);
    }

    public function cache(): ModuleCache
    {
        return new ModuleCache($this->manifest);
    }

    public function tables(): ModuleTables
    {
        return new ModuleTables($this->manifest);
    }

    public function hooks(): PluginHooks
    {
        return new PluginHooks($this->manifest);
    }

    public function lists(): PluginLists
    {
        return new PluginLists($this->manifest);
    }

    public function slots(): PluginSlots
    {
        return new PluginSlots($this->manifest);
    }

    public function menu(): PluginMenu
    {
        return new PluginMenu($this->manifest);
    }

    public function pages(): PluginPages
    {
        return new PluginPages($this->manifest);
    }

    public function actions(): PluginActions
    {
        return new PluginActions($this->manifest);
    }

    public function query(): ModuleQuery
    {
        return new ModuleQuery($this->manifest);
    }

    public function catalog(): ModuleCatalogWrite
    {
        return new ModuleCatalogWrite($this->manifest);
    }

    public function customers(): ModuleCustomersWrite
    {
        return new ModuleCustomersWrite($this->manifest);
    }

    public function customersRead(): ModuleCustomersRead
    {
        return new ModuleCustomersRead($this->manifest);
    }

    public function mail(): ModuleMail
    {
        return new ModuleMail($this->manifest);
    }

    public function checkout(): ModuleCheckout
    {
        return new ModuleCheckout($this->manifest);
    }

    public function orders(): ModuleOrdersWrite
    {
        return new ModuleOrdersWrite($this->manifest);
    }

    /** Voucher codes of this app (requires discounts.write). */
    public function discounts(): ModuleDiscounts
    {
        return new ModuleDiscounts($this->manifest);
    }

    public function pdf(): ModulePdf
    {
        return new ModulePdf($this->manifest);
    }

    public function auth(): ModuleAuth
    {
        return new ModuleAuth($this->manifest);
    }

    public function marketplace(): ModuleMarketplace
    {
        return new ModuleMarketplace($this->manifest);
    }

    public function carts(): ModuleCarts
    {
        return new ModuleCarts($this->manifest);
    }

    public function meta(): ModuleMeta
    {
        return new ModuleMeta($this->manifest);
    }

    public function media(): ModuleMedia
    {
        return new ModuleMedia($this->manifest);
    }

    public function wishlist(): ModuleWishlist
    {
        return new ModuleWishlist($this->manifest);
    }

    public function schedule(): ModuleSchedule
    {
        return new ModuleSchedule($this->manifest);
    }

    /** @var array<string, array<string, string>> */
    private static array $strings = [];

    /**
     * Translate with the app's own lang/{locale}.json ({"points.earned": "You earned :points points"}).
     * Uses the shopper's locale (or $locale), then English, then the key itself. :placeholders are replaced.
     *
     * @param  array<string, scalar|null>  $replace
     */
    public function t(string $key, array $replace = [], ?string $locale = null): string
    {
        $locale = strtolower((string) ($locale ?: app()->getLocale()));
        $text = $this->strings($locale)[$key]
            ?? $this->strings(explode('-', str_replace('_', '-', $locale))[0])[$key]
            ?? $this->strings('en')[$key]
            ?? $key;
        if ($replace !== []) {
            uksort($replace, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
            foreach ($replace as $name => $value) {
                $text = str_replace(':'.$name, (string) $value, $text);
            }
        }

        return $text;
    }

    /** @return array<string, string> */
    private function strings(string $locale): array
    {
        $locale = preg_replace('/[^a-z0-9_-]/', '', $locale) ?? '';
        $cacheKey = $this->manifest->id().'@'.$locale;
        if (! array_key_exists($cacheKey, self::$strings)) {
            $file = rtrim($this->manifest->path, '/\\').'/lang/'.$locale.'.json';
            $data = $locale !== '' && is_file($file) && filesize($file) < 524288 ? json_decode((string) file_get_contents($file), true) : null;
            self::$strings[$cacheKey] = is_array($data) ? array_filter($data, 'is_string') : [];
        }

        return self::$strings[$cacheKey];
    }

    public function webhooks(): ModuleWebhooks
    {
        return new ModuleWebhooks($this->manifest);
    }

    public function queue(): ModuleQueue
    {
        return new ModuleQueue($this->manifest);
    }

    public function payments(): PluginPayments
    {
        return new PluginPayments($this->manifest);
    }

    public function shipping(): PluginShipping
    {
        return new PluginShipping($this->manifest);
    }

    public function http(): PluginHttp
    {
        return new PluginHttp($this->manifest);
    }
}

class PluginLists
{
    public function __construct(protected PluginManifest $manifest) {}

    public function extend(string $list, callable $callback): void
    {
        ModuleBuses::extendList($this->manifest, $list, $callback);
    }
}

class PluginSlots
{
    public function __construct(protected PluginManifest $manifest) {}

    public function on(string $area, callable $callback): void
    {
        ModuleBuses::slot($this->manifest, $area, $callback);
    }
}

class PluginMenu
{
    public function __construct(protected PluginManifest $manifest) {}

    /**
     * @param  array<string, mixed>  $group
     */
    public function group(array $group): void
    {
        ModuleBuses::menu($this->manifest, $group);
    }
}

class PluginPages
{
    public function __construct(protected PluginManifest $manifest) {}

    public function admin(string $page, string $class): void
    {
        ModuleBuses::adminPage($this->manifest, $page, $class);
    }

    public function front(string $page, string $class, bool $auth = true): void
    {
        ModuleBuses::frontPage($this->manifest, $page, $class, $auth);
    }
}

class PluginActions
{
    public function __construct(protected PluginManifest $manifest) {}

    public function before(string $action, callable $callback): void
    {
        ModuleBuses::before($this->manifest, $action, $callback);
    }

    public function after(string $action, callable $callback): void
    {
        ModuleBuses::after($this->manifest, $action, $callback);
    }
}
