# WentoCart Extension Marketplace

Catalog for installable extensions. **Do not add packages to farm a count** — every extension needs a product plan before it ships.

Today the in-repo shelf is intentionally small:

- `weblytic/wtsstripe` — certified Stripe payments
- `weblytic/mainmenu` — storefront main menu (default-enabled)

Public / third-party marketplace maturity is a **post-release** track, not a checklist to close by cloning banners.

## How it works

1. `catalog.json` lists published extensions (vendor, name, category, description).
2. `GET /api/v1/extensions/marketplace` returns that list plus locally discoverable packages from `extensions/`.
3. Merchants install via **Admin → Extensions** (`LocalExtensionCatalog`).

## Adding an extension

Only after product sign-off:

1. Implement under `extensions/{vendor}/{name}/` with a valid `app.json`.
2. Append metadata to `catalog.json` if it should appear in the public list.

```json
{
  "vendor": "acme",
  "name": "gift-wrap-pro",
  "display_name": "Gift Wrap Pro",
  "version": "1.0.0",
  "category": "shipping",
  "description": "Advanced gift wrap options.",
  "homepage": "https://example.com/gift-wrap-pro",
  "source": "remote"
}
```
