<?php

return [

    /*
    | Public product name. Shop title still comes from APP_NAME / shop settings.
    */
    'name' => env('APP_NAME', 'WentoCart'),

    'codename' => env('WENTO_CODENAME', 'wentocart'),

    'name_is_placeholder' => filter_var(env('WENTO_NAME_IS_PLACEHOLDER', false), FILTER_VALIDATE_BOOL),

    'installed' => filter_var(env('WENTO_INSTALLED', false), FILTER_VALIDATE_BOOL)
        || file_exists(storage_path('app/installed.lock')),

    'lock_path' => storage_path('app/installed.lock'),

    'default_language' => env('WENTO_LANGUAGE', 'en'),

    /*
    | Storefront locale URLs: cookie (default) or path (/en/..., /fr/...).
    | Merchants can also set ShopSetting seo.locale_url_mode = path.
    */
    'locale_url_mode' => env('WENTO_LOCALE_URL_MODE', 'cookie'),

    'default_currency' => env('WENTO_CURRENCY', 'USD'),

    /*
    | Public admin URL segment. Edit only config/admin-path.php (not this key).
    | App code reads AdminPath::segment() / config('wento.admin_prefix').
    */
    'admin_prefix' => (static function (): string {
        $file = __DIR__.'/admin-path.php';
        if (! is_file($file)) {
            return 'admin';
        }
        $data = require $file;
        $segment = is_array($data) ? (string) ($data['segment'] ?? '') : '';
        if (preg_match('/^[A-Za-z][A-Za-z0-9-]{2,39}$/', $segment) === 1) {
            return $segment;
        }

        return 'admin';
    })(),

    'table_prefix' => wento_db_prefix(),

    'version' => '1.1.0',

    'requires' => [
        'php' => '8.3.0',
        'node' => '20.0.0',
        'extensions' => ['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'json', 'fileinfo', 'curl', 'gd', 'zip'],
    ],

    /*
    | Product types describe how the shopper buys (one SKU, variants, rental…).
    | Selling by kg / metre / litre is NOT a type — it is `products.sale_unit`
    | (see App\Domain\Catalog\Enums\SaleUnit). Deprecated stubs dimension/ltr stay
    | out of this picker list.
    */
    'product_types' => [
        'simple',
        'combination',
        'virtual',
        'bundle',
        'external',
        'customizable',
        'rental',
        'subscription',
        'group',
        'gift_card',
        'service',
    ],

    'visibility' => ['catalog', 'search', 'both', 'hidden'],

    /*
    | Customization field types. Stored as strings + JSON config so a new type
    | can be added here without a schema change.
    */
    'customization' => [
        'field_types' => ['text', 'textarea', 'select', 'radio', 'checkbox', 'file', 'image'],
        'price_types' => ['none', 'fixed', 'percent'],
    ],

    'subscription' => [
        'frequencies' => ['hour', 'day', 'week', 'month', 'year'],
        'purchase_options' => ['one_time', 'subscription', 'both'],
    ],

    'upload' => [
        'images' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'attachments' => [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif',
            'application/zip',
            'text/plain',
            'text/csv',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ],
        'max_image_kb' => 8192,
        'max_attachment_kb' => 10240,
    ],

    'attachments' => [
        'extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip', 'csv', 'gif', 'jpg', 'jpeg', 'png', 'webp'],
        'blocked_extensions' => ['php', 'phtml', 'phar', 'exe', 'sh', 'cgi', 'js', 'html', 'htm', 'svg', 'htaccess'],
        'guest_download' => env('WENTO_ATTACHMENT_GUEST_DOWNLOAD', false),
    ],

    /*
    | Community Apps (zip modules). Safe apps are scanned and capability-locked.
    | Certified apps (payments, shipping, outbound HTTP) need marketplace review.
    */
    'apps' => [
        'allow_unsigned' => (bool) env('WENTO_ALLOW_UNSIGNED', false),
        'allow_certified_unsigned' => (bool) env('WENTO_ALLOW_CERTIFIED_UNSIGNED', false),
        'max_zip_kb' => (int) env('WENTO_APPS_MAX_ZIP_KB', 51200),
        'max_safe_php_files' => (int) env('WENTO_APPS_MAX_SAFE_PHP_FILES', 64),
        'max_certified_php_files' => (int) env('WENTO_APPS_MAX_CERTIFIED_PHP_FILES', 250),
        /*
        | Default matrix for extensions/ on a fresh shop (Sam's first paint).
        | Keys are vendor/name. Values: available | installed | disabled | enabled
        | (installed and disabled both mean DB row, is_enabled=false).
        */
        'defaults' => [
            'weblytic/mainmenu' => 'enabled',
        ],
    ],

    /*
    | Official extension marketplace.
    | url: the marketplace website. Admin → Extensions → Browse marketplace reads its public
    |   storefront API (read-only; only the search text, category and page are sent).
    | browse: set WENTO_MARKETPLACE_BROWSE=false to turn the Browse tab off (no outbound calls).
    | connected: update checks and one-click install through /api/v1/extensions/* (optional).
    |   When off, zip Upgrade still works; badges use local catalog versions only.
    */
    'marketplace' => [
        'url' => rtrim((string) env('WENTO_MARKETPLACE_URL', 'https://marketplace.wentocart.com'), '/'),
        'browse' => filter_var(env('WENTO_MARKETPLACE_BROWSE', true), FILTER_VALIDATE_BOOL),
        'browse_cache_minutes' => (int) env('WENTO_MARKETPLACE_CACHE_MINUTES', 360),
        'browse_timeout' => (int) env('WENTO_MARKETPLACE_TIMEOUT', 5),
        // One-click install from the marketplace's /api/v1/extensions/* (shows only what that API offers).
        'connected' => filter_var(env('WENTO_MARKETPLACE_CONNECTED', true), FILTER_VALIDATE_BOOL),
        // This shop publishes its extension products for one-click install (the marketplace shop only).
        'distribute' => filter_var(env('WENTO_MARKETPLACE_DISTRIBUTE', false), FILTER_VALIDATE_BOOL),
        'distribute_cache_minutes' => (int) env('WENTO_MARKETPLACE_DISTRIBUTE_CACHE_MINUTES', 10),
        'releases_url' => rtrim((string) env('WENTO_RELEASES_URL', 'https://wentocart.com/wp-json/wentocart/v1/releases'), '/'),
    ],

    /*
    | Platform upgrade ZIP signatures (Ed25519, see docs/UPGRADE.md "Signed releases").
    | public_keys: trusted release public keys, comma-separated base64 (list several to rotate).
    | require_signature: refuse unsigned ZIPs. When off, unsigned ZIPs install with a warning;
    | a ZIP with a signature that does not verify is always refused.
    */
    'upgrade' => [
        'public_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('WENTO_UPGRADE_PUBLIC_KEYS', ''))))),
        'require_signature' => filter_var(env('WENTO_UPGRADE_REQUIRE_SIGNATURE', false), FILTER_VALIDATE_BOOL),
    ],


    /*
    | Retention (days) for Admin API write audits.
    */
    'admin_api_audit_retention_days' => (int) env('WENTO_ADMIN_API_AUDIT_RETENTION_DAYS', 90),

    /*
    | Shop API playground (Swagger / GraphiQL).
    | Keep auto-inject OFF on public stores; it exposes the key to anyone who opens the playground.
    */
    'api_playground' => [
        'storefront_key' => (string) env('STOREFRONT_PLAYGROUND_KEY', ''),
        'auto_inject_storefront_key' => filter_var(
            env('API_PLAYGROUND_AUTO_INJECT_STOREFRONT_KEY', false),
            FILTER_VALIDATE_BOOL
        ),
    ],

    /*
    | Theme packaging, validation, and routing policy.
    */
    'themes' => [
        'max_zip_mb' => (int) env('WENTO_THEME_MAX_ZIP_MB', 50),
        'manifest_schema_version' => 1,
        'require_preview_before_enable' => filter_var(env('WENTO_THEME_REQUIRE_PREVIEW', false), FILTER_VALIDATE_BOOL),
        'reserved_route_prefixes' => [
            'admin',
            'api',
            'install',
            'installed',
            'up',
            'storage',
            'build',
            'setup',
            'sanctum',
            'sitemap',
            'robots.txt',
            'feeds',
            'themes',
            'plugins',
            'm',
            'clone',
            'download',
            'pay',
            'auth',
            'webmcp',
        ],
    ],

];
