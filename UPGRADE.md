# Upgrade

Move a live WentoCart shop from one release to another (for example **1.0.0 → 1.0.1**) without losing catalog, orders, or customers.

Fresh installs load `database/schema/mysql-schema.sql`. Live shops apply **additive** patches from `database/upgrades/` only. The full schema dump is never re-imported on a live database.

## From 1.1.0 to 1.2.0

**In the admin:** open **Settings → Advanced → Upgrade** and click **Check for updates**. WentoCart downloads 1.2.0, makes a backup and applies it. Export the database in your hosting panel first, to have a copy outside the shop as well.

**By hand,** also when *Check for updates* cannot reach the release server: follow the steps under *From 1.0.0 to 1.1.0 or later* with the 1.2.0 download. They are the same: only `shop.zip` goes into a live shop, never `wentocart.zip`.

What changes in the database: `discount_rules` gets a column `extension`, and `cart_items` loses its unique key on cart and product, so one cart can hold two variants of a product. Orders, customers, vouchers and open carts stay as they are.

A shop on 1.0.0 can go straight to 1.2.0 with the steps below.

## From 1.0.0 to 1.1.0 or later (no SSH needed)

1.0.0 cannot download new versions itself, so this one upgrade starts with copying files. From 1.1.0 on, **Settings → Advanced → Upgrade → Check for updates** does it in one click.

1. **Back up first.** In your hosting panel, export the database (phpMyAdmin → Export) and download a copy of the shop folder, including `.env`. The upgrade also makes its own backup in step 4, but keep this one in case.
2. **Copy the new files.** The new shop files are in `shop.zip`, which is inside the download.
   1. Download the current `wentocart.zip` and unzip it **on your computer**.
   2. Upload only the `shop.zip` you find inside to your shop folder (the one that contains `artisan` and `.env`), using your hosting file manager or FTP.
   3. Extract `shop.zip` there, **over** the existing files, and replace them all, including `.htaccess`. Then delete `shop.zip`.

   `shop.zip` does not contain `.env`, your uploads in `storage/`, your own extensions or your admin address, so those stay as they are.

   > **Do not extract `wentocart.zip` in a live shop.** Its outer files are the installer for new shops. They replace your shop's `index.php` and `.htaccess`, which takes the shop offline and can make private files such as `.env` public. If you already did this, extract `shop.zip` over the shop folder straight away, continue with step 3, then change your database password (in your hosting panel and in `.env`).
3. **Open your admin.** Any admin page now shows **Finish upgrading WentoCart (1.0.0 → 1.1.0)**. Your storefront shows a maintenance page in the meantime.
4. **Click Upgrade now.** Enter a super admin email and password. WentoCart makes a fresh backup, applies the database updates, adds the bundled Stripe and PayPal apps, and takes the shop out of maintenance.
5. **Sign in** and check your storefront.

If something fails, the page shows the backup id. Open `/wento-recovery.php`, enter the token from `storage/app/upgrades/backups/{id}/recovery-credentials.txt`, and restore that backup.

With SSH you can do steps 3 and 4 with the commands below instead.

## Recommended path

```bash
php artisan wento:upgrade --dry-run
php artisan wento:upgrade --backup --force
```

| Command | Use when |
| --- | --- |
| `php artisan wento:upgrade` | Normal SSH or agency upgrade |
| `php artisan wento:upgrade-restore {id}` | Restore a local backup from the CLI |
| `/wento-recovery.php` | Admin or the storefront will not boot after a failed upgrade |

With `--backup`, archives are written under `storage/app/upgrades/backups/{id}/` (`database`, `core.zip`, `recovery-credentials.txt`, `manifest.json`).

## Emergency recovery

If admin pages fail after an upgrade:

1. Open `https://your-shop.example/wento-recovery.php`
2. Enter the recovery token from `recovery-credentials.txt`
3. Select the backup and restore

This script does not load the full Laravel admin. It needs PHP, the database credentials in `.env`, and files under `storage/app/upgrades/backups/`.

## What is kept

`.env`, `storage/` (uploads), installed extensions and their settings, child themes, and `config/admin-path.php`.

Customize through **extensions** and **child themes**, not by editing core `app/` files.

More detail: [docs/UPGRADE.md](docs/UPGRADE.md).

## 1.0 → 1.1 notes

- **Stripe and PayPal** are added (or brought to their 1.1 version) at the end of the upgrade. They stay off until you add keys. Your existing Stripe or PayPal settings are kept.
- **Apple Pay domain file:** the upgrade adds one rule to `public/.htaccess` the next time it is refreshed. On Nginx, route `/.well-known/apple-developer-merchantid-domain-association` to `index.php` when no file exists (see `docs/deploy/nginx-wentocart.conf`).
- **One-click marketplace install** is on by default and only installs what the marketplace offers with a checksum. Turn it off with `WENTO_MARKETPLACE_CONNECTED=false`.
- **Authorize-only orders** created after the upgrade show as *Authorized* until captured. Older authorized orders keep their current status.
- **Scheduled tasks start working.** On 1.0.0, `php artisan` exited silently, so the cron job (`schedule:run`) did nothing. Once the 1.1 files are in place, artisan works again and the first cron run catches up on overdue work (subscription renewals, abandoned-cart mails, cleanups). Check **Catalog → Subscribers** for renewals that were due during the gap before you add the cron line back, if you want to review them first.
- **Upgrade backups** are now readable by the owner and group only (`0750` folders, `0640` files).
