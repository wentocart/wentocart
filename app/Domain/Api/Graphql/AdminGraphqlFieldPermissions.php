<?php

namespace App\Domain\Api\Graphql;

use App\Http\Middleware\EnsureConsolePermission;
use App\Models\Admin;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;

/**
 * Security: one permission gate for every top-level field of the admin GraphQL API.
 *
 * Resolvers check permissions unevenly (some call assert*(), many did not), so any staff
 * account or scoped integration token could read orders, customers and settings, or call
 * mutations its role does not grant. Each root field is mapped from the words in its name
 * to the same permission slugs the admin UI and console REST routes use. Unmapped fields
 * need a super admin, so a new resolver is closed until it is mapped.
 */
final class AdminGraphqlFieldPermissions
{
    /** Root fields every signed-in admin may call (own profile, menu, dashboard). */
    private const OPEN = [
        '__schema', '__type', '__typename',
        'dashboard', 'statsAdminDashboard',
        'adminMenu', 'getAdminMenu',
        'adminPermissions', 'getAdminPermissions',
        'readAdminProfile', 'adminProfile',
    ];

    /**
     * Ordered: first rule whose words all appear in the field name wins.
     * Value is 'super' or the accepted slugs (any one is enough).
     *
     * @var list<array{0: list<string>, 1: list<string>|'super'}>
     */
    private const RULES = [
        // Staff accounts and roles.
        [['user'], 'super'],
        [['role'], 'super'],

        // API credentials and integrations.
        [['integration'], ['settings.advanced']],
        [['token'], ['settings.advanced']],
        [['storefront', 'api', 'key'], ['settings.advanced']],
        [['api', 'audit'], ['settings.advanced', 'ops.activity']],
        [['data', 'transfer'], ['ops.import']],

        // Tax before rates/currencies.
        [['tax'], ['taxes.manage']],
        [['currency'], ['localization.currencies', 'localization.manage']],
        [['exchange'], ['localization.currencies', 'localization.manage']],
        [['locale'], ['localization.languages', 'localization.manage']],

        // Store setup and design.
        [['store'], ['settings.shops']],
        [['theme'], ['design.themes']],
        [['appearance'], ['design.themes']],
        [['warehouse'], ['catalog.warehouses', 'catalog.inventory', 'catalog.manage']],
        [['inventory'], ['catalog.inventory', 'catalog.products', 'catalog.manage']],
        [['return', 'reason'], ['settings.returns']],
        [['rma'], ['orders.manage', 'settings.returns']],
        [['configuration'], ['settings.manage']],

        // Discount rules before carts; carts/composer before coupons (applying a coupon
        // to an admin cart is an order task).
        [['discount', 'rule'], ['marketing.discounts']],
        [['composer'], ['orders.manage']],
        [['cart'], ['orders.manage']],

        // Customers.
        [['gdpr'], ['customers.gdpr']],
        [['price'], ['catalog.products', 'catalog.manage']],
        [['group'], ['customers.groups']],
        [['review'], ['customers.reviews']],
        [['customer'], ['customers.customers', 'customers.manage']],

        // Marketing and SEO.
        [['coupon'], ['marketing.discounts']],
        [['promotion'], ['marketing.discounts']],
        [['discount'], ['marketing.discounts']],
        [['sitemap'], ['settings.seo']],
        [['url'], ['settings.urls', 'settings.seo']],
        [['redirect'], ['settings.urls', 'settings.seo']],
        [['synonym'], ['settings.search']],
        [['search'], ['settings.search']],
        [['subscriber'], ['marketing.newsletter']],
        [['newsletter'], ['marketing.newsletter']],
        [['campaign'], ['marketing.newsletter']],
        [['marketing'], ['marketing.newsletter']],

        // Catalog and content.
        [['category'], ['catalog.categories', 'catalog.manage']],
        [['attribute'], ['catalog.features', 'catalog.products', 'catalog.manage']],
        [['product'], ['catalog.products', 'catalog.manage']],
        [['catalog'], ['catalog.products', 'catalog.manage']],
        [['cms'], ['cms.pages', 'cms.blocks', 'cms.manage']],

        // Sales.
        [['invoice'], ['orders.documents', 'orders.manage']],
        [['transaction'], ['payments.manage', 'orders.manage']],
        [['payment'], ['payments.manage', 'orders.manage']],
        [['return'], ['orders.manage']],
        [['withdrawal'], ['orders.manage']],
        [['order'], ['orders.manage']],
        [['reorder'], ['orders.manage']],
        [['returnable'], ['orders.manage']],
        [['shipment'], ['orders.manage']],
        [['refund'], ['orders.manage']],
        [['booking'], ['orders.manage']],

        // Reports.
        [['reporting'], ['reports.view', 'dashboards.manage']],
        [['stats'], ['reports.view', 'dashboards.manage']],
        [['report'], ['reports.view', 'dashboards.manage']],
    ];

