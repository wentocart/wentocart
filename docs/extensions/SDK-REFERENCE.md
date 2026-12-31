# SDK reference (1.2.0)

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
| `catalog()` | `catalog.read` / `catalog.write` | products, copy, images, combinations, components, stock (`updateStock($id, 2.5, $variantId)` since 1.2.0), `feed`, `listGroupPrices`, `replaceGroupPrices` |
| `customers()` | `customers.read` / `customers.write` | `search`, `find`, `findByEmail`, `createCustomer`, groups, `setEnabled`, `setProfile`, `upsertAddress`, `isEmailVerified`, `markEmailVerified`, `sendVerificationEmail` (use these for email verification, not `setEnabled`) |
| `orders()` | `orders.write` (reads: `orders.read` or `orders.write`) | payments, fulfillment, stages, `createImported`, `splitOrder`, `createShipment`, `updateShipment`, `listShipments`; since 1.2.0 `setPlacedAt` (`orders.date`), `deleteRefusal`, `delete`, `restoreDeleted` (`orders.delete`) |
| `carts()` | `carts.read` / `carts.write` | `abandoned`, `find`, `setMeta`, `addItem`, `removeItem`, `updateItemQuantity`, `clear`; since 1.2.0 `old`, `delete`, `removeVoucher` |
| `discounts()` | `discounts.write` / `discounts.read` | since 1.2.0, see [Voucher codes](#voucher-codes) |
| `meta()` | — | `get`, `set`, `all`, `forget` |
| `mail()` | `mail.send` | `sendTemplate`, `listTemplates` |
| `pdf()` | `documents.pdf` | `renderHtml`, `mail` |
| `media()` | — | `uploadRecord`, `deleteUpload`, `storePublicImage`, `storePrivateFile`; since 1.2.0 `pictures`, `pictureFolders`, `trashPictures`, `restorePicture`, `purgePicture` (`media.clean`) |
| `wishlist()` | `wishlist.read` / `wishlist.write` | `idsFor`, `add`, `remove`, `clear` |
| `checkout()` | `checkout.adjust` / `checkout.*.filter` | `adjust`, `filterPayments`, `filterShipping` |
| `schedule()` | `schedule.tick` | `onTick` |
| `webhooks()` | `webhooks.receive` | `receive`, `url` |
| `queue()` | `queue.jobs` | `handle`, `dispatch` |
| `auth()` | `auth.*` | login resolve, register, social and magic login |
| `marketplace()` | `marketplace.read` / `.write` | sellers, products, orders, payouts, ledger |
| `payments()` / `shipping()` / `http()` | certified | drivers and outbound calls, see [Outside calls](#outside-calls) |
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

## Voucher codes

Since 1.2.0, for certified apps. An app reaches only the codes it made itself; codes and rules of the merchant or of other apps are never changed.

```php
$voucher = $this->context()->discounts()->create([
    'name' => 'Birthday', 'action' => 'percent', 'value' => 10, 'prefix' => 'BDAY-',
    'max_uses' => 1, 'customer_ids' => [$customerId], 'expires_at' => '2027-02-28 23:59',
]);
$voucher['code']; // BDAY-7KQ2M9XA
```

With `discounts.write`: `create`, `createMany` (all codes or none), `find`, `findByCode`, `codeTaken`, `page`, `update`, `setEnabled`, `delete`, `uses`, `giveBack` (after a cancelled order). With `discounts.read`: `shopCodes`, `customerCodes` and `preview`, which says what codes would save for a cart without changing it.

## Order date and order deletion

Since 1.2.0, for certified apps. `orders()->setPlacedAt($id, '2026-11-02 10:15')` moves an order with its history. `orders()->delete($id, $restock)` removes an order for good and returns an encrypted `archive`; `restoreDeleted($archive)` puts it back. Ask `deleteRefusal($id)` first. Money is never moved. Extensions can stop a deletion in `action.order.delete.before` and clean up in `action.order.delete.after`.

## Unused pictures

Since 1.2.0, for certified apps. `media()->pictures($folder)` lists uploaded pictures that no text of the database mentions. It reads the whole database once, so call it from a button or a task. `trashPictures()` checks each one again and moves it to a private folder; `restorePicture()` and `purgePicture()` finish the job.

## Microphone, camera and location

Since 1.2.0, `"browser_permissions": ["microphone", "camera", "geolocation"]` in `app.json` (with `security.csp`) lets the shop's own storefront pages ask the visitor for them while the app is enabled. List only what you need. The admin never allows them.

## Outside calls

```php
$answer = $this->context()->http()->request('PATCH', $url, ['json' => ['price' => 10], 'headers' => ['Authorization' => 'Bearer '.$token]]);
$answer['status']; $answer['json']; $answer['body'];
$answer['headers']['link']; // since 1.2.0, names in lower case

$http->request('POST', $url, ['body' => $xml, 'content_type' => 'text/xml; charset=utf-8']); // since 1.2.0
$http->request('POST', $url, ['files' => [['name' => 'image', 'contents' => $bytes, 'filename' => 'a.png', 'type' => 'image/png']], 'form' => ['model' => 'x']]); // since 1.2.0
```

Methods: GET, POST, PUT and DELETE; since 1.2.0 also PATCH and HEAD. Give one body: `json`, `form`, `body` or `files` (with `form` for text fields). Other options: `query`, `basic_auth`, `timeout`. Only public https addresses are allowed, and redirects are not followed.

## Orders from other channels

```php
$id = $orders->createImported([
    'number' => 'AMZ-702-1', 'email' => $email, 'paid' => true, 'currency' => 'EUR', 'placed_at' => '2026-12-30T09:12:00Z',
    'total' => 20, 'shipping' => 2, 'discount' => 3, 'fee' => 1, 'payment_method' => 'bank_transfer', 'shipping_method' => 'flat',
    'book_stock' => true,
    'items' => [['product_id' => 5, 'combination_id' => 12, 'sku' => 'TS-RED', 'name' => 'T-shirt', 'qty' => 2, 'unit_price' => 10]],
]);
$orders->setStatusQuiet($id, 'shipped', 'Shipped by Amazon');
```

Neither call writes to the buyer. A number that exists already returns that order, so a repeated import is safe. Use `book_stock` for orders sold just now, not for old ones; the goods may push the stock below zero, because they are sold. Since 1.2.0: `discount`, `fee`, `currency_rate`, `payment_method`, `shipping_method` (id or code), `placed_at` as the date of the order, and `book_stock`.

Your own stock changes come back in `action.inventory.changed` with the reference `ext:{vendor}/{name}` (and `#combo:{id}` for a variant). Skip those to avoid a loop.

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
