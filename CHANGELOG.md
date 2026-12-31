# Changelog

Notable changes to WentoCart are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Version numbers follow [Semantic Versioning](https://semver.org/).

## [1.2.0] — 2026-12-31

New functions for extensions: voucher codes, order date, order deletion, old carts, unused pictures, microphone, camera and location, and everything that connectors for marketplaces, carriers and accounting need. Extensions that worked on 1.1.0 need no change.

### Added

- **Extension SDK, voucher codes:** `discounts()` lets a certified extension create one or many codes, change, switch off and delete them, see who used them, and give a use back after a cancelled order. An extension reaches only its own codes (`discounts.write`). With `discounts.read` it can also list the shop's codes and calculate what they would save for a cart.
- **Extension SDK, orders:** `setPlacedAt()` changes the date of an order together with its history (`orders.date`). `deleteRefusal()`, `delete()` and `restoreDeleted()` remove an order for good, with an encrypted copy to put it back (`orders.delete`). New hooks `order.delete` and `order.restore`; an extension can stop a deletion.
- **Extension SDK, carts:** `old()`, `delete()` and `removeVoucher()`.
- **Extension SDK, pictures:** find uploaded pictures that nothing in the shop uses, move them aside, put them back or delete them (`media.clean`).
- **Microphone, camera and location for extensions:** an extension can ask for them with `browser_permissions` in `app.json`. They are open only on the storefront and only while such an extension is enabled.
- **Extension SDK, outside calls:** `http()` can send PATCH and HEAD, raw text such as XML, and files, and returns the response headers.
- **Extension SDK, stock:** `updateStock()` sets the stock of one variant and accepts decimals. Warehouses follow, and the change is in the stock history.
- **Extension SDK, imported orders:** `createImported()` takes discount, fee, currency rate, payment and delivery method and the real date, and with `book_stock` takes the goods out of stock.
- **Extension SDK, variants:** `product_variants` and the names of attributes and values can be read with `query()`; `listProductCombinations()` also returns barcode, sale price and image.

### Changed

- **Installer:** the first page shows which WentoCart version will be installed. It is read from the package itself.
- My account → vouchers loads only codes that belong to the customer or a customer group, so shops with thousands of codes stay fast.

### Fixed

- **Cart:** a second variant of the same product (or another booking date, bundle choice or personalisation) no longer ends in an error 500 on MySQL and MariaDB.
- **Create order and Edit order in the admin** keep the whole billing address: last name, phone, state and postcode were lost. Company, tax number and the second address line stay too while the address is the same.
- **Checkout:** carrier prices no longer stay on "Calculating…" after the customer changes country, state or postcode.
- **Imported orders** of extensions no longer send "Payment received" or an invoice to the buyer, use the exchange rate of the shop instead of 1, and are not cancelled by the unpaid order timeout.
- **Quiet status change** of extensions (`setStatusQuiet`) failed on MySQL and MariaDB. A cancelled order now also gives its goods back.
- **Attributes made by extensions:** `upsertAttributeValue()` failed on every call, and variants showed the code of a value instead of its name. "C" and "C+" stay different values.
- **Stock with decimals** is no longer cut to a whole number when an extension changes a product, when an order is cancelled or in the total of a product with variants.
- **`filter.invoice.number`** was listed but never called. A malformed number, or one that another order has, is ignored.
- **Storefront API keys:** the hourly request limit forgot its count after one second, so it hardly limited anything.
- **Extension scripts and styles:** the limit of 20 files now counts for each extension, not for all extensions together, so shops with many extensions load all of them.

### Upgrade notes

- The upgrade adds the column `extension` to `discount_rules`. Existing vouchers are not changed.
- The upgrade removes the unique key on cart and product from `cart_items`. Existing carts are not changed.
- The new rights are for certified extensions only. The merchant sees them before switching an extension on.

## [1.1.0] — 2026-12-23

Zero-core-edit theme architecture, security-hardened extension hooks/slots, and a multi-image product upload fix.

### Added

- Store health issues list the affected pages, products or images with links to edit them, and say what **Fix automatically** will change. Each automatic fix keeps a backup: see before and after, and undo it from the issue or from History.
- **System fonts** in the theme settings: the storefront uses the visitor's own fonts and makes no Google Fonts requests.
- Configure → SEO has a **Home page title** field (`{shop}` adds the shop name).
- Webhooks & web services has an **Admin API** tab: when to use a web service key or an Admin API token, how to call each one, and an example request.
- API reference pages at `/api/v1/store/docs` and `/api/v1/console/docs` (tools still get the OpenAPI JSON from the same address). The API playgrounds load from the shop itself instead of a CDN.
- Web service for shop migrations (see `docs/MIGRATING-TO-WENTOCART.md`), so a connector extension needs no core changes:
  - product images can be sent as a file upload or base64, not only a public HTTPS URL, so a local source shop can hand them over;
  - customers can be imported with their old password hash (PrestaShop, WordPress/WooCommerce, Magento 2, Odoo, bcrypt/Argon2). The customer signs in with the old password once, then it is a normal WentoCart password and the imported hash is deleted. Imports can mark emails as verified and skip the welcome email. Certified extensions can add other hash formats (`auth.password.legacy`);
  - `/api/v1/ws/redirects` creates 301 redirects from old addresses (any domain) to a path or to a product, category, CMS page or brand by id, up to 500 per call with a result per row.
- Store health → Page Inspector is now a search and social preview: enter a product ID, SKU or any page address and it loads the live page and shows its Google result and its share card (Facebook, WhatsApp, LinkedIn) from the tags the page really sends, with checks for title and description length, noindex and the share image (loads, size).
- Store health can measure the home and product page with Google PageSpeed Insights (off by default, Store health → Settings; optional free API key, stored encrypted). The Performance page shows the mobile score and real-visitor Core Web Vitals (LCP, INP, CLS) when Google has them; low scores and poor vitals become findings. A shop on localhost is reported as not measurable instead of scored.
- Store health checks category and brand pages: duplicate titles, titles over 65 characters and pages with no description, plus a critical finding when the default robots setting hides the shop (noindex).
- Store health alert email (Settings → Email, new Store health group): sent to the store email after a scan when the score drops 5 points or more, or a new critical issue appears. The existing Store health notification switches now control it.
- Store health loads the shop's own pages (home, a category, a product, a CMS page) like a visitor and checks what the active theme really sends: status, title, meta description, canonical, noindex, one H1, images without alt, HTML size and server response time. It also reads the live robots.txt (flags `Disallow: /`) and the sitemap (loads, URL count, enabled products missing from it). If the shop cannot load itself, one finding says so and nothing is guessed.
- Store health → Not found (404): storefront addresses that answered 404 are counted (path and referring site only, no IP; files like images are skipped). Each can be redirected (301) to an existing page in one step, with suggestions, or ignored. Repeated 404s show up as a finding.
- Configure → SEO shows the Store health score with a link, and labels its own cards "SEO metadata checks".
- Extensions → Browse: the marketplace link button is now **Get it**. A card shows **Install** for an extension folder the merchant copied into `extensions/` by hand, matched by folder name or by `marketplace_id` in its app.json. Theme folders in `themes/` count as installed and link to Design → Themes. A folder that is there but cannot be installed (no or broken app.json, wrong folder name, broken theme) says why on its card instead of quietly showing How to install.
- Launch checklist: each open step has **Mark as done**, for a step the merchant is happy with as it is (starter legal pages, a staging domain, keeping demo products for now). A marked step shows "Marked as done by you" with **Undo**, is shared by all admins of the shop, and becomes a normal tick once its real check passes. Admins can only mark steps they have permission to see.
- **Upgrading from 1.0.0 without SSH.** Copy the 1.1.0 files over the shop, then open the admin: every admin page shows **Finish upgrading WentoCart**. A super admin signs in there (checked against the old tables, so it works before the database is updated) and one click makes a backup, applies the database updates, adds Stripe and PayPal and ends maintenance. The storefront shows a maintenance page until then. Steps are in UPGRADE.md.
- Customer email verification now works end to end. When the shop requires verification, sign-up sends a signed link (valid 24 hours, tied to the current email address and the shop). Opening it verifies the email. The sign-in page offers "Resend verification email", which never reveals whether an account exists and is limited to 3 emails per address per 10 minutes. On the customer page, admins see a "Email verified" or "Email not verified" badge with "Send verification email" and "Mark email as verified" actions. The "Verify email" template is editable under Emails.
- Extension SDK: `customers()->isEmailVerified()`, `markEmailVerified()` and `sendVerificationEmail()`, plus the `action.customer.email.verified.after` event. Verification never changes `is_enabled`.
- Extension buttons and list row actions can POST with `post_url` and `post_data`, but only to the same extension's own `/admin/modules/{vendor}/{name}/{page}`. Core admin routes (for example enabling, resetting or installing extensions) and other extensions' pages are refused. The admin sends the row id (`row_id`, or `customer_id` on the customer list).
- **Stripe and PayPal come with every shop.** The installer adds both (and can take your keys during setup); upgrades add them to shops that never had them and keep them current. Admin → Payment methods shows a "Start taking online payments" card until they are set up.
- **Subscriptions renew automatically** with Stripe (saved card, off-session; customers confirm 3-D Secure through an emailed link) and PayPal (PayPal Vault). With nothing saved, renewals still email a payment link.
- **Saved payment methods:** customers manage them in My account → Payment methods; staff see them on the customer page; subscription pages show which method renews them.
- **Refunds:** "Refund an amount" (any amount, repeatable) next to refund-by-products; refunds made in the Stripe or PayPal dashboard sync to the order.
- **Authorize now, capture later** for Stripe and PayPal, with Capture and Void on the order. Authorized orders are created as Authorized, not Paid. Cancelling an order releases the hold.
- Provider fee, net amount, refunded amount and dispute alerts on the order payment panel.
- Stripe: Payment Element wallets (Apple Pay, Google Pay, Link), saved cards for returning customers, automatic webhook setup, wallet domain registration, statement descriptor. PayPal: Smart Buttons with Pay Later, Venmo and card fields, Pay Later messages, automatic webhook setup.
- Apple Pay domain file served from Admin → Payment methods.
- **One-click extension install** from Admin → Extensions → Browse marketplace, plus "Update to vX" for installed extensions. Downloads are checksum-verified.
- **Extension distribution:** any WentoCart shop can publish its extension products to other shops (`WENTO_MARKETPLACE_DISTRIBUTE`, `/api/v1/extensions/*`, `wento:extensions:distribution`). See docs/MARKETPLACE.md.
- Browse marketplace tab, admin search, two-row phone header with a "More" menu, and no marketing popups on cart, checkout, account and order pages.
- Payment extension API: `SavedPaymentMethods`, `PaymentVerificationResult::authorized()`, `SavedChargeResult::pending()`.

- `$this->ctx->shop()` gives extensions the shop name, URL, locale, currency, time zone, the signed-in customer and the visitor's cart. `ModuleRequest` also carries `customerId()`, `cartId()` and `locale()`.
- `PluginResponse` lets any extension return JSON, XML, CSV, a generated file, HTML or a same-shop redirect without Laravel's `response()` helper.
- `query()->rowsAfter()` reads a change feed with a stable (updated_at, id) cursor. `rows()` takes equality filters and an id cursor, and `query()->count()` counts rows. Reviews and newsletter subscribers can be queried with `reviews.read` and `customers.read`.
- Extensions can add `<meta>` tags and JSON-LD to the storefront page head with the `storefront.head` slot, and content at the end of every page with `storefront.layout.body_end`.
- `widget` slot blocks give an extension a mount point with data values that its own storefront script fills in. Its CSS and JS come from the app's `assets/` folder and load only with `storefront.assets`.
- Product slots receive `price`, `price_formatted` and `currency`. `ctx->shop()->formatMoney()` formats amounts like the storefront, and `query()->aggregate()` returns avg, sum, min or max of a column.
- Extensions now receive events core published but never fired: cart quantity changes and removals, coupons, order saves, cancellations and refunds, payment captured, failed and refunded, every customer sign-in and sign-up method, address, category, brand and supplier saves, wishlist changes, inventory movements, shipments, reviews, quote requests, seller returns, emails, other extensions being installed, enabled, disabled or uninstalled, and the schedule tick. `catalog.product.imported` can be listened to.
- "Before" listeners for cart removal, cart quantity, coupons, sign-in, registration, refunds and quote requests can stop the action by returning `['abort' => 'message']`.
- `ctx->media()->uploadRecord()` and `deleteUpload()` handle files from hosted upload fields, limited to the app's own uploads.
- Upgrading an extension to a version that asks for new capabilities shows them to the admin, and the upgrade runs only after the admin approves them.
- Certified apps can load CSS and JS on every admin page with `admin.assets.global`. Enabled payment apps' iframe origins (their `frame-src`) may use the Payment Request API through Permissions-Policy.

- Extension-owned tables: an extension declares `tables` (columns and indexes) and the `tables.own` capability in app.json. Core creates or extends them on install and update, and `$this->ctx->tables()` reads and writes them. Core tables and other extensions' tables are out of reach.

- Extension SDK support for localized product copy and SEO fields, extension-scoped short-lived cache, cart item quantity updates, and server-rendered `storefront.structured_data` nodes. Checkout hooks provide a keyed network identifier for velocity checks and the originating cart ID for redemption tracking.

- Zero-core-edit theme architecture: `themes` DB lifecycle table (`V1_1_0_ThemeLifecycle` upgrade patch), dedicated `themes_packages` & `themes_public` disks, `ThemeManifest` schema/platform version validation, `ThemeRouteRegistry` reserved-prefix protection & theme-declared route matching, atomic staging install & rollback in `ThemeInstaller`, pre-upload `themes/inspect` & `themes/rollback` admin endpoints, `dist/manifest.json` resolution in `ThemeResolver`, immutable hashed asset headers in `ThemeAssetController`, and friendly bundle fallback UI in `storefront-theme.blade.php`
- Expanded `HookCatalog`, `ActionCatalog`, and `ExtensionCatalog` with security guardrails (sensitive credential/token stripping in `HookManager::fire`, bounded pricing/tax filter outputs, and structured-only form slots)
- Expanded extension connector APIs (`ModuleQuery` with `brand_translations`, `supplier_translations`, `shipping_methods`, `payment_methods`, `order_stages`, `rowsSince()`, and secret-column blocking; `ModuleCatalogWrite` with `createNamed()`, `findBySku()`, `updateStock()`, and SSRF-safe `attachRemoteImage()`; `ModuleCustomersWrite` with `findByEmail()`, `createCustomer()`, `createGroup()`; `ModuleOrdersWrite` with `listStages()`, `createStage()`, `createImported()`, `setStatusQuiet()`, `noteRefund()`, `noteDelivery()`, `refundViaGateway()`)
- Added full extension platform infrastructure: raised certified extension limits (`max_zip_kb = 51200`, `max_certified_php_files = 250`), `ModuleMeta` (`extension_meta` table) and `ModuleMedia` sandboxed upload helper on `PluginContext`, `/m/{vendor}/{name}/{page?}` storefront extension routing (`ModuleFrontController`), `CartService` tax/totals filter hooks, `PaymentRefundService` `action.payment.refunded` hook, and `storefront.access.gate` hook for private-shop/age-gate extensions
- Lighter storefront images: uploads get WebP copies at 320 / 640 / 1280 / 1920 px (never upscaled, EXIF rotation applied, metadata stripped, transparency kept) next to the untouched original, which stays the zoom / download file. The storefront uses them through `srcset`/`sizes` with width and height set, lazy loading below the fold, and `fetchpriority="high"` only for the main product photo and the first hero slide, which the server also preloads. The product, category and theme APIs add `cover_image`, `images[].responsive`, `images[].zoom_url`, `image_responsive` and `theme.images`; no existing field changed. `php artisan wento:images:optimize` backfills copies for shops that already have images (safe to re-run); a missing copy falls back to the original and is made after the response. The bundled demo art now ships as WebP (about 75 MB less per copy), and old `.png` theme links redirect to the WebP files. The demo homepage drops from about 31 MB to about 2 MB on first load.

- Extension SDK, shipping: carriers receive `destination` (country, state, city, postal code, street) and `items` (sku, qty, weight, dimensions) on every quote, and quotes are cached per address and items. Certified apps adjust a method's price with `filter.shipping.rate`; `action.shipping.rates.collect` now fires with the rates offered. `orders()->createShipment()`, `updateShipment()` and `listShipments()`.
- Extension SDK, catalog and money: `catalog()->feed()` returns feed-ready products (url, images, price, sale price, availability, brand, GTIN/MPN); `listGroupPrices()` / `replaceGroupPrices()`; `checkout.adjust` accepts `tax` lines that count as tax and show in the tax breakdown; certified `filter.discount.eligible` can withdraw a discount.
- Extension SDK, platform: `webhooks.receive` with a public endpoint `/api/v1/extensions/{vendor}/{name}/webhooks/{key}` that passes the raw body and headers (`ModuleWebhooks::verifyHmac`); `queue.jobs` for background work (runs after the response on `sync`, the scheduler works a database queue); `meta()` for `cart_item`, `order_item` and `discount_rule`, with cart values carried to the order at checkout.
- Extension docs: new `docs/extensions/SDK-REFERENCE.md`; capability, hook and action tables regenerated from code; own tables documented as `tables.own` (Safe) instead of the certified `schema.tables`.
- Extension packages may ship `lang/{locale}.json` (`$ctx->t()`) and `mail/{template}.json` email templates, which are added on install and on first use in a store. New callbacks `installed()`, `upgraded($from)` and `uninstalling()`.
- New events: `action.review.status.after`, `action.newsletter.subscribe.after`, `action.newsletter.unsubscribe.after`.

### Changed

- **For extension developers:** the install checks are stricter than in 1.0.0, so a package that installed on 1.0.0 can be refused on 1.1.0. The checks run when an extension is installed or updated. Use `adminAssets()` (`admin.assets.global`) for scripts on admin pages, `PluginResponse` for responses, and `ModuleRequest` or `ctx->shop()` for the customer, cart and locale.

### Fixed

- API documentation and download addresses keep the shop folder when the shop is installed in one.
- After saving or running an action far down an admin page, the page scrolls up to the result message.
- **Security:** marketplace sellers could activate a paid subscription plan without paying. In 1.0.0 the Stripe, PayPal, Razorpay and PayU confirm endpoints accepted the token the purchase call had just returned to the seller. A paid plan now always stays pending until an admin confirms the payment and approves it, in every mode, sandbox included. Free plans and admin-approved money transfers work as before. Reported by Ugur Celik (ucsurf).
- Category, CMS and other storefront pages put a canonical URL without the folder for shops installed in a subfolder (for example `http://host/1-about` instead of `http://host/shop/1-about`). They now use the shop address, like product pages.
- Store health and Configure → SEO no longer flag products without their own meta title when the title pattern gives them one (`{name} | {shop}`), no longer report "missing canonical URL" (the storefront writes one; only a canonical on another site is flagged), and no longer score meta keywords, which search engines ignore. The cache check only flags a cache that keeps nothing (array/null). Checks that always passed (product schema, lazy-loading, third-party scripts) or read a template file instead of the real page (viewport, lang, Google Fonts) are now measured on the live pages.
- Updated league/commonmark to 2.11.1 (Markdown limits could be bypassed) and mtdowling/jmespath.php to 2.11.0 (possible local code execution through a shared cache folder). `composer audit` reports no advisories.
- `composer create-project` no longer tries to run database migrations (and warn that MySQL is unreachable) right after download. It prints the next step instead: `php artisan wento:install` or the /install wizard.
- Extension docs: the capability catalog listed the 1.0 set and was marked frozen. It now lists all 36 Safe and 12 Certified capabilities, generated from the code. Links to a private repository branch were removed.
- New and demo stores no longer start with a fake phone number ((+1) 1234-567-890) in the header, footer and demo privacy/contact pages; the phone is empty and hidden until the merchant sets one. The default top-bar and trust texts now read "Free shipping on orders of $75 or more", matching the sample free-shipping rule.
- Demo categories, products and CMS pages no longer seed a meta title equal to their name, which replaced the whole browser title and dropped the store name. They now get the default "Name | Store" title.
- Copying a new release over a shop reset a custom admin address to /admin, because the release zip contained `config/admin-path.php`. Release zips no longer include it; a shop without the file still uses /admin.
- The Windows release script (`package/build-test-zip.ps1`) removed every extension, so its zip had no Stripe or PayPal. It now ships exactly those two, like `build-install-zip.sh`.
- With "Customer email verification" set to required, customers who signed up with email and password could never sign in: no verification email was sent and nothing could mark the address verified.
- "Login as customer" from the admin did not sign the shopper in: it logged in on the admin session, which the storefront does not use. The admin now gets a single-use link (valid 2 minutes, same shop only) that the storefront opens on its own session. The admin permission, store policy and customer status are checked again when the link is opened.
- Marketplace: a seller order cancelled by the seller (or through a return) kept its old status while its earnings were reversed.
- Extensions could not disable a customer: the change was silently dropped.
- Virtual products can have stock tracking turned on again (limited licences or seats); it stays off by default.
- Customer groups list: filtering by number of customers failed on SQLite.
- Product URLs kept the old address within a request after the URL format or suffix changed.
- Saving a product with a translation but no default-language name now shows both errors.
- Guest storefront API responses are refreshed when settings or the catalog change, instead of serving the old body until they expire.
- Creating an account at checkout failed because the password was removed from the data returned to core by the checkout hook. Extensions still never see it.
- Invoice and slip PDFs on Windows now include local images.
- GraphQL: storefront responses were never served from cache unless the cache store was `file`; `createWishlist` returned no product id; revoking a GDPR request reported it as still pending. Two admin REST endpoints failed after the API rename; generated API docs had paths starting with `//`; the webservice list pointed at the retired `/api/v1/ws/shop`.
- The bundled Main Menu extension was refused by the package checker, which now accepts the standard folder `index.php` guard and an `i18n/ui.json` file.
- Every bundled extension folder now has the folder-listing guard, and new files in bundled extensions are no longer ignored by git.
- The extra Laravel migration files were removed; existing shops get the same changes through the 1.1.0 upgrade patches.
- Admin theme settings: the Azure preset now uses the same colours as the storefront.
- Google Shopping, Meta and TikTok feeds published two sample products instead of the shop's catalog.
- WhatsApp: the webhook address shown to merchants did not exist, and the endpoint answered Meta's check without the verify token. It now uses the extension webhook endpoint with a verify token and the app secret signature; set the new callback URL and verify token in Meta.
- Payments made with Stripe's on-page form could be taken without an order being created.
- A renewal the customer had already paid (after confirming with their bank) could be charged again by the retry.
- PayPal: a second partial refund of the same amount never went through; refund webhooks read the wrong id; the extension failed to load on Linux because of file name case.
- Background install jobs now use the same PHP version as the web installer.

- Ten bundled apps registered storefront slots that did not exist and failed when they started: Abandoned Cart, Bundles, Klarna, Loyalty, Meta, Reviews, SEO Suite, Social Login, TikTok and WhatsApp. They now use real slots and their widgets show.
- The Reviews app published a rating of 4.9 from 28 reviews for every product. It no longer outputs its own rating data; the product page already carries the real rating from approved reviews. SEO Suite no longer repeats the site's WebSite data or sets every shop's Twitter handle to @wentocart, and WhatsApp no longer shows a placeholder phone number.
- An extension update that fails while creating its tables or reading its new manifest restores the previous files and record. An install that fails removes its files, record and any tables it created.
- Uninstalling an extension also deletes its meta values, migration records, uploaded files and staged upgrade.
- Two extensions whose table names would map to the same database table are refused instead of sharing it. The unused extension migration runner, which could load arbitrary extension PHP, was removed.
- Extension sandbox: the package scanner reads PHP token by token. It blocks blocked functions reached indirectly (`\exec()`, `'system'()`, string callbacks to `array_map` and collection methods, class names built from strings, variable classes and methods), Laravel helpers such as `app()`, `config()` and `auth()` in Safe apps, vendor packages outside the SDK in Safe apps, and building SDK classes with a forged manifest. Methods that merely share a blocked name are no longer rejected.
- Extensions no longer see secret columns through the Module Query, hook payloads or marketplace reads: TOTP secrets, payment tokens, cart session IDs and seller payout and bank details are hidden. Module Query reads are limited to the current shop.
- Hook and action listeners in extensions receive plain arrays instead of live models.
- Signing a customer in (`auth.magic.login`), impersonation and gateway refunds (new `orders.refund`) are certified-only capabilities, and Safe apps cannot listen to the checkout totals, tax or price filters. Impersonation also requires the admin's customer management permission.
- Social login links to an existing account only when the provider confirms the email address is verified.
- `catalog()->attachRemoteImage` requires `http.outbound`, pins the resolved address and follows no redirects. `attachExtensionImage` checks the new image before removing the old ones.
- Saved API key fields in extension settings accept typing on the first click.
- Bundled Stripe, Airwallex and Authorize.Net, the feed and SEO apps and the main menu use the SDK instead of reaching into Laravel directly.
- Storefront pages whose URL starts with "m" (for example /men or /mobile-phones) no longer return 404. Reserved prefixes such as /pay and /up now only match whole path segments.
- POS refunds require the order management permission, refund only POS sales, and restock once when an order is fully refunded. The restock call no longer fails after the refund has gone through.
- Extension order APIs: imported orders get a generated number and are written in one transaction; refund, delivery and import notes are saved as private order comments; splitting an order moves tax with the items and carries money already paid to the new order.
- Webservice API: creating orders, shipments, order notes and tags works, a retried order import returns the existing order, and remote product images are fetched without redirects and stored through the normal product image path.
- Console sync order import writes the order, items and note in one transaction.
- Checkout totals: listeners on `filter.checkout.totals` change the parts of the total, and the grand total is recomputed from them. A tax provider's tax now flows into the grand total and the balance due.
- `catalog()->updateProduct` keeps the product's type instead of turning it into a simple product.

- Hosted extension forms accept field definitions using `key` as an alias for `name` and `help` as an alias for `hint`.

- The extension package scanner accepts the Module Context mail method while blocking native PHP mail calls.

- Express checkout (`POST /api/v1/checkout/express`) follows the same shop rules as normal checkout: catalog-only mode, closed guest checkout, the cart size limit and required terms.
- After new release files are copied over a shop whose database has not been upgraded yet, the storefront and API show the upgrade page (503) until the upgrade runs. New code no longer writes to columns the database does not have.
- The admin upgrade needs a backup from the last 24 hours that holds a database copy; ZIP upgrades also need the shop files in it. An old or failed backup no longer opens the gate.
- Uploaded and one-click release ZIPs are applied like a fresh copy: libraries, `setup/`, `public/` scripts, folder `index.php` guards and the bundled Stripe and PayPal are updated, and files the release removed are deleted. `.env`, `storage/`, `config/admin-path.php`, a SQLite database file, other extensions and child themes are kept.
- Restoring a database backup (admin and `/wento-recovery.php`) reads dumps statement by statement, so semicolons in product text, comment lines before statements and trigger blocks no longer break it. A restore with failed statements reports an error instead of claiming success.
- Orders imported by extensions outside a web request (scheduled tasks, CLI) get the shop's store, and only a customer of that store is attached.
- Fresh installs create `wento_platform_meta` and `wento_upgrade_log` under the merchant prefix; the schema dump doubled the prefix on them.
- A platform upgrade that fails part-way can be retried. The shop version is stamped only after the last patch of a version, so remaining patches are no longer skipped.

- Admin product edit multi-image upload: batch-upload all selected `images[]` in a single request instead of firing concurrent Inertia `router.post` calls that cancelled earlier uploads

## [1.0.0] — 2026-11-08

First public source release.

### Added

- Storefront with the Classic theme: home, catalog, product pages, cart, checkout, and order confirmation
- Customer account: sign in, register, password reset, orders, profile, addresses, reviews, and help
- Admin back office for catalog, orders, customers, design, and settings
- Seller marketplace (customers apply; approved sellers use a storefront dashboard)
- Browser wizard and CLI installer (`php artisan wento:install`)
- Bundled Main Menu extension
- Extension marketplace catalog (other modules install from the store, not this repository)
- Upgrade, backup, restore, and `/wento-recovery.php` for live shops
- Languages, translations, and a currency switcher
