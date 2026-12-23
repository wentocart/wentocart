<?php

namespace App\Domain\Plugin;

/**
 * Lists, view slots, and storefront slots apps may extend.
 * Unknown ids are refused so a module cannot patch arbitrary SQL or HTML.
 */
final class ExtensionCatalog
{
    /** @return array<string, array{table: string, joins: array<string, array<string, string>>, selects: list<string>}> */
    public static function lists(): array
    {
        return [
            'catalog.products' => [
                'table' => 'products',
                'joins' => [
                    'suppliers' => [
                        'table' => 'supplier_translations as suppliers',
                        'first' => 'products.supplier_id',
                        'second' => 'suppliers.supplier_id',
                        'type' => 'left',
                        'wheres' => ['suppliers.language_code' => '@locale'],
                    ],
                    'brands' => [
                        'table' => 'brand_translations as brands',
                        'first' => 'products.brand_id',
                        'second' => 'brands.brand_id',
                        'type' => 'left',
                        'wheres' => ['brands.language_code' => '@locale'],
                    ],
                ],
                'selects' => ['suppliers.name', 'brands.name'],
            ],
            'orders.orders' => [
                'table' => 'orders',
                'joins' => [
                    'customers' => [
                        'table' => 'customers',
                        'first' => 'orders.customer_id',
                        'second' => 'customers.id',
                        'type' => 'left',
                    ],
                    'assignee' => [
                        'table' => 'admins as assignee',
                        'first' => 'orders.assigned_admin_id',
                        'second' => 'assignee.id',
                        'type' => 'left',
                    ],
                ],
                'selects' => ['customers.name', 'customers.email', 'assignee.name', 'assignee.email'],
            ],
            'customers.customers' => [
                'table' => 'customers',
                'joins' => [
                    'customer_groups' => [
                        'table' => 'customer_groups',
                        'first' => 'customers.customer_group_id',
                        'second' => 'customer_groups.id',
                        'type' => 'left',
                    ],
                ],
                'selects' => ['customers.notes', 'customer_groups.name'],
            ],
            'marketplace.sellers' => [
                'table' => 'sellers',
                'joins' => [],
                'selects' => ['sellers.shop_name', 'sellers.status', 'sellers.commission_rate'],
            ],
            'marketplace.seller_orders' => [
                'table' => 'seller_orders',
                'joins' => [],
                'selects' => ['seller_orders.status', 'seller_orders.gross_amount', 'seller_orders.commission_amount'],
            ],
            'marketplace.seller_payouts' => [
                'table' => 'seller_payouts',
                'joins' => [],
                'selects' => ['seller_payouts.status', 'seller_payouts.amount', 'seller_payouts.payout_method'],
            ],
        ];
    }

    /** @return list<string> */
    public static function views(): array
    {
        return [
            'admin.header.tools',
            'admin.dashboard.widget',
            'admin.navigation.sidebar',
            'admin.settings.section',
            'admin.product.edit',
            'admin.products.column',
            'admin.category.edit.tab',
            'admin.brand.edit.tab',
            'admin.supplier.edit.tab',
            'admin.discount.edit.tab',
            'admin.shipping.method.edit',
            'admin.payment.method.edit',
            'admin.order.show',
            'admin.order.show.after_payment',
            'admin.order.actions',
            'admin.order.edit.panel',
            'admin.order.edit.summary',
            'admin.order.edit.actions',
            'admin.orders.column',
            'admin.customer.show',
            'admin.customer.edit',
            'admin.customer.edit.tab',
            'admin.customers.column',
            'admin.customer.actions',
            'admin.customers.row.actions',
            'admin.seller.show',
            'admin.seller.actions',
            'storefront.head',
            'storefront.layout.body_end',
            'storefront.header.top',
            'storefront.header.notice',
            'storefront.header.before',
            'storefront.header.after',
            'storefront.navigation.primary',
            'storefront.home.body',
            'storefront.home.before',
            'storefront.home.after',
            'storefront.footer',
            'storefront.footer.before',
            'storefront.footer.after',
            'storefront.product.before',
            'storefront.product.actions',
            'storefront.product.after',
            'storefront.product.tabs',
            'storefront.product.below_trust',
            'storefront.product.buybox',
            'storefront.product.add_to_cart',
            'storefront.product.reviews',
            'storefront.product.card',
            'storefront.catalog.toolbar',
            'storefront.catalog.filters',
            'storefront.category.header',
            'storefront.category.after',
            'storefront.search.results',
            'storefront.search.suggestions',
            'storefront.login.form',
            'storefront.login.form.field',
            'storefront.signup.form.field',
            'storefront.register.fields',
            'storefront.account.menu',
            'storefront.account.dashboard',
            'storefront.account.sidebar',
            'storefront.account.addresses',
            'storefront.account.order.detail',
            'storefront.cart.sidebar',
            'storefront.cart.line',
            'storefront.cart.drawer',
            'storefront.cart.summary',
            'storefront.order.detail',
            'storefront.order.success',
            'storefront.checkout.customer',
            'storefront.checkout.address',
            'storefront.checkout.payment',
            'storefront.checkout.shipping',
            'storefront.checkout.delivery',
            'storefront.checkout.sidebar',
            'storefront.checkout.review',
            'storefront.wishlist.actions',
            'storefront.compare.actions',
            'storefront.notifications',
            'storefront.seller.dashboard',
            'storefront.seller.product.form',
            'storefront.seller.order.detail',
            'storefront.seller.payout',
            'storefront.seller.store.header',
            'storefront.seller.store.after',
        ];
    }

    /**
     * Sensitive form slots must render via structured field descriptors, never raw HTML.
     */
    public static function isStructuredOnlySlot(string $id): bool
    {
        return in_array($id, [
            'storefront.login.form',
            'storefront.login.form.field',
            'storefront.signup.form.field',
            'storefront.register.fields',
            'storefront.checkout.payment',
        ], true);
    }

    public static function hasList(string $id): bool
    {
        return isset(self::lists()[$id]);
    }

    public static function hasView(string $id): bool
    {
        return in_array($id, self::views(), true);
    }
}
