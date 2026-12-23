# Moving a shop to WentoCart (for connector authors)

A migration connector (PrestaShop, WooCommerce, Magento, Shopify, Bagisto, Odoo, …) reads the
old shop and writes into WentoCart through the **web service**. It needs no change to WentoCart
core files.

## Access

Create a key in **Operate → Webhooks & web services → Create service key** with only the scopes
the import needs (`catalog.write`, `customers.write`, `orders.write`, plus `.read` to check
results). Send it as `Authorization: Bearer <key>` to `/api/v1/ws/...`.

Do not use an admin API token (`/admin/settings/integrations`) for this: it acts as a full admin.

The web service allows 60 requests a minute per key. Use the batch endpoints where they exist, and
plan large catalogs as a background job that can resume.

## Order of import

1. Languages, currencies, countries and taxes: check that what the old shop uses exists
   (`GET /languages`, `/currencies`, `/countries`, `/tax-classes`).
2. Categories, then brands, suppliers and tags.
3. Products (`POST /products`), combinations (`PUT /products/{id}/combinations`), stock
   (`PATCH /stock`), then images (below).
4. Customers (below), then addresses (`POST /addresses`) and customer groups.
5. Orders (`POST /orders`).
6. Redirects from every old address to its new page (below).

Keep your own map of old ID → new ID, so a run that stops can resume without duplicates.

## Product images

`POST /products/{id}/images` takes **one** of:

| Field | Use when |
| --- | --- |
| `file` | multipart upload of the image file |
| `content` | base64 image data (a `data:image/...;base64,` prefix is allowed), with optional `filename` |
| `url` | the image is on a public `https` address |

Use `file` or `content` when the old shop is not on the internet (for example a local PrestaShop).
Optional: `alt`, `is_cover`. Images go through the same checks as an admin upload.

## Customers and their passwords

`POST /customers` (and `PATCH /customers/{id}`) accept, besides the usual fields:

| Field | Meaning |
| --- | --- |
| `password_hash` + `password_scheme` | the customer's password hash from the old shop |
| `email_verified` | `true` when the old shop had verified the email |
| `send_welcome_email` | `false` so migrated customers do not get a welcome email (default `true`) |

The customer signs in with their **old password**. On the first successful sign-in it becomes
their WentoCart password and the imported hash is deleted. A password reset or change also deletes
it. The hash is never returned by the API.

Built-in `password_scheme` values:

| Scheme | Old shop | `password_hash` value |
| --- | --- | --- |
| `bcrypt` | PrestaShop 1.7+, Bagisto, Laravel apps | the `$2y$…` hash as stored |
| `argon2` | apps using PHP `password_hash()` with Argon2 | the `$argon2id$…` hash |
| `phpass` | WordPress / WooCommerce before 6.8 | the `$P$…` hash |
| `wordpress` | WordPress / WooCommerce 6.8+ | the `$wp$2y$…` hash |
| `prestashop_md5` | PrestaShop 1.5 / 1.6 | `<_COOKIE_KEY_>:<md5 hash>` |
| `magento2` | Magento 2 | the stored `hash:salt:version` |
| `odoo_pbkdf2` | Odoo | the `$pbkdf2-sha512$…` hash |

Shopify does not export password hashes: import Shopify customers without one and let them use
"Forgot password".

A certified extension with the capability `auth.password.legacy` can add other formats:

```php
$this->auth()->passwordScheme('acme_sha1', fn (string $hash, string $password): bool =>
    hash_equals($hash, sha1($password)));
```

## Redirects (keep Google rankings)

`POST /redirects` with one redirect, or `{"redirects": [...]}` with up to 500:

| Field | Meaning |
| --- | --- |
| `from` | the old address, as a path or full URL on the old domain, without `?query` |
| `to` | the new address on this shop, **or** |
| `to_type` + `to_id` | `product`, `category`, `cms` or `brand` and its new WentoCart id |
| `language_code` | optional; in language-in-path mode a leading `/en/` sets it |

Each row answers `created`, `updated` or its errors, so one bad row does not stop the batch. A
redirect is refused when `from` is a live page of this shop or the target does not exist.
Visitors and search engines get a 301. `GET /redirects` lists them; `DELETE /redirects/{id}`
removes one.

Old addresses that differ only by `?query` (for example `index.php?id_product=12`) cannot be
redirected one by one.
