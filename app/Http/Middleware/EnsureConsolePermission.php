<?php

namespace App\Http\Middleware;

use App\Domain\Api\Graphql\IntegrationTokenPermissions;
use App\Models\Admin;
use Laravel\Sanctum\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff permission gate for the Admin REST console (/api/v1/console/*).
 *
 * The console controllers only check "is an Admin"; the web admin wraps the same
 * screens in `permission:` middleware. This maps each console area to the slugs
 * the matching web screens require (any one is enough), so a staff role gets the
 * same access through the API as through the admin UI.
 *
 * Areas not in the map are super-admin only (deny by default): add new console
 * areas here when you add their routes.
 */
class EnsureConsolePermission
{
    /** Paths every signed-in admin may use (self-service or own checks). */
    private const OPEN = ['get', 'logout', 'update', 'profile', 'menu', 'graphql', 'dashboard', 'permissions'];

    /**
     * Ordered: first matching prefix wins, so specific paths come before general ones.
     * Value: list of permission slugs (any of), or 'super' for super admins only.
     *
     * @var array<string, list<string>|'super'>
     */
    private const MAP = [
        // Staff, roles, system: super admin only (web: `super_admin` middleware).
        'settings/users' => 'super',
        'users' => 'super',
        'settings/roles' => 'super',
        'roles' => 'super',

        // API credentials, integrations, audits.
        'settings/integrations' => ['settings.advanced'],
        'integrations' => ['settings.advanced'],
        'settings/storefront-keys' => ['settings.advanced'],
        'storefront-keys' => ['settings.advanced'],
        'configuration/api' => ['settings.advanced'],
        'api-audits' => ['settings.advanced', 'ops.activity'],
        'webhooks' => ['ops.tools', 'settings.advanced'],
        'settings/data-transfer' => ['ops.import'],
        'data-transfer-imports' => ['ops.import'],

        // Localization and tax.
        'settings/currencies' => ['localization.currencies', 'localization.manage'],
        'currencies' => ['localization.currencies', 'localization.manage'],
        'settings/exchange-rates' => ['localization.currencies', 'localization.manage'],
        'exchange-rates' => ['localization.currencies', 'localization.manage'],
        'settings/locales' => ['localization.languages', 'localization.manage'],
        'locales' => ['localization.languages', 'localization.manage'],
        'countries' => ['localization.countries', 'localization.manage'],
        'states' => ['localization.countries', 'localization.manage'],
        'settings/tax-' => ['taxes.manage'],
        'tax-' => ['taxes.manage'],

        // Store settings and design.
        'settings/stores' => ['settings.shops'],
        'stores' => ['settings.shops'],
        'settings/themes' => ['design.themes'],
        'settings/home-modules' => ['design.themes'],
        'appearance' => ['design.themes'],
        'settings/warehouses' => ['catalog.warehouses', 'catalog.inventory', 'catalog.manage'],
        'settings/return-' => ['settings.returns'],
        'configuration/slugs' => ['settings.urls', 'settings.seo'],
        'configuration' => ['settings.manage'],
        'settings' => ['settings.manage'],

        // Marketing.
        'marketing/discount-rules' => ['marketing.discounts'],
        'discounts' => ['marketing.discounts'],
        'marketing/seo' => ['settings.seo', 'cms.pages', 'catalog.products'],
        'marketing/url-rewrites' => ['settings.urls', 'settings.seo', 'cms.pages', 'catalog.products'],
        'marketing/sitemaps' => ['settings.seo'],
        'marketing/search-' => ['settings.search'],
        'marketing' => ['marketing.newsletter'],
        'newsletter-subscribers' => ['marketing.newsletter'],

        // Marketplace (web: multivendor.*).
        'marketplace/payouts' => ['multivendor.payouts'],
        'marketplace/payment-requests' => ['multivendor.payments', 'multivendor.payouts'],
        'marketplace/earnings' => ['multivendor.earnings'],
        'marketplace/transactions' => ['multivendor.ledger', 'multivendor.earnings'],
        'marketplace/commission-rules' => ['multivendor.commissions'],
        'marketplace/sellers' => ['multivendor.seller-requests', 'customers.sellers'],
        'marketplace/featured-sellers' => ['multivendor.seller-profiles', 'multivendor.seller-requests'],
        'marketplace/products' => ['multivendor.products'],
        'marketplace/product-flags' => ['multivendor.products'],
        'marketplace/flags' => ['multivendor.products'],
        'marketplace/flag-reasons' => ['multivendor.products'],
        'marketplace/orders' => ['multivendor.orders'],
        'marketplace/returns' => ['multivendor.returns'],
        'marketplace/reviews' => ['multivendor.reviews'],
        'marketplace/communications' => ['multivendor.messages'],
        'marketplace/fulfilment-carriers' => ['multivendor.shipping'],
        'marketplace/warehouses' => ['multivendor.shipping'],
        'marketplace/checkout-deals' => ['multivendor.discounts'],
        'marketplace/discount-joins' => ['multivendor.discounts'],
        'marketplace/stats' => ['multivendor.dashboard', 'multivendor.manage'],
        'marketplace/settings' => ['multivendor.settings'],
        'marketplace/landing-page' => ['multivendor.settings'],
        'marketplace/subscription-plans' => ['multivendor.settings', 'multivendor.manage'],
        'marketplace/subscriptions' => ['multivendor.settings', 'multivendor.manage'],
        'marketplace' => ['multivendor.manage'],

        // Customers.
        'customers/gdpr' => ['customers.gdpr'],
        'customers/groups' => ['customers.groups'],
        'customer-groups' => ['customers.groups'],
        'customers/reviews' => ['customers.reviews'],
        'customers' => ['customers.customers', 'customers.manage'],

        // Catalog.
        'products' => ['catalog.products', 'catalog.manage'],
        'categories' => ['catalog.categories', 'catalog.manage'],
        'attributes' => ['catalog.features', 'catalog.products', 'catalog.manage'],
        'features' => ['catalog.features', 'catalog.manage'],
        'families' => ['catalog.features', 'catalog.products', 'catalog.manage'],
        'product-templates' => ['catalog.products', 'catalog.manage'],
        'warehouses' => ['catalog.warehouses', 'catalog.inventory', 'catalog.manage'],
        'inventories' => ['catalog.inventory', 'catalog.products', 'catalog.manage'],
        'cms' => ['cms.pages', 'cms.blocks', 'cms.manage'],

        // Sales.
        'order-composer' => ['orders.manage'],
        'orders' => ['orders.manage'],
        'invoices' => ['orders.documents', 'orders.manage'],
        'shipments' => ['orders.manage'],
        'refunds' => ['orders.manage'],
        'transactions' => ['payments.manage', 'orders.manage'],
        'reorders' => ['orders.manage'],
        'carts' => ['orders.manage'],
        'bookings' => ['orders.manage'],
        'rma' => ['orders.manage', 'settings.returns'],

        // Reports.
        'metrics' => ['reports.view', 'dashboards.manage'],
        'reporting' => ['reports.view', 'dashboards.manage'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user('admin');
        if (! $admin instanceof Admin) {
            // Unauthenticated: the controller answers 401 as before.
            return $next($request);
        }

        $required = self::requiredFor($request->path());
        // An Integration token in all/custom mode is limited to its frozen slugs,
        // whoever owns it: the owner's super-admin role must not widen it.
        $scoped = self::scopedTokenSlugs($admin);

        if ($required === null) {
            // Self-service account changes (email/password) need the owner's own
            // session or login token, never a scoped integration credential.
            if ($scoped !== null && self::firstSegment($request->path()) === 'update') {
                return self::deny();
            }

            return $next($request);
        }
        if ($scoped === null && $admin->isSuperAdmin()) {
            return $next($request);
        }

        if ($required !== 'super') {
            foreach ($required as $slug) {
                if ($admin->hasPermission($slug)) {
                    return $next($request);
                }
            }
        }

        return self::deny();
    }

    private static function deny(): Response
    {
        return response()->json([
            'message' => 'You do not have permission to perform this action.',
            'error' => 'forbidden',
        ], 403);
    }

    /**
     * Frozen slugs of the bound Integration token when it is scoped (all/custom
     * mode without '*'); null for sessions, login tokens and '*' tokens.
     *
     * @return list<string>|null
     */
    public static function scopedTokenSlugs(Admin $admin): ?array
    {
        $token = $admin->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return null;
        }
        $frozen = IntegrationTokenPermissions::frozenSlugs(is_array($token->abilities) ? $token->abilities : []);
        if ($frozen === null || in_array('*', $frozen, true)) {
            return null;
        }

        return $frozen;
    }

    private static function firstSegment(string $path): string
    {
        $rel = preg_replace('#^/?api/v\d+/console/?#', '', trim($path, '/')) ?? '';

        return explode('/', $rel)[0];
    }

    /**
     * Null when open to every admin; otherwise 'super' or the accepted slugs.
     *
     * @return list<string>|'super'|null
     */
    public static function requiredFor(string $path): array|string|null
    {
        $rel = preg_replace('#^/?api/v\d+/console/?#', '', trim($path, '/')) ?? '';
        $first = explode('/', $rel)[0];
        if (in_array($first, self::OPEN, true)) {
            return null;
        }
        // Order composer lives under /customers/{id}/order-composer: it creates orders.
        if (preg_match('#^customers/\d+/order-composer#', $rel)) {
            return self::MAP['order-composer'];
        }
        foreach (self::MAP as $prefix => $required) {
            $isPartial = str_ends_with($prefix, '-');
            if ($rel === $prefix || str_starts_with($rel, $prefix.'/') || ($isPartial && str_starts_with($rel, $prefix))) {
                return $required;
            }
        }

        return 'super';
    }
}
