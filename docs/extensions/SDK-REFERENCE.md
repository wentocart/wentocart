# SDK reference (1.1.0)

Everything an app reaches through `$this->context()` (or `$this->ctx` in controllers). Each accessor checks the capability it needs; a missing capability throws.

Source of truth: `App\Domain\Plugin\Support\PluginContext` and the `Module*` classes next to it.

## Accessors

| Accessor | Capability | Main methods |
| --- | --- | --- |
| `settings()` | `settings` | `get`, `set`, `localized`, `file`, `fileUrl` |
| `shop()` | — | `name`, `url`, `urlFor`, `email`, `locale`, `locales`, `currency`, `formatMoney`, `timezone`, `storeId`, `customerId`, `cartId` |
| `cache()` | — | `update` (per-app cache) |
| `tables()` | `tables.own` | `rows`, `count`, `insert`, `insertOrIgnore`, `save`, `update`, `delete`, `transaction` |
| `query()` | `catalog.read` / `customers.read` / `cms.read` / `reviews.read` | `rows`, `rowsSince`, `rowsAfter`, `count`, `aggregate` |
| `catalog()` | `catalog.read` / `catalog.write` | products, copy, images, combinations, components, stock, `feed`, `listGroupPrices`, `replaceGroupPrices` |
| `customers()` | `customers.read` / `customers.write` | `search`, `find`, `findByEmail`, `createCustomer`, groups, `setEnabled`, `setProfile`, `upsertAddress`, `isEmailVerified`, `markEmailVerified`, `sendVerificationEmail` (use these for email verification, not `setEnabled`) |
| `orders()` | `orders.write` (reads: `orders.read` or `orders.write`) | payments, fulfillment, stages, `createImported`, `splitOrder`, `createShipment`, `updateShipment`, `listShipments` |
| `carts()` | `carts.read` / `carts.write` | `abandoned`, `find`, `setMeta`, `addItem`, `removeItem`, `updateItemQuantity`, `clear` |
| `meta()` | — | `get`, `set`, `all`, `forget` |
| `mail()` | `mail.send` | `sendTemplate`, `listTemplates` |
| `pdf()` | `documents.pdf` | `renderHtml`, `mail` |
| `media()` | — | `uploadRecord`, `deleteUpload`, `storePublicImage`, `storePrivateFile` |
| `wishlist()` | `wishlist.read` / `wishlist.write` | `idsFor`, `add`, `remove`, `clear` |
| `checkout()` | `checkout.adjust` / `checkout.*.filter` | `adjust`, `filterPayments`, `filterShipping` |
| `schedule()` | `schedule.tick` | `onTick` |
| `webhooks()` | `webhooks.receive` | `receive`, `url` |
| `queue()` | `queue.jobs` | `handle`, `dispatch` |
| `auth()` | `auth.*` | login resolve, register, social and magic login |
| `marketplace()` | `marketplace.read` / `.write` | sellers, products, orders, payouts, ledger |
| `payments()` / `shipping()` / `http()` | certified | drivers and outbound calls |
| `t($key, $replace, $locale)` | — | strings from `lang/{locale}.json` |

## Own tables

Declare `tables.own` and describe each table in `app.json`. Core creates `x_{vendor}_{name}_{table}` (with the shop prefix), adds new columns and indexes on update, never drops or changes existing ones, and drops the tables on uninstall.

```json
"capabilities": ["tables.own"],
"tables": {
  "points": {
    "columns": {
      "customer_id": "bigint",
      "points": "integer",
      "reason": "string:120?",
      "created_at": "datetime?"
    },
    "indexes": [["customer_id"]]
  }
}
```

Column types: `string[:length]`, `text`, `longtext`, `integer`, `bigint`, `decimal`, `boolean`, `datetime`, `json`. A trailing `?` makes a column nullable. An `id` column, if you declare one, must be a required `string` or `bigint`; otherwise core adds an auto-increment `id`. `text`, `longtext` and `json` columns cannot be indexed.

```php
$this->context()->tables()->insert('points', ['customer_id' => 5, 'points' => 20]);
$rows = $this->context()->tables()->rows('points', ['customer_id' => 5], ['created_at' => 'desc'], 20);
```

## Meta on core records

`meta()` stores small values per app on `product`, `order`, `customer`, `category`, `brand`, `cart`, `cart_item`, `order_item` and `discount_rule`. At checkout, values on the cart and its lines are copied to the order and its lines, so a gift message or engraving set on the cart can be read from the order.

```php
$this->context()->meta()->set('cart_item', $cartItemId, 'engraving', 'For Sam');
$text = $this->context()->meta()->get('order_item', $orderItemId, 'engraving');
```

## Shipping

Carriers registered through `shipping()` (certified `shipping.driver`) get this `$context` on every quote, on the checkout page, the cart estimate and split packages:

| Key | Contents |
| --- | --- |
| `destination` | `country_code` / `country`, `state` / `province`, `city`, `postal_code` / `zip`, `line1` / `street` |
| `postal_code`, `state`, `city` | The same values at the top level |
| `items` | The lines in this package: `cart_item_id`, `product_id`, `variant_id`, `sku`, `name`, `qty`, `unit_price`, `line_total`, `weight`, `weight_class`, `length`, `width`, `height`, `length_class`, `requires_shipping`, `seller_id` |
| `cart` | The cart model |
| `customer_group_id` | The shopper's group, or null |

Quotes are cached per address and items, so a changed cart gets a fresh quote.

