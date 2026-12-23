<?php

namespace App\Domain\Dashboard;

use App\Domain\Catalog\Models\Product;
use App\Domain\Cms\Models\CmsPage;
use App\Domain\Installer\DemoDataService;
use App\Domain\Localization\Models\Currency;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\BundledPaymentExtensions;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\ShopSetting;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Domain\Store\ShopIdentity;
use App\Domain\Store\StoreContext;
use App\Domain\Theme\ThemeResolver;
use App\Domain\Theme\ThemeSettingsCatalog;
use App\Models\Admin;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Launch your shop" checklist on the admin landing page.
 *
 * Every step is computed from real shop data with a handful of cheap queries. The facts are
 * cached per shop for a short time so reloading the dashboard stays fast, and each admin only
 * sees the steps whose admin page they are allowed to open.
 */
final class LaunchChecklist
{
    private const CACHE_SECONDS = 30;

    /** Text the starter legal pages ship with; still present means the merchant has not written their own. */
    private const STARTER_TEXT = ['Replace this page in Admin', 'counsel-approved wording'];

    /** step key => [admin page, permission needed to open it] */
    private const STEPS = [
        'store' => ['/admin/store', 'settings.store'],
        'logo' => ['/admin/themes/settings', 'design.themes'],
        'payments' => ['/admin/payments', 'payments.manage'],
        'shipping' => ['/admin/shipping', 'shipping.manage'],
        'product' => ['/admin/products', 'catalog.products'],
        'domain' => ['/admin/store', 'settings.store'],
        'legal' => ['/admin/cms', 'cms.pages'],
        'live' => ['/admin/advanced?tab=maintenance', 'settings.advanced'],
    ];

    /** Shop setting holding the steps an admin marked done by hand. */
    public const MARKED_SETTING = 'dashboard.launch_checklist_marked';

    /** @return list<string> */
    public static function steps(): array
    {
        return array_keys(self::STEPS);
    }

    public static function canSee(Admin $admin, string $step): bool
    {
        return isset(self::STEPS[$step]) && ($admin->isSuperAdmin() || $admin->hasPermission(self::STEPS[$step][1]));
    }

    /** @return list<string> */
    public static function marked(): array
    {
        try {
            $raw = ShopSetting::json(self::MARKED_SETTING);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_intersect(self::steps(), array_map('strval', $raw)));
    }

    /** Mark a step done by hand (the merchant is happy as it is), or undo that. Shared by every admin of the shop. */
    public static function mark(string $step, bool $done): void
    {
        $marked = array_values(array_diff(self::marked(), [$step]));
        if ($done) {
            $marked[] = $step;
        }
        ShopSetting::put(self::MARKED_SETTING, json_encode(array_values(array_intersect(self::steps(), $marked))));
        self::forget();
    }

    public static function hiddenKey(Admin $admin): string
    {
        return 'admin.'.$admin->id.'.launch_checklist_hidden';
    }

    public static function forget(): void
    {
        Cache::forget(self::cacheKey());
    }

