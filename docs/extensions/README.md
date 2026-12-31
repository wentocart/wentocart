# Extension developer handbook

WentoCart extensions live under **`extensions/{vendor}/{name}/`**. Merchants manage them from **Design → Extensions** (Install, Enable, Disable, Uninstall, Delete). Bundled modules ship in the merchant zip. Uploads and marketplace installs land in the same folder.

This handbook is the standard for structure, naming, and APIs.

- Short contract: [EXTENSIONS.md](../EXTENSIONS.md)
- Longer SDK notes: [APPS.md](../APPS.md)

## Build your first extension

```bash
# From a WentoCart source checkout
php artisan wento:make-app acme/hello-banner --title="Hello banner"
# → extensions/acme/hello-banner/

# Edit app.json + src/Plugin.php (stay on published APIs)

php artisan wento:app-pack acme/hello-banner
# → plugin-packs/acme-hello-banner.zip

# Admin → Design → Extensions → Upload → Enable
```

Active catalog: [`extensions/weblytic/wtsstripe`](../../extensions/weblytic/wtsstripe), [`extensions/weblytic/mainmenu`](../../extensions/weblytic/mainmenu) (primary storefront navigation).

Older sample extensions (Razorpay, FedEx, DHL, international shipping, demo and learning kits) are not part of the release. Use the bundled Stripe and PayPal extensions in `extensions/weblytic/` as working examples.

```bash
php artisan wento:app-pack weblytic/wtsstripe
```

## Handbook

| Doc | What it covers |
| --- | --- |
| [SECURE-AND-OPEN.md](SECURE-AND-OPEN.md) | Free community product: secure + open (read first) |
| [SECURE-DOOR-CATALOG.md](SECURE-DOOR-CATALOG.md) | **Frozen** Safe / Secure / More secure door list |
| [CRUD.md](CRUD.md) | Create / Read / Update / Delete for extension vs core data |
| [STOREFRONT.md](STOREFRONT.md) | My Account menu, hosted shopper tables, PDP/home/header slots, order events, email |
| [examples/storefront-account-list.md](examples/storefront-account-list.md) | **Copy-paste** Classic DataTable (store credit list) |
| [RECIPES-PRIME-MEMBERSHIP.md](RECIPES-PRIME-MEMBERSHIP.md) | Real-world Prime Membership mapped to Secure+Open APIs |
| [RECIPES-B2B-BATCH.md](RECIPES-B2B-BATCH.md) | BNPL, dealership, CRM, admin validate, custom register, product addons |
| [RECIPES-OPS-BATCH.md](RECIPES-OPS-BATCH.md) | Abandoned cart, staff assign, delivery-date price, bulk sale_price, invoices |
| [STRUCTURE.md](STRUCTURE.md) | Required folders, file names, namespaces |
| [CODING-STANDARD.md](CODING-STANDARD.md) | PHP rules, BasePlugin API, menus vs Design link, settings, lists, KPIs |
| [UI.md](UI.md) | **Visual contract** — KPI cards, Add to cart buttons, admin vs storefront; start here for “it doesn’t look like Products” |
| [EXTENSION-POINTS.md](EXTENSION-POINTS.md) | Published slots, lists, hooks, actions |
| [SDK-REFERENCE.md](SDK-REFERENCE.md) | Every `$this->context()` API: own tables, meta, shipping context and shipments, feed, group prices, checkout adjustments, webhooks, background jobs, language files, email templates, lifecycle |
| [CHECKLIST.md](CHECKLIST.md) | Pre-upload checklist |

## Rules in one line

**Secure in every work:** zip only talks to **published** menus, pages, slots, lists, hooks, and write APIs. Core validates. No Laravel routes, no Inertia React, no class interceptors, no arbitrary hooks, no raw `DB::`.

Install **rejects** zips that break [STRUCTURE.md](STRUCTURE.md) (see `StructureValidator`).

Merchant **sees capabilities** before Enable — informed choice plus hard platform limits.

## Where code lives

| Path | Role |
| --- | --- |
| `extensions/{vendor}/{name}/` | **Only** on-disk home (source checkout + merchant zip + Upload/Marketplace). Catalog currently ships `weblytic/wtsstripe` only. |
| `plugin-packs/{vendor}-{name}.zip` | Local pack output — gitignored, not shipped to merchants |
| `storage/app/plugin-uploads/` | Temp unpack staging only (scan, then move into `extensions/`) |

Vendor and name must match `^[a-z][a-z-]{1,32}$` (letters + hyphens, no digits).

### Lifecycle

| State | Meaning |
| --- | --- |
| Available | On disk; not in DB — **Install** |
| Installed + disabled | DB row, off — **Enable** |
| Installed + enabled | Running |
| Uninstall | Remove DB row; **files stay** |
| Delete | Remove folder from disk (and unregister if needed) |

Default install/enable matrix: `config('wento.apps.defaults')` (applied on fresh shop install).

## Phase 2 (planned)

- More storefront / admin slots as merchants need them
- Certified payment/shipping drivers + marketplace signing
- `wento:app-validate` CLI before upload
- More recipe extensions generated from this standard
- Optional admin “Extension points” map (list every published id)

**1.1.0 SDK** (own tables, meta, shipments, feed, group prices, tax adjustments, webhooks, background jobs, language files, email templates, lifecycle callbacks): see [SDK-REFERENCE.md](SDK-REFERENCE.md).

**1.2.0 SDK** (voucher codes, order date and deletion, old carts, unused pictures, microphone, camera and location, outside calls, orders from other channels): same page.

**Shipped for Prime + Partial Payment + common catalog modules:** `catalog.write`, `customers.write`, `mail.send`, `checkout.adjust`, `checkout.payment.filter`, `checkout.shipping.filter`, `orders.write`, `documents.pdf`, `auth.login.resolve`, cart/checkout slots.
