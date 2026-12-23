# Marketplace: one-click install and publishing extensions

## For shop owners

**Admin → Extensions → Browse marketplace** lists everything on the WentoCart marketplace.

- **Install**: free extensions install with one click (super admins only).
- **Update to vX**: shown on an installed extension when the marketplace has a newer version. The update is
  staged; click **Upgrade** on the extension to apply it. Settings are kept.
- **Paid extensions**: buy on the marketplace, then upload the zip with **Install Extension**.

Every download must come over HTTPS, be under 50 MB, and match the checksum the marketplace publishes. The
zip then goes through the same checks as a manual upload (structure, security scan, signatures for
certified apps, new permissions need approval).

Settings (`.env`):

| Variable | Default | Meaning |
|---|---|---|
| `WENTO_MARKETPLACE_URL` | `https://marketplace.wentocart.com` | Marketplace address |
| `WENTO_MARKETPLACE_BROWSE` | `true` | Show the Browse marketplace tab |
| `WENTO_MARKETPLACE_CONNECTED` | `true` | One-click install and update checks |

## Publishing extensions from your own WentoCart shop

A WentoCart shop can act as a marketplace for other shops.

1. Set `WENTO_MARKETPLACE_DISTRIBUTE=true` in `.env`.
2. For each extension, create a product and attach the extension zip (it must contain `app.json` with
   `vendor`, `name` and `version`).
   - **Free:** attach the zip as a public **document**. Any shop can install it with one click.
   - **Paid:** attach it as a **paid** file. It is listed with a link to buy and is never downloadable
     without an order.
3. Upload a new zip with a higher `version` to publish an update. The newest version wins.
4. Preview what is published: `php artisan wento:extensions:distribution --fresh`.

Only enabled products visible in the catalog are published. The list is cached for 10 minutes
(`WENTO_MARKETPLACE_DISTRIBUTE_CACHE_MINUTES`).

### API

| Endpoint | Returns |
|---|---|
| `GET /api/v1/extensions/catalog?q=` | `{items: [{id, vendor, name, version, display_name, type, description, requires, free, price, product_id, sku, product_url, sha256, size}]}` |
| `GET /api/v1/extensions/versions` | `{versions: {"vendor/name": "1.2.0"}}` |
| `GET /api/v1/extensions/{vendor}/{name}/download` | The zip (free only; `402` with `product_url` for paid). Headers `X-Content-SHA256`, `X-Extension-Version`. |