    /**
     * Name of the first root field the admin may not call, or null when all are allowed.
     */
    public static function firstDenied(Admin $admin, DocumentNode $document, ?string $operationName): ?string
    {
        foreach (self::rootFields($document, $operationName) as $field) {
            if (! self::allows($admin, self::requiredFor($field))) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<string>|'super'|null null when open to every admin
     */
    public static function requiredFor(string $field): array|string|null
    {
        if (in_array($field, self::OPEN, true)) {
            return null;
        }
        $words = self::words($field);
        foreach (self::RULES as [$needles, $required]) {
            if (array_diff($needles, $words) === []) {
                return $required;
            }
        }

        return 'super';
    }

    /**
     * @param  list<string>|'super'|null  $required
     */
    private static function allows(Admin $admin, array|string|null $required): bool
    {
        if ($required === null) {
            return true;
        }
        $scoped = EnsureConsolePermission::scopedTokenSlugs($admin);
        if ($scoped === null && $admin->isSuperAdmin()) {
            return true;
        }
        if ($required === 'super') {
            return false;
        }
        foreach ($required as $slug) {
            if ($admin->hasPermission($slug)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lower-case singular words of a camelCase field name: adminSettingsTaxRates →
     * [admin, setting, tax, rate].
     *
     * @return list<string>
     */
    private static function words(string $field): array
    {
        $parts = preg_split('/(?<=[a-z0-9])(?=[A-Z])|_/', $field) ?: [];
        $words = [];
        foreach ($parts as $part) {
            $w = strtolower($part);
            if (str_ends_with($w, 'ies')) {
                $w = substr($w, 0, -3).'y';
            } elseif (str_ends_with($w, 'sses') || str_ends_with($w, 'xes')) {
                $w = substr($w, 0, -2);
            } elseif (str_ends_with($w, 's') && ! str_ends_with($w, 'ss') && $w !== 'stats' && $w !== 'cms') {
                $w = substr($w, 0, -1);
            }
            $words[] = $w;
        }

        return $words;
    }

    /**
     * Root field names of the operation that will run (fragments on the root resolved).
     *
     * @return list<string>
     */
    public static function rootFields(DocumentNode $document, ?string $operationName): array
    {
        $fragments = [];
        $operations = [];
        foreach ($document->definitions as $definition) {
            if ($definition instanceof FragmentDefinitionNode) {
                $fragments[$definition->name->value] = $definition;
            } elseif ($definition instanceof OperationDefinitionNode) {
                $operations[] = $definition;
            }
        }
        // Check every operation when the name is missing or unknown: execution will
        // either pick one of them or fail, so this never lets a denied field through.
        $selected = array_values(array_filter(
            $operations,
            fn (OperationDefinitionNode $op) => $operationName !== null && $op->name?->value === $operationName,
        ));
        if ($selected === []) {
            $selected = $operations;
        }

        $names = [];
        foreach ($selected as $op) {
            self::collect($op->selectionSet, $fragments, $names, []);
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string, FragmentDefinitionNode>  $fragments
     * @param  list<string>  $names
     * @param  array<string, true>  $seen
     */
    private static function collect(?SelectionSetNode $set, array $fragments, array &$names, array $seen): void
    {
        if ($set === null) {
            return;
        }
        foreach ($set->selections as $selection) {
            if ($selection instanceof FieldNode) {
                $names[] = $selection->name->value;
            } elseif ($selection instanceof InlineFragmentNode) {
                self::collect($selection->selectionSet, $fragments, $names, $seen);
            } elseif ($selection instanceof FragmentSpreadNode) {
                $name = $selection->name->value;
                if (isset($fragments[$name]) && ! isset($seen[$name])) {
                    self::collect($fragments[$name]->selectionSet, $fragments, $names, $seen + [$name => true]);
                }
            }
        }
    }
}