Certified apps can change a method's price with `filter.shipping.rate` (see [EXTENSION-POINTS.md](EXTENSION-POINTS.md#hooks-hooklisten--hooks-in-appjson)).

### Shipments

```php
$orders = $this->context()->orders();
$id = $orders->createShipment($orderId, [
    'items' => [['order_item_id' => 12, 'qty' => 1]], // omit to ship everything left
    'carrier' => 'UPS',
    'tracking_number' => '1Z999',
    'tracking_url' => 'https://…', // http(s) only
    'status' => 'ready_to_ship',   // processing (default), ready_to_ship or shipped
]);
$orders->updateShipment($id, ['status' => 'delivered']);
$list = $orders->listShipments($orderId);
```

A shipment can only include quantities not yet shipped, and its status follows the normal shipment flow (no going back from shipped to processing). Customers get the usual shipment emails.

## Catalog feed and group prices

`catalog()->feed($afterId, $limit, $locale)` returns enabled, catalog-visible products ready for Google, Meta or TikTok feeds: `id`, `sku`, `type`, `title`, `description`, `url`, `image_url`, `additional_image_urls`, `price`, `sale_price`, `currency`, `availability` (`in_stock`, `backorder`, `out_of_stock`), `quantity`, `brand`, `gtin`, `mpn`, `condition`, `weight`, `weight_class`, `categories`, `seller_id`, `updated_at`. Up to 500 per page; pass `next_after_id` back to get the next page (null on the last).

```php
$after = 0;
do {
    $page = $this->ctx->catalog()->feed($after, 500);
    foreach ($page['data'] as $product) { /* … */ }
    $after = $page['next_after_id'];
} while ($after !== null);
```

`listGroupPrices($productId)` and `replaceGroupPrices($productId, $rows)` (`catalog.write`) read and replace customer-group prices. Each row: `customer_group_id`, `price`, optional `min_qty`. At most 200 rows; checkout prices use them straight away.

## Checkout adjustments

`checkout()->adjust(fn (array $cart) => [...])` returns rows with a `type`:

| Type | Effect |
| --- | --- |
| `fee` | Added to the order as a fee |
| `tax` | Added to the tax total and shown in the tax breakdown (`label`, optional `rate`). Capped at the order total |
| `credit` | Lowers the total |
| `due_now` | Part of the total paid today (deposits, partial payment) |

Each row also has `code`, `label` and `amount`.

## Webhooks from outside services

```php
$this->context()->webhooks()->receive('events', function (array $webhook) {
    $sig = (string) ($webhook['headers']['x-signature'] ?? '');
    if (! ModuleWebhooks::verifyHmac($this->settings()->get('secret'), $webhook['body'], $sig)) {
        return ['status' => 401, 'body' => ['message' => 'Bad signature']];
    }
    // $webhook: method, body (raw string), json, headers (lower-case, no cookies), query, ip
    return ['received' => true];
});

$url = $this->context()->webhooks()->url('events');
// https://shop.example/api/v1/extensions/{vendor}/{name}/webhooks/events
```

The endpoint accepts GET, POST and PUT, up to 1 MB, 120 requests a minute per address. It answers 404 when the key is unknown or the app is disabled for the store. Return an array for JSON, a string for plain text, or `['status' => …, 'body' => …]` to set the status code. `verifyHmac($secret, $body, $signature, $algo = 'sha256', $base64 = false)` accepts `sha256=…` or a bare digest, hex or base64.

## Background jobs

```php
$queue = $this->context()->queue();
$queue->handle('sync-stock', function (array $payload) { /* … */ });
$queue->dispatch('sync-stock', ['sku' => 'A1'], delaySeconds: 60);
```

Register handlers in `boot()`. Payloads must be JSON-safe and under 64 KB. Jobs retry three times (after 1 and 5 minutes) and are skipped if the app was disabled meanwhile. With the `sync` queue the job runs after the response is sent; with the `database` queue the shop's scheduler works it every minute.

## Language files

Ship `lang/{locale}.json` (for example `lang/en.json`, `lang/de.json`):

```php
$this->t('points', ['points' => 5]);       // shop locale
$this->context()->t('points', [], 'de');    // a given locale
```

Lookup falls back from `de_AT` to `de`, then `en`, then the key itself. `:name` placeholders are replaced.

## Customer email verification

Core sends, checks and records verification. An extension that adds its own flow (codes, reminders, blocking disposable domains) calls `customers()->sendVerificationEmail($id)` and `markEmailVerified($id)` (`customers.write`), reads `isEmailVerified($id)`, and listens to `action.customer.email.verified.after` (`id`, `email`, `source`: `link`, `admin` or `extension`). Do not use `setEnabled()` for verification: that flag means the admin blocked or approved the account.

## Email templates

Ship `mail/{template}.json` with `name`, `subject` and `body` (HTML). On install (and when a store first sends it) core adds it as the email template `{app-name}.{template}`, which the merchant can edit under Email templates. Updates never overwrite a merchant's edits. Send it with `mail()->sendTemplate('{app-name}.{template}', $to, $vars)`. Scripts and unsafe HTML are stripped.

## Lifecycle callbacks

Override on your `Plugin` class:

| Method | When |
| --- | --- |
| `boot()` | Every request the app is enabled for |
| `installed()` | Once, right after install. An exception here cancels the install |
| `upgraded(string $fromVersion)` | Once, on the first boot after an update to a new version. Use for data migrations |
| `uninstalling()` | Before uninstall removes the app's tables and settings |
