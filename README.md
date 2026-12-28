# WentoCart: open-source multi-vendor ecommerce platform for Laravel and React

WentoCart is a free, self-hosted ecommerce platform built on Laravel 13 and React. Run one online store or a multi-vendor marketplace on your own server, with no platform fees.

**[Live demo](https://demo.wentocart.com/)** (no sign-up) · **[Watch the 2-minute demo](https://youtu.be/mKY0Rj4kDbc)** · **[Download](https://wentocart.com/download/)** · **[Documentation](https://wentocart.com/documentation/)** · **[Free extensions](https://marketplace.wentocart.com/)** · **[Forum](https://forum.wentocart.com/)**

[![License: OSL-3.0](https://img.shields.io/badge/license-OSL--3.0-0B57D0)](LICENSE)
[![Release](https://img.shields.io/github/v/release/wentocart/wentocart)](https://github.com/wentocart/wentocart/releases)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](docs/INSTALL.md)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20)](https://laravel.com)

<a href="https://youtu.be/mKY0Rj4kDbc"><img src="https://i.ytimg.com/vi/mKY0Rj4kDbc/maxresdefault.jpg" alt="Watch the WentoCart demo video on YouTube (2 min 15 s)" width="640"></a>

*Full demo in 2 minutes: the shop, the admin, sellers and commission.*

![WentoCart admin dashboard with orders, revenue and store activity](https://wentocart.com/wp-content/themes/wentocart/assets/home-admin-dashboard-20261027.png)

## Why WentoCart

- **Multi-vendor in core:** sellers sign up, manage products and orders in their own dashboard, and you earn a commission. No paid add-on.
- **Payments included:** Stripe and PayPal come with every shop, with partial refunds, authorize and capture, and subscription renewals.
- **B2B selling:** customer groups, group prices and quote requests.
- **500+ free extensions and themes** on the [WentoCart Marketplace](https://marketplace.wentocart.com/).
- **Built to extend:** an extension SDK with its own tables, webhooks and background jobs, plus REST and GraphQL APIs.
- **Your server, your data:** open source under OSL-3.0.

Moving from Shopify, WooCommerce, Magento or PrestaShop? See [how the platforms compare](https://wentocart.com/compare/) and [what can be moved](https://wentocart.com/move-to-wentocart/).

## Features

- **Storefront:** home, catalog, product pages, cart, one-page checkout and order confirmation
- **Customer accounts:** sign-in, orders, addresses, reviews and help
- **Catalog:** products, categories, brands, combinations, reviews and Q&A
- **Admin:** catalog, orders, customers, design and settings, built with Inertia and React
- **International:** languages, translations and a currency switcher
- **SEO:** Laravel sends titles, descriptions, canonical links and structured data before React loads. Store health finds page and SEO problems.
- **AI tools:** content assistant and chatbots for customers and staff

## Stack

| Layer | Technology |
| --- | --- |
| Backend | Laravel 13, PHP 8.3+, MySQL or MariaDB |
| Admin | Inertia.js + React, cookie session (`auth:admin`) |
| Storefront | React (Vite) on the same origin (`/api/v1`) |
| Auth | Laravel Sanctum cookies and CSRF — no JWT in `localStorage` |
| License | [OSL-3.0](LICENSE) |

## Requirements

| Requirement | Notes |
| --- | --- |
| PHP | **8.3 or newer**, with `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `fileinfo`, `curl`, `gd`, and `zip` |
| Database | **MySQL 5.7+** or **MariaDB 10.4+** (empty database recommended). SQLite is available from the CLI only. |
| Composer | 2.x — required for a git clone |
| Node.js | **Not required** for the merchant zip. Required only when you build from source. |

Check the PHP you will use:

```bash
php -v
php -m
```

## Install

Choose **one** path. Full steps and troubleshooting: [docs/INSTALL.md](docs/INSTALL.md).

### Merchants — official zip

1. Download [wentocart.zip](https://wentocart.com/download/).
2. Extract it to any folder.
3. Start the helper:
   - **Windows:** double-click `Install.vbs`
   - **Linux / macOS:** `chmod +x install.sh && ./install.sh`
4. Complete the browser wizard (system check → store → database → admin).
5. Open the storefront or **Admin Panel**.

If the folder is already served by Apache, nginx, XAMPP, WAMP, or Laragon, point the document root at that folder and open the site URL. The helper script is not required.

### Developers — from source

```bash
git clone https://github.com/wentocart/wentocart.git
cd wentocart

composer install
php artisan wento:doctor
php artisan wento:install

npm install
npm run build
php artisan serve
```

`wento:install` writes `.env`, loads the schema, creates your admin account, and can load sample catalog data. Use `--no-demo` to skip sample products.

Non-interactive example:

```bash
php artisan wento:install --no-interaction --demo \
  --store-name="My Store" \
  --url=http://127.0.0.1:8000 \
  --db-database=myshop \
  --db-username=root \
  --db-password= \
  --admin-email=you@example.com \
  --admin-password='YourSecurePass1'
```

Other methods (Docker, second shop on the same machine): [docs/INSTALL.md](docs/INSTALL.md).

## After install

| Surface | URL |
| --- | --- |
| Storefront | `http://127.0.0.1:8000` |
| Admin | `http://127.0.0.1:8000/admin/login` |

Sign in with the admin account you created in the wizard. Before going live:

1. Set **URLs**, **Email (SMTP)**, and **payments**
2. Use HTTPS (`APP_URL=https://…`)
3. Keep `APP_DEBUG=false`
4. Do not delete `storage/app/installed.lock` unless you intend to reinstall

If you installed **with sample data**, these demo logins exist for local testing only. Change or remove them before the shop is public:

| Role | Email | Password |
| --- | --- | --- |
| Admin | `admin@wentocart.test` | `password` |
| Customer | `demo@wentocart.test` | `password` |

Sample coupons: `SAVE10`, `WELCOME15`.

A second shop on the same computer needs its own folder, an **empty** database (or a separate SQLite file), and a different URL or port.

## Documentation

| Guide | Use it for |
| --- | --- |
| [Installation](docs/INSTALL.md) | Wizard, CLI, Docker, and common errors |
| [Upgrade](docs/UPGRADE.md) | Updating an installed shop |
| [Themes](docs/THEMES.md) | Classic theme and child / override zips |
| [Extensions](docs/EXTENSIONS.md) | Extension model and marketplace packages |
| [Licensing](docs/LICENSING.md) | OSL-3.0 core and separate extension terms |
| [Contributing](CONTRIBUTING.md) | Issues and pull requests |
| [Security](SECURITY.md) | How to report a vulnerability |

Scaffold a module:

```bash
php artisan wento:make-app acme/hello-banner
```

The bundled SDK example is `wento/sample-kit`. Pack zips locally with `php artisan wento:app-pack` (output under `plugin-packs/` is gitignored).

## Contributing

1. Reproduce the issue on a clean install.
2. Open an issue with steps, expected result, and actual result.
3. Send a pull request that stays on one topic.
4. Keep secrets, `.env` files, and live shop data out of the commit.

Do not open a public issue for a security vulnerability. See [SECURITY.md](SECURITY.md).

## License

WentoCart core is licensed under the **Open Software License 3.0**. See [LICENSE](LICENSE), [NOTICE](NOTICE), and [docs/LICENSING.md](docs/LICENSING.md).

Marketplace extensions and themes may use separate terms. Installing an extension does not change the core license.

## Links

- Website: [wentocart.com](https://wentocart.com/)
- Download: [wentocart.com/download](https://wentocart.com/download/)
- Documentation: [wentocart.com/documentation](https://wentocart.com/documentation/)
- Demo: [demo.wentocart.com](https://demo.wentocart.com/)
- Extensions: [marketplace.wentocart.com](https://marketplace.wentocart.com/)
- License (web): [wentocart.com/license](https://wentocart.com/license/)

[![As seen on Open Source Alternatives](https://www.opensourcealternatives.to/badge-osa.svg)](https://www.opensourcealternatives.to)
