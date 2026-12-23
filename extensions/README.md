# Extensions

Installable apps live on disk as:

```text
extensions/{vendor}/{name}/
```

Merchants manage them in **Design → Extensions** (Install / Enable / Disable / Delete).

## Shipped with WentoCart (community)

| ID | Author | Type | Fresh install |
|----|--------|------|---------------|
| `weblytic/wtsstripe` | Weblytic Labs | Certified payment | Available (install when you need Stripe) |
| `weblytic/mainmenu` | Weblytic Labs | Safe | Enabled (storefront navigation) |

Only the **`weblytic/`** vendor ships in the merchant zip. Author for those apps is **Weblytic Labs**.

## For extension authors (git clone)

| Path | Role |
|------|------|
| `wento/sample-kit` | Reference Safe app (menus, pages, slots, account hooks). **Not** in the merchant zip. |
| `php artisan wento:make-app acme/hello-banner` | Scaffold a new app |
| `php artisan wento:app-pack vendor/name` | Build an installable zip |

Handbook: [docs/extensions/README.md](../docs/extensions/README.md)  
Secure + open rules: [docs/extensions/SECURE-AND-OPEN.md](../docs/extensions/SECURE-AND-OPEN.md)

Do not put PHP under `public/`. Deleting an extension from Design → Extensions removes its folder under `extensions/`.
