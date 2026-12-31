# Published extension points

Extensions may only use ids from these catalogs. Unknown ids are refused.

Source of truth in code:

- `App\Domain\Plugin\ExtensionCatalog`
- `App\Domain\Plugin\HookCatalog`
- `App\Domain\Plugin\ActionCatalog`
- `App\Domain\Plugin\Capabilities`

## Capabilities (declare in `app.json`)

### Safe

| Capability | Meaning |
| --- | --- |
| `admin.page` | Add an admin settings page (core renders the form) |
| `settings` | Store its own settings |
| `storefront.slot` | Show text in published storefront slots |
| `hook.listen` | React to published shop events |
| `admin.menu` | Add a left-menu group for this app |
| `admin.pages` | Host admin pages (core renders the page document) |
| `admin.assets` | Load CSS/JS on this app own admin pages only |
| `list.extend` | Add columns to published admin lists |
| `view.slot` | Add blocks on published admin view pages |
| `account.menu` | Add items to the customer account menu |
| `storefront.pages` | Host storefront pages under /m/{vendor}/{name} |
| `catalog.read` | Read catalog tables through the Module Query |
| `cms.read` | Read CMS pages, menus, URL rewrites, and languages through the Module Query |
| `catalog.write` | Create, update, or delete simple products through core catalog APIs |
| `customers.read` | Read customer tables through the Module Query |
| `customers.write` | Assign customer groups, enable/disable accounts, and update profile fields |
| `mail.send` | Send email through the shop mailer using enabled templates |
| `checkout.adjust` | Add validated cart fees or due-today amounts at checkout |
| `checkout.payment.filter` | Hide payment methods at checkout by custom rules |
| `checkout.shipping.filter` | Hide shipping methods at checkout by custom rules |
| `orders.write` | Record payments, fulfillment details, and assign orders to staff |
| `documents.pdf` | Generate PDF documents (and email them through the shop mailer) |
| `auth.login.resolve` | Resolve username or alternate login to a customer email |
| `auth.register` | Configure registration (pending approval, extra handling after signup) |
| `auth.social.login` | Sign in or create customers via verified social OAuth profiles |
| `storefront.assets` | Load declared CSS/JS assets on the storefront |
| `carts.read` | Read abandoned carts (customer email for reminders; never session ids) |
| `carts.write` | Store small allowlisted key/value meta on a cart (delivery date, options) |
| `schedule.tick` | Run timed work when the shop schedule tick fires (cron) |
| `webhooks.receive` | Receive webhooks from outside services |
| `queue.jobs` | Run work in the background |
| `wishlist.read` | Read a customer wishlist product ids |
| `wishlist.write` | Add or remove products on a customer wishlist |
| `marketplace.read` | Read marketplace sellers, products, orders, payouts, and ledger balances |
| `tables.own` | Keep its own data in tables declared in app.json (core tables are never touched) |
| `reviews.read` | Read product reviews through the Module Query |

