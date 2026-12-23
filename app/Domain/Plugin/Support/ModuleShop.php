<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Checkout\Models\Cart;
use App\Domain\Localization\Models\Language;
use App\Domain\Localization\Money;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Seo\StorefrontHreflang;
use App\Domain\Seo\StorefrontStructuredData;
use App\Domain\Settings\Models\Setting;
use App\Domain\Store\StoreContext;
use Illuminate\Support\Facades\Auth;

/**
 * Public shop facts and the current visitor, for every extension.
 *
 * Extensions use this instead of config(), app(), auth() or request(), which the package scanner blocks for Safe apps:
 * those helpers also reach secrets such as the app key and database password.
 */
class ModuleShop
{
    /** Nothing here needs a capability, so the manifest is optional (core builds one for ModuleRequest). */
    public function __construct(protected ?PluginManifest $manifest = null) {}

    /** The shop's public name (store name in multi-store setups). */
    public function name(): string
    {
        $store = app(StoreContext::class)->store();
        if ($store && filled($store->name ?? null)) {
            return (string) $store->name;
        }

        return (string) Setting::getValue('shop_name', config('app.name', 'Shop'));
    }

    /** Storefront root URL without a trailing slash. */
    public function url(): string
    {
        return rtrim(StorefrontHreflang::shopRoot(), '/');
    }

    /** Absolute storefront URL for a path, with the locale prefix when the shop uses path-based languages. */
    public function urlFor(string $path = '', ?string $locale = null): string
    {
        return StorefrontStructuredData::publicUrl($path, $locale);
    }

    /** Public contact email of the shop. */
    public function email(): string
    {
        $store = app(StoreContext::class)->store();
        if ($store && filled($store->email ?? null)) {
            return (string) $store->email;
        }

        return (string) Setting::getValue('shop_email', '');
    }

    /** Language code of the current request, for example "en". */
    public function locale(): string
    {
        return (string) (app()->getLocale() ?: Language::defaultCode());
    }

    public function defaultLocale(): string
    {
        return Language::defaultCode();
    }

    /** @return list<string> Enabled language codes. */
    public function locales(): array
    {
        return Language::query()->where('is_enabled', true)->orderBy('position')->pluck('code')->map(fn ($c) => (string) $c)->all();
    }

    /** Currency the visitor is shopping in. */
    public function currency(): string
    {
        return Money::currentCode();
    }

    /** Format an amount in the visitor's currency, the same way the storefront shows prices. */
    public function formatMoney(float $amount): string
    {
        return Money::format($amount);
    }

    public function defaultCurrency(): string
    {
        return Money::defaultCode();
    }

    public function timezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    public function storeId(): int
    {
        return app(StoreContext::class)->id();
    }

    /** Signed-in storefront customer, or null for a guest. */
    public function customerId(): ?int
    {
        $id = Auth::guard('customer')->id();

        return $id !== null ? (int) $id : null;
    }

    /**
     * The visitor's current cart, or null when they have none yet. Never creates a cart.
     */
    public function cartId(): ?int
    {
        $storeId = app(StoreContext::class)->cartStoreId();
        $customerId = $this->customerId();
        if ($customerId !== null) {
            $id = Cart::query()->where('customer_id', $customerId)->where('store_id', $storeId)->value('id');

            return $id !== null ? (int) $id : null;
        }
        $token = request()->header('X-Cart-Token') ?: request()->header('X-Guest-Cart') ?: session('wento_cart') ?: request()->cookie('wento_cart');
        if (! is_string($token) || $token === '' || strlen($token) > 80) {
            return null;
        }
        $id = Cart::query()->where('session_id', $token)->whereNull('customer_id')->where('store_id', $storeId)->value('id');

        return $id !== null ? (int) $id : null;
    }
}