    /**
     * Payload for the dashboard, or null when this admin can act on none of the steps.
     *
     * @return array{steps: list<array<string, mixed>>, done: int, total: int, complete: bool, hidden: bool, shop_url: string}|null
     */
    public function forAdmin(Admin $admin): ?array
    {
        $allowed = [];
        foreach (self::STEPS as $key => [, $permission]) {
            if ($admin->isSuperAdmin() || $admin->hasPermission($permission)) {
                $allowed[] = $key;
            }
        }
        if ($allowed === []) {
            return null;
        }

        try {
            $facts = Cache::remember(self::cacheKey(), self::CACHE_SECONDS, fn () => $this->facts());
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $marked = self::marked();
        $steps = [];
        foreach ($allowed as $key) {
            $fact = $facts[$key] ?? ['done' => false, 'detail' => []];
            $checked = (bool) $fact['done'];
            // A hand-marked step counts as done; once the real check passes it is a normal tick again.
            $byHand = ! $checked && in_array($key, $marked, true);
            $steps[] = [
                'key' => $key,
                'href' => self::STEPS[$key][0],
                'done' => $checked || $byHand,
                'marked' => $byHand,
                'detail' => $fact['detail'] ?? [],
            ];
        }
        $done = count(array_filter($steps, fn ($step) => $step['done']));

        return [
            'steps' => $steps,
            'done' => $done,
            'total' => count($steps),
            'complete' => $done === count($steps),
            'hidden' => Setting::getValue(self::hiddenKey($admin)) === '1',
            'shop_url' => (string) ($facts['shop_url'] ?? ''),
        ];
    }

    private static function cacheKey(): string
    {
        $storeId = 0;
        try {
            $storeId = (int) app(StoreContext::class)->id();
        } catch (Throwable) {
            // Single shop.
        }

        return 'wento.launch_checklist.'.$storeId;
    }

    /** @return array<string, mixed> */
    private function facts(): array
    {
        $shopUrl = app(StoreContext::class)->shopHomeUrl();

        return [
            'store' => $this->guard(fn () => $this->storeDetails()),
            'logo' => $this->guard(fn () => $this->logo()),
            'payments' => $this->guard(fn () => $this->payments()),
            'shipping' => $this->guard(fn () => [
                'done' => ShippingMethod::query()->where('is_enabled', true)->exists(),
                'detail' => [],
            ]),
            'product' => $this->guard(fn () => $this->product()),
            'domain' => $this->guard(fn () => $this->domain($shopUrl)),
            'legal' => $this->guard(fn () => $this->legal()),
            'live' => $this->guard(fn () => [
                'done' => ! ShopSetting::bool('advanced.maintenance', false),
                'detail' => [],
            ]),
            'shop_url' => $shopUrl,
        ];
    }

    /** A step that cannot be checked (missing table on an old install) shows as not done instead of breaking the dashboard. */
    private function guard(callable $check): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            report($e);

            return ['done' => false, 'detail' => []];
        }
    }

    private function storeDetails(): array
    {
        $identity = ShopIdentity::get();
        $defaultLang = \App\Domain\Localization\Models\Language::defaultCode();
        $name = trim((string) ($identity['names'][$defaultLang] ?? reset($identity['names']) ?: ''));
        $email = strtolower(trim((string) ($identity['email'] ?? '')));

        $missing = [];
        if ($name === '' || in_array(strtolower($name), ['wentocart', 'my shop', 'my store', 'laravel'], true)) {
            $missing[] = 'name';
        }
        if ($email === '' || preg_match('/@(example\.(com|org|net)|localhost|test\.test)$/', $email)) {
            $missing[] = 'email';
        }
        if (trim((string) ($identity['line1'] ?? '')) === '' || trim((string) ($identity['country_code'] ?? '')) === '') {
            $missing[] = 'address';
        }
        $currency = Currency::query()->where('is_default', true)->where('is_enabled', true)->value('code');
        if (! $currency) {
            $missing[] = 'currency';
        }

        return ['done' => $missing === [], 'detail' => ['missing' => $missing, 'currency' => (string) $currency]];
    }

    private function logo(): array
    {
        $url = (string) (app(ThemeResolver::class)->settings()['logo_url'] ?? '');

        return ['done' => ! ThemeSettingsCatalog::isBundledDefaultLogo($url), 'detail' => []];
    }

    private function payments(): array
    {
        $online = PaymentMethod::query()->where('is_enabled', true)->where('driver', '!=', 'offline')->exists();
        $offline = PaymentMethod::query()->where('is_enabled', true)->where('driver', 'offline')->exists();
        $bundled = app(BundledPaymentExtensions::class)->setupStatus();

        // Without the bundled card providers on disk, any enabled method is the best this shop can do.
        $done = $online || ($offline && $bundled === []);

        return [
            'done' => $done,
            'detail' => [
                'offline_only' => ! $online && $offline,
                'providers' => array_map(fn ($row) => $row['label'], $bundled),
            ],
        ];
    }

    private function product(): array
    {
        $demo = app(DemoDataService::class)->installed();
        $query = Product::query()->where('is_enabled', true);
        if ($demo) {
            $query->where(function ($inner) {
                $inner->whereNull('sku')->orWhereNot(fn ($q) => DemoDataService::whereDemoSku($q));
            });
        }

        return ['done' => $query->exists(), 'detail' => ['demo' => $demo]];
    }

    private function domain(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $host = strtolower((string) ($parts['host'] ?? ''));
        $local = $host === ''
            || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local')
            || preg_match('/^(10|192\.168|172\.(1[6-9]|2\d|3[01]))\./', $host) === 1;
        $https = strtolower((string) ($parts['scheme'] ?? '')) === 'https';

        return ['done' => $https && ! $local, 'detail' => ['url' => $url, 'local' => $local, 'https' => $https]];
    }

    private function legal(): array
    {
        $missing = [];
        $starter = [];
        foreach (['privacy', 'terms'] as $slug) {
            $page = CmsPage::query()
                ->public()
                ->whereHas('translations', fn ($t) => $t->where('slug', $slug))
                ->with('translations')
                ->first();
            if (! $page) {
                $missing[] = $slug;

                continue;
            }
            $body = (string) $page->translations->firstWhere('slug', $slug)?->body;
            foreach (self::STARTER_TEXT as $needle) {
                if (str_contains($body, $needle)) {
                    $starter[] = $slug;
                    break;
                }
            }
        }

        return ['done' => $missing === [] && $starter === [], 'detail' => ['missing' => $missing, 'starter' => $starter]];
    }
}