Tables of its own: declare `tables.own` and define each table in `app.json` (see [SDK-REFERENCE.md](SDK-REFERENCE.md#own-tables)). This is the normal way to keep app data; `schema.tables` is only for certified apps that need raw prefixed tables.

### Certified (signed packages only)

| Capability | Meaning |
| --- | --- |
| `payment.driver` | Take payment |
| `shipping.driver` | Quote shipping |
| `http.outbound` | Call listed remote URLs |
| `schema.tables` | Create prefixed tables |
| `orders.read` | Read order data |
| `checkout.payment.ui` | Provide inline payment UI on checkout |
| `security.csp` | Declare browser CSP sources required by this extension |
| `marketplace.write` | Update marketplace seller status, product approval, order status, commissions, and payouts |
| `auth.magic.login` | Sign in a customer via verified magic link / passwordless token |
| `auth.customer.impersonate` | Trigger core-enforced customer impersonation from an authenticated admin session |
| `auth.password.legacy` | Check imported customer password hashes in a format core does not know (`$this->auth()->passwordScheme()`; migration extensions) |
| `orders.refund` | Refund orders through the payment gateway |
| `admin.assets.global` | Load CSS/JS on every admin page |

## Storefront / admin view slots (`ExtensionCatalog::views`)

Register with `$this->slots()->on('{id}', function (array $ctx) { … })`.

| Slot id | Where it renders (Classic) | Typical payload |
| --- | --- | --- |
| `storefront.header.top` | Header top | context varies |
| `storefront.header.notice` | Header notice strip | often via hook |
| `storefront.home.body` | Home body | — |
| `storefront.footer` | Footer | — |
| `storefront.product.actions` | Product buy box (next to Add to cart / Wishlist) | `id`, `name`, `category_ids` |
| `storefront.product.below_trust` | Product page, **under** Secure Payments | `id`, `name`, `category_ids` |
| `storefront.product.buybox` | Hide price, quantity, or Add to cart. Return flags, not blocks: `['hide_price' => true, 'hide_qty' => true, 'hide_cart' => true]` | `id`, `name`, `category_ids` |
| `storefront.product.after` | Product page, **after** related / also-like | `id`, `name`, `category_ids` |
| `storefront.product.tabs` | Product tabs area | `id`, `name`, `category_ids` |
| `storefront.category.after` | Category page after listing | category context |
| `storefront.account.menu` | Account menu | Optional `icon`: kit id, emoji, Font Awesome class, image URL, or inline SVG. |
| `storefront.register.fields` | Registration form extra fields (`type: field`) | — |
| `storefront.cart.sidebar` | Cart summary sidebar | totals context |
| `storefront.cart.line` | Under each cart line, and under that line in checkout summary | `id`, `product_id`, `qty`, `name` |
| `storefront.order.detail` | Customer order page (table, pay link, donation) | `id`, `number` |
| `storefront.checkout.payment` | Checkout under payment methods | — |
| `storefront.checkout.shipping` | Checkout under shipping methods (pickup picker) | — |
| `storefront.checkout.delivery` | Checkout delivery-date / rate UI | — |
| `storefront.checkout.sidebar` | Checkout order summary sidebar | — |
| `admin.product.edit` | Admin product edit | product context |
| `admin.order.show.after_payment` | Admin order detail, **after Payment** | `id`, `number` |
| `admin.order.actions` | Admin order header, **before More Actions** (button or link blocks) | `id`, `number` |
| `admin.order.show` | Same region (legacy id; prefer `after_payment`) | `id`, `number` |
| `admin.customer.show` | Admin customer view | customer context |

**Placement rule:** choose a published slot id. Buy-box buttons use `storefront.product.actions`. Broader PDP content uses `storefront.product.after` / `.tabs`. Home, category, header, and footer each have their own ids above. New areas require a core catalog entry + theme render point.

Return a list of document blocks (e.g. `type: button` with `modal`), or `[]` to show nothing.

### Order detail (Store Credit and similar)

Register `admin.order.show.after_payment` with `view.slot`. Core sanitizes blocks. Do not return HTML.

```php
$this->slots()->on('admin.order.show.after_payment', function (array $ctx) {
    return [
        [
            'type' => 'card',
            'title' => 'Store Credit',
            'text' => 'Used on this order: 12.00',
        ],
        [
            'type' => 'table',
            'columns' => [
                ['key' => 'date', 'label' => 'Date'],
                ['key' => 'note', 'label' => 'Note'],
                ['key' => 'amount', 'label' => 'Amount'],
            ],
            'rows' => [
                ['date' => '1 Sep 2026', 'note' => 'Refund voucher', 'amount' => '+60.00'],
            ],
        ],
    ];
});
```

## Admin lists (`list.extend`)

Published list ids: `catalog.products`, `orders.orders`, `customers.customers`.  
Joins and selects are allowlisted in `ExtensionCatalog::lists()`.

## Hooks (`hook.listen` + `hooks` in `app.json`)

| Hook | Notes |
| --- | --- |
| `storefront.header.notice` | Mutate header notice payload |
| `storefront.product.tabs` | Product tabs hook surface |
| `catalog.product.saved` | After product save (informational) |
| `checkout.cart.updated` | Cart changed |
| `checkout.order.placed` | Order placed |
| `payment.drivers` | Reserved certified lane |
| `shipping.carriers` | Reserved certified lane |
| `admin.dashboard.cards` | Dashboard cards |
| `filter.checkout.totals` | Certified. Adjust checkout totals (clamped) |
| `filter.tax.calculate` | Certified. Replace the tax amount (clamped) |
| `filter.shipping.rate` | Certified. Change one shipping method's price. Payload: `price`, `method_id`, `code`, `driver`, `currency`, `destination`, `items`, `cart_subtotal`, `cart_weight`, `customer_group_id`. Only `price` may change; it never goes below 0. Applied wherever the method is priced, so the shown and charged price match |
| `filter.discount.eligible` | Certified. Withdraw a discount rule for this cart. Return `eligible => false`; an app can never make a rule apply |
| `filter.order.number` / `filter.invoice.number` | Certified. Number formats. Return `number`. The invoice hook also gets `sequence`, `order_id`, `order_number`, `order_date` and `store_id`; letters, digits, space and `. _ / -`, up to 48 characters, and no number twice (called since 1.2.0) |
| `action.shipping.rates.collect` | Read-only notice with the rates offered (`cart_id`, `currency`, `destination`, `rates`) |
| `view.{slot}` | Mirror of each view slot id |
| `action.{name}.before` / `.after` | See actions below |

`HookCatalog::published()` is the full list (storefront and admin slots, marketplace events, module lifecycle). Hooks that change money are certified-only, and what they return is clamped by `HookCatalog::clampFilterResult()`.

## Actions (`ActionCatalog`)

Listen with `$this->actions()->before('catalog.product.save', …)` (requires matching `hooks` entry). Safe apps **cannot abort** core writes.

| Action name |
| --- |
| `catalog.product.save` |
| `catalog.product.delete` |
| `catalog.product.imported` |
| `catalog.category.save` |
| `catalog.brand.save` |
| `catalog.supplier.save` |
| `customer.save` |
| `customer.delete` |
| `customer.login` |
| `customer.register` |
| `customer.email.verified` |
| `customer.address.save` |
| `cart.add` |
| `cart.update` |
| `cart.delete` |
| `order.create` |
| `order.save` |
| `order.status` |
| `order.cancel` |
| `order.refund` |
| `checkout.place` |
| `quote.request` |
| `review.submit` |
| `review.status` |
| `newsletter.subscribe` |
| `newsletter.unsubscribe` |
| `discount.apply` |
| `mail.send` |
| `seller.save` |
| `seller.status` |
| `seller.product.save` |
| `seller.product.status` |
| `seller.order.split` |
| `seller.order.status` |
| `seller.payout` |
| `seller.transaction` |
| `seller.return` |

`review.status` sends `id`, `product_id`, `customer_id`, `rating`, `status`, `from` (null when the review is new). `newsletter.subscribe` / `.unsubscribe` send `id`, `email`.

## Page documents

Hosted pages and slot blocks use a small allowlisted vocabulary (`text`, `button`, `form`, `table`, `list`, …). Core sanitizes hrefs and module submit paths (`/api/v1/modules/{vendor}/{name}/{page}`).

Admin `button` blocks and list row `actions` may also POST as the signed-in admin with `post_url` (plus optional `post_data`, string values only). The URL must be your own extension's page, `/admin/modules/{vendor}/{name}/{page}`: anything else, including `/admin/extensions/*` and other extensions' pages, is dropped. The POST reaches your page controller's `store()` with `row_id` (hosted lists) or `customer_id` (customer list) added.

Hosted **admin indexes** use document key `list` (not a slot `table`). Core renders Catalog checkboxes + Bulk actions and POSTs `{ list_action, ids }` to `store()`. See [CODING-STANDARD.md](CODING-STANDARD.md#hosted-admin-lists). Do not import admin React from a zip.
