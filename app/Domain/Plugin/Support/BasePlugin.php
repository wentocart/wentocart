<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\Support\PluginContext;

abstract class BasePlugin
{
    public function __construct(protected PluginContext $ctx) {}

    public function context(): PluginContext
    {
        return $this->ctx;
    }

    public function boot(): void {}

    /** After a fresh install (tables exist, settings empty). Throw to refuse the install; it is undone. */
    public function installed(): void {}

    /** Once, on the first request after an update to this version. */
    public function upgraded(string $fromVersion): void {}

    /** Before uninstall removes this app's tables, settings and stored data. */
    public function uninstalling(): void {}

    /**
     * Declared admin UI. Core renders this with the official kit.
     * Hosted module pages use page documents; apps do not ship Inertia React.
     *
     * @return array{title?: string, hint?: string, fields?: list<array<string, mixed>>}
     */
    public function adminSchema(): array
    {
        return [];
    }

    public function saveSettings(array $values): void
    {
        $this->settings()->fill($values);
    }

    /**
     * @param  array<string, scalar|null>  $replace
     */
    protected function t(string $key, array $replace = [], ?string $locale = null): string
    {
        return $this->ctx->t($key, $replace, $locale);
    }

    protected function settings(): PluginSettings
    {
        return $this->ctx->settings();
    }

    protected function hooks(): PluginHooks
    {
        return $this->ctx->hooks();
    }

    protected function lists(): PluginLists
    {
        return $this->ctx->lists();
    }

    protected function slots(): PluginSlots
    {
        return $this->ctx->slots();
    }

    protected function menu(): PluginMenu
    {
        return $this->ctx->menu();
    }

    protected function pages(): PluginPages
    {
        return $this->ctx->pages();
    }

    protected function actions(): PluginActions
    {
        return $this->ctx->actions();
    }

    protected function query(): ModuleQuery
    {
        return $this->ctx->query();
    }

    protected function catalog(): ModuleCatalogWrite
    {
        return $this->ctx->catalog();
    }

    protected function customers(): ModuleCustomersWrite
    {
        return $this->ctx->customers();
    }

    protected function customersRead(): ModuleCustomersRead
    {
        return $this->ctx->customersRead();
    }

    protected function mail(): ModuleMail
    {
        return $this->ctx->mail();
    }

    protected function checkout(): ModuleCheckout
    {
        return $this->ctx->checkout();
    }

    protected function orders(): ModuleOrdersWrite
    {
        return $this->ctx->orders();
    }

    protected function discounts(): ModuleDiscounts
    {
        return $this->ctx->discounts();
    }

    protected function marketplace(): ModuleMarketplace
    {
        return $this->ctx->marketplace();
    }

    /**
     * Enqueue declared CSS/JS assets on the storefront (requires storefront.assets).
     *
     * @param  array{css?: list<string>, js?: list<string>}  $assets
     */
    protected function storefrontAssets(array $assets): void
    {
        ModuleBuses::addStorefrontAssets($this->ctx->manifest(), $assets);
    }

    /**
     * Load CSS/JS from assets/ on every admin page (requires admin.assets.global, certified apps only).
     *
     * @param  array{css?: list<string>, js?: list<string>}  $assets
     */
    protected function adminAssets(array $assets): void
    {
        ModuleBuses::addAdminAssets($this->ctx->manifest(), $assets);
    }

    protected function pdf(): ModulePdf
    {
        return $this->ctx->pdf();
    }

    protected function auth(): ModuleAuth
    {
        return $this->ctx->auth();
    }

    protected function carts(): ModuleCarts
    {
        return $this->ctx->carts();
    }

    protected function wishlist(): ModuleWishlist
    {
        return $this->ctx->wishlist();
    }

    protected function schedule(): ModuleSchedule
    {
        return $this->ctx->schedule();
    }

    protected function payments(): PluginPayments
    {
        return $this->ctx->payments();
    }

    protected function shipping(): PluginShipping
    {
        return $this->ctx->shipping();
    }

    protected function http(): PluginHttp
    {
        return $this->ctx->http();
    }
}
