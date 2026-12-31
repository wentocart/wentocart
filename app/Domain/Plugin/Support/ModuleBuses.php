<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Auth\LegacyPasswords;
use App\Domain\Localization\Models\Language;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\ActionCatalog;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\ExtensionCatalog;
use App\Domain\Plugin\HookCatalog;
use App\Domain\Plugin\PageDocument;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Support\Hooks\HookManager;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class ModuleBuses
{
    /** @var array<string, list<callable>> */
    protected static array $lists = [];

    /** @var array<string, list<callable>> */
    protected static array $slots = [];

    /** @var array<string, array<int, string>> Owning extension id (vendor/name) of each slot callback. */
    protected static array $slotOwners = [];

    /** @var list<array<string, mixed>> */
    protected static array $menus = [];

    /** @var array<string, array{class: string, vendor: string, name: string}> */
    protected static array $adminPages = [];

    /** @var array<string, array{class: string, vendor: string, name: string, auth: bool}> */
    protected static array $frontPages = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $checkoutAdjusters = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $paymentFilters = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $shippingFilters = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $loginResolvers = [];

    /** @var array<string, array{manifest: PluginManifest, callback: callable}> */
    protected static array $passwordSchemes = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $registerConfigurers = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $registerListeners = [];

    /** @var list<array{manifest: PluginManifest, callback: callable}> */
    protected static array $scheduleTicks = [];

    /** @var array{css: list<string>, js: list<string>} */
    protected static array $storefrontAssets = ['css' => [], 'js' => []];

    /** @var array{css: list<string>, js: list<string>} */
    protected static array $adminAssets = ['css' => [], 'js' => []];

    /** Files of one kind that a single extension may add. There is no limit for all extensions together. */
    private const ASSETS_PER_EXTENSION = 20;

    /** @var array<string, int> */
    private static array $assetCounts = [];

    /** @var list<callable> */
    protected static array $impersonationPolicies = [];

    /** @var list<callable> */
    protected static array $impersonationStartedListeners = [];

    /** @var list<callable> */
    protected static array $impersonationStoppedListeners = [];

    /** @var list<callable> */
    protected static array $impersonationBanners = [];

    public static function flush(): void
    {
        self::$lists = [];
        self::$slots = [];
        self::$slotOwners = [];
        self::$menus = [];
        self::$adminPages = [];
        self::$frontPages = [];
        self::$checkoutAdjusters = [];
        self::$paymentFilters = [];
        self::$shippingFilters = [];
        self::$loginResolvers = [];
        self::$passwordSchemes = [];
        self::$registerConfigurers = [];
        self::$registerListeners = [];
        self::$scheduleTicks = [];
        self::$storefrontAssets = ['css' => [], 'js' => []];
        self::$adminAssets = ['css' => [], 'js' => []];
        self::$assetCounts = [];
        self::$impersonationPolicies = [];
        self::$impersonationStartedListeners = [];
        self::$impersonationStoppedListeners = [];
        self::$impersonationBanners = [];
        self::$webhooks = [];
        self::$jobs = [];
    }

    /** @var array<string, callable> */
    protected static array $webhooks = [];

    /** @var array<string, callable> */
    protected static array $jobs = [];

    public static function registerWebhook(PluginManifest $manifest, string $key, callable $handler): void
    {
        self::$webhooks[$manifest->id().'/'.$key] = $handler;
    }

    public static function findWebhook(string $vendor, string $name, string $key): ?callable
    {
        return self::$webhooks[strtolower($vendor.'/'.$name.'/'.$key)] ?? null;
    }

    public static function registerJob(PluginManifest $manifest, string $key, callable $handler): void
    {
        self::$jobs[$manifest->id().'/'.$key] = $handler;
    }

    public static function findJob(string $vendor, string $name, string $key): ?callable
    {
        return self::$jobs[strtolower($vendor.'/'.$name.'/'.$key)] ?? null;
    }

    public static function extendList(PluginManifest $manifest, string $list, callable $callback): void
    {
        if (! $manifest->can('list.extend')) {
            throw new InvalidArgumentException('This app did not declare list.extend.');
        }
        if (! ExtensionCatalog::hasList($list)) {
            throw new InvalidArgumentException('Unknown list '.$list.'.');
        }
        self::$lists[$list][] = $callback;
    }

    /**
     * @return array{columns: list<array<string, mixed>>}
     */
    public static function applyList(string $list, object $query): array
    {
        $definition = ExtensionCatalog::lists()[$list] ?? null;
        if (! $definition) {
            return ['columns' => []];
        }
        $draft = new ListDraft($definition);
        foreach (self::$lists[$list] ?? [] as $callback) {
            $callback($draft);
        }
        $appliedJoins = [];
        foreach ($draft->joins() as $key) {
            $join = $definition['joins'][$key] ?? null;
            if (! $join || isset($appliedJoins[$key])) {
                continue;
            }
            $appliedJoins[$key] = true;
            $wheres = is_array($join['wheres'] ?? null) ? $join['wheres'] : [];
            if ($wheres === []) {
                $query->leftJoin($join['table'], $join['first'], '=', $join['second']);

                continue;
            }
            $query->leftJoin($join['table'], function ($builder) use ($join, $wheres) {
                $builder->on($join['first'], '=', $join['second']);
                foreach ($wheres as $column => $value) {
                    if (! is_string($column) || ! preg_match('/^[a-z_]+\.[a-z_]+$/', $column)) {
                        continue;
                    }
                    if ($value === '@locale') {
                        $builder->where($column, Language::defaultCode());
                    } elseif (is_string($value) && preg_match('/^[a-z0-9_-]+$/', $value)) {
                        $builder->where($column, $value);
                    }
                }
            });
        }
        $selects = [];
        foreach ($draft->selects() as $select) {
            $expr = $select['expr'];
            $alias = $select['alias'];
            if (! in_array($expr, $definition['selects'], true)) {
                continue;
            }
            $selects[] = $expr.' as '.$alias;
        }
        if ($selects !== []) {
            $base = method_exists($query, 'getQuery') ? $query->getQuery() : $query;
            if (empty($base->columns)) {
                $query->addSelect($definition['table'].'.*');
            }
            foreach ($selects as $select) {
                $query->addSelect($select);
            }
        }

        return ['columns' => $draft->columns()];
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @return array<string, string>
     */
    public static function rowValues(object $row, array $columns): array
    {
        $values = [];
        foreach ($columns as $column) {
            $alias = $column['alias'] ?? $column['key'];
            $raw = $row->getAttribute($alias);
            $values[$column['key']] = PageDocument::plain(is_scalar($raw) || $raw === null ? (string) ($raw ?? '') : '');
        }

        return $values;
    }

    public static function slot(PluginManifest $manifest, string $area, callable $callback): void
    {
        if (! ExtensionCatalog::hasView($area)) {
            throw new InvalidArgumentException('Unknown slot '.$area.'.');
        }
        $ok = match (true) {
            str_starts_with($area, 'admin.') => $manifest->can('view.slot'),
            $area === 'storefront.account.menu' => $manifest->can('account.menu') || $manifest->can('view.slot'),
            str_starts_with($area, 'storefront.') => $manifest->can('storefront.slot') || $manifest->can('view.slot'),
            default => false,
        };
        if (! $ok) {
            throw new InvalidArgumentException('This app did not declare a slot capability for '.$area.'.');
        }
        self::$slotOwners[$area][count(self::$slots[$area] ?? [])] = $manifest->id();
        self::$slots[$area][] = static function (array $context = []) use ($manifest, $callback): mixed {
            $result = $callback($context);

            return is_array($result) && array_is_list($result)
                ? array_map(fn ($block) => is_array($block) && ($block['type'] ?? null) === 'widget'
                    ? self::widgetBlock($manifest, $block)
                    : $block, $result)
                : $result;
        };
    }

    /**
     * A widget is a mount point the app's own storefront script fills in: an id (prefixed with the app name),
     * data-* values and CSS/JS files from the app's assets/ folder. The files load only with storefront.assets.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    protected static function widgetBlock(PluginManifest $manifest, array $block): ?array
    {
        $id = strtolower(trim((string) ($block['id'] ?? $manifest->name.'-widget')));
        if (preg_match('/^[a-z][a-z0-9-]{0,63}$/', $id) !== 1 || ($id !== $manifest->name && ! str_starts_with($id, $manifest->name.'-'))) {
            return null;
        }
        $data = [];
        foreach (is_array($block['data'] ?? null) ? $block['data'] : [] as $key => $value) {
            if (count($data) < 20 && is_string($key) && preg_match('/^[a-z][a-z0-9-]{0,31}$/', $key) === 1 && (is_scalar($value) || $value === null)) {
                $data[$key] = mb_substr((string) $value, 0, 1000);
            }
        }
        $files = ['css' => [], 'js' => []];
        if ($manifest->can(Capabilities::STOREFRONT_ASSETS)) {
            foreach (['css' => (array) ($block['css'] ?? []), 'js' => (array) ($block['js'] ?? $block['scripts'] ?? [])] as $kind => $list) {
                foreach ($list as $file) {
                    $file = ltrim(str_replace('\\', '/', (string) $file), '/');
                    if (count($files[$kind]) < 5 && preg_match('#^assets/[A-Za-z0-9_./-]+\.'.$kind.'$#', $file) === 1 && ! str_contains($file, '..')
                        && is_file($manifest->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file))) {
                        $files[$kind][] = $manifest->publicAssetUrl($file);
                    }
                }
            }
        }

        $widget = ['type' => 'widget', 'id' => $id, 'data' => $data, 'css' => $files['css'], 'js' => $files['js']];
        if (! empty($block['marketing'])) {
            // A popup, toast or promo banner: kept off cart, checkout, order and account pages.
            $widget['marketing'] = true;
        }

        return $widget;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    public static function collectSlots(string $area, array $context = []): array
    {
        $out = [];
        foreach (self::$slots[$area] ?? [] as $i => $callback) {
            $result = $callback($context);
            $blocks = [];
            if (is_array($result)) {
                foreach ($result as $block) {
                    if (is_array($block)) {
                        $blocks[] = $block;
                    }
                }
            }
            if ($blocks === []) {
                continue;
            }
            // Clean each app's blocks as that app, so its buttons can POST only to its own pages.
            $owner = self::$slotOwners[$area][$i] ?? null;
            $clean = $owner !== null
                ? PageDocument::forOwner($owner, fn () => PageDocument::blocks($blocks))
                : PageDocument::blocks($blocks);
            array_push($out, ...$clean);
        }

        return $out;
    }

    /**
     * Product buy box visibility. An extension returns hide flags, not blocks.
     *
     * @param  array<string, mixed>  $context
     * @return array{hide_price: bool, hide_qty: bool, hide_cart: bool}
     */
    public static function productBuybox(array $context): array
    {
        $flags = [
            'hide_price' => false,
            'hide_qty' => false,
            'hide_cart' => false,
        ];
        foreach (self::$slots['storefront.product.buybox'] ?? [] as $callback) {
            $result = $callback($context);
            if (! is_array($result)) {
                continue;
            }
            $rows = array_is_list($result) ? $result : [$result];
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach (array_keys($flags) as $key) {
                    if (($row[$key] ?? false) === true) {
                        $flags[$key] = true;
                    }
                }
            }
        }

        return $flags;
    }

    /**
     * @param  array<string, mixed>  $group
     */
    public static function menu(PluginManifest $manifest, array $group): void
    {
        if (! $manifest->can('admin.menu')) {
            throw new InvalidArgumentException('This app did not declare admin.menu.');
        }
        $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($group['id'] ?? $manifest->name))) ?? $manifest->name;
        $items = [];
        foreach ((array) ($group['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $page = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($item['page'] ?? ''))) ?? '';
            if ($page === '') {
                continue;
            }
            $itemLabel = PageDocument::plain((string) ($item['label'] ?? $page));
            $itemKey = isset($item['label_key'])
                ? PageDocument::plain((string) $item['label_key'])
                : 'admin.module_nav.'.$manifest->vendor.'.'.$manifest->name.'.'.$page;
            $items[] = [
                'href' => '/admin/modules/'.$manifest->vendor.'/'.$manifest->name.'/'.$page,
                'label' => $itemLabel,
                'label_key' => $itemKey !== '' ? $itemKey : null,
                'permission' => '*',
            ];
        }
        if ($items === []) {
            return;
        }
        $groupLabel = PageDocument::plain((string) ($group['label'] ?? $manifest->displayName));
        $groupKey = isset($group['label_key'])
            ? PageDocument::plain((string) $group['label_key'])
            : 'admin.module_nav.'.$manifest->vendor.'.'.$manifest->name;
        self::$menus[] = [
            'id' => 'mod-'.$manifest->vendor.'-'.$id,
            'label' => $groupLabel,
            'label_key' => $groupKey !== '' ? $groupKey : null,
            'icon' => PageDocument::iconName($group['icon'] ?? 'package', 'package'),
            'items' => $items,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function menus(): array
    {
        return self::$menus;
    }

    public static function adminPage(PluginManifest $manifest, string $page, string $class): void
    {
        if (! $manifest->can('admin.pages')) {
            throw new InvalidArgumentException('This app did not declare admin.pages.');
        }
        $page = preg_replace('/[^a-z0-9-]/', '', strtolower($page)) ?? '';
        self::assertOwnClass($manifest, $class);
        self::$adminPages[$manifest->vendor.'/'.$manifest->name.'/'.$page] = [
            'class' => $class,
            'vendor' => $manifest->vendor,
            'name' => $manifest->name,
        ];
    }

    public static function frontPage(PluginManifest $manifest, string $page, string $class, bool $auth = true): void
    {
        if (! $manifest->can('storefront.pages')) {
            throw new InvalidArgumentException('This app did not declare storefront.pages.');
        }
        $page = preg_replace('/[^a-z0-9-]/', '', strtolower($page)) ?? '';
        self::assertOwnClass($manifest, $class);
        self::$frontPages[$manifest->vendor.'/'.$manifest->name.'/'.$page] = [
            'class' => $class,
            'vendor' => $manifest->vendor,
            'name' => $manifest->name,
            'auth' => $auth,
        ];
    }

    /**
     * @return array{class: string, vendor: string, name: string}|null
     */
    public static function findAdminPage(string $vendor, string $name, string $page): ?array
    {
        return self::$adminPages[$vendor.'/'.$name.'/'.$page] ?? null;
    }

    /**
     * Prefer /configure when registered; otherwise the first screen page.
     * File downloads and one-shot order actions are not a Configure destination.
     */
    public static function primaryAdminHref(string $vendor, string $name): ?string
    {
        $vendor = strtolower($vendor);
        $name = strtolower($name);
        $prefix = $vendor.'/'.$name.'/';
        $skip = ['download-log', 'capture', 'void'];
        $first = null;
        foreach (array_keys(self::$adminPages) as $key) {
            if (! str_starts_with($key, $prefix)) {
                continue;
            }
            $page = substr($key, strlen($prefix));
            if ($page === '' || in_array($page, $skip, true)) {
                continue;
            }
            $href = '/admin/modules/'.$vendor.'/'.$name.'/'.$page;
            if ($page === 'configure') {
                return $href;
            }
            $first ??= $href;
        }

        return $first;
    }

    /**
     * @return array{class: string, vendor: string, name: string, auth: bool}|null
     */
    public static function findFrontPage(string $vendor, string $name, string $page): ?array
    {
        return self::$frontPages[$vendor.'/'.$name.'/'.$page] ?? null;
    }

    public static function before(PluginManifest $manifest, string $action, callable $callback): void
    {
        self::listenAction($manifest, $action, 'before', $callback);
    }

    public static function after(PluginManifest $manifest, string $action, callable $callback): void
    {
        self::listenAction($manifest, $action, 'after', $callback);
    }

    /**
     * Register a checkout totals adjuster (fees / due-today). Requires checkout.adjust.
     */
    public static function checkoutAdjust(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::CHECKOUT_ADJUST)) {
            throw new InvalidArgumentException('This app did not declare checkout.adjust.');
        }
        self::$checkoutAdjusters[] = [
            'manifest' => $manifest,
            'callback' => $callback,
        ];
    }

    /**
     * @param  array<string, mixed>  $context  subtotal, discount, tax, shipping, grand_total, cart, customer, cart_meta
     *                                         Types: fee, credit, due_now, and tax (a tax line such as an environmental levy: added to the tax total and
     *                                         the order's tax breakdown instead of the fees; optional `rate` in percent for the breakdown).
     * @return array{fees: float, credits: float, taxes: float, due_now: ?float, adjustments: list<array{code: string, label: string, type: string, amount: float}>}
     */
    public static function collectCheckoutAdjustments(array $context): array
    {
        $baseGrand = round((float) ($context['grand_total'] ?? 0), 2);
        $adjustments = [];
        $feeTotal = 0.0;
        $taxTotal = 0.0;
        $creditTotal = 0.0;
        $dueNow = null;

        foreach (self::$checkoutAdjusters as $entry) {
            $result = ($entry['callback'])($context);
            if (! is_array($result)) {
                continue;
            }
            foreach ($result as $row) {
                if (! is_array($row) || count($adjustments) >= 10) {
                    break;
                }
                $type = (string) ($row['type'] ?? '');
                if (! in_array($type, ['fee', 'due_now', 'credit', 'tax'], true)) {
                    continue;
                }
                $code = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($row['code'] ?? ''))) ?? '';
                if ($code === '' || strlen($code) > 48) {
                    continue;
                }
                $label = PageDocument::plain((string) ($row['label'] ?? $code));
                if ($label === '') {
                    $label = $code;
                }
                $amount = round((float) ($row['amount'] ?? 0), 2);
                if ($amount < 0) {
                    continue;
                }
                if ($type === 'tax') {
                    if ($amount > $baseGrand && $baseGrand > 0) {
                        $amount = $baseGrand;
                    }
                    if ($amount <= 0) {
                        continue;
                    }
                    $taxTotal = round($taxTotal + $amount, 2);
                    $rate = isset($row['rate']) && is_numeric($row['rate']) ? max(0.0, min(100.0, round((float) $row['rate'], 4))) : 0.0;
                    $adjustments[] = [
                        'code' => $code,
                        'label' => str_replace('|', '/', $label),
                        'type' => 'tax',
                        'amount' => $amount,
                        'rate' => $rate,
                    ];
                } elseif ($type === 'fee') {
                    if ($amount > $baseGrand && $baseGrand > 0) {
                        $amount = $baseGrand;
                    }
                    if ($amount <= 0) {
                        continue;
                    }
                    $feeTotal = round($feeTotal + $amount, 2);
                    $adjustments[] = [
                        'code' => $code,
                        'label' => $label,
                        'type' => 'fee',
                        'amount' => $amount,
                    ];
                } elseif ($type === 'credit') {
                    $cap = round($baseGrand + $feeTotal - $creditTotal, 2);
                    if ($amount > $cap) {
                        $amount = max(0, $cap);
                    }
                    if ($amount <= 0) {
                        continue;
                    }
                    $creditTotal = round($creditTotal + $amount, 2);
                    $adjustments[] = [
                        'code' => $code,
                        'label' => $label,
                        'type' => 'credit',
                        'amount' => $amount,
                    ];
                } else {
                    $dueNow = $amount;
                    $adjustments[] = [
                        'code' => $code,
                        'label' => $label,
                        'type' => 'due_now',
                        'amount' => $amount,
                    ];
                }
            }
        }

        $grandWithFees = round($baseGrand + $feeTotal + $taxTotal - $creditTotal, 2);
        if ($dueNow !== null) {
            if ($dueNow <= 0) {
                $dueNow = null;
            } elseif ($dueNow > $grandWithFees) {
                $dueNow = $grandWithFees;
            } else {
                $dueNow = round($dueNow, 2);
            }
        }

        return [
            'fees' => $feeTotal,
            'credits' => $creditTotal,
            'taxes' => $taxTotal,
            'due_now' => $dueNow,
            'adjustments' => $adjustments,
        ];
    }

    public static function filterPayments(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::CHECKOUT_PAYMENT_FILTER)) {
            throw new InvalidArgumentException('This app did not declare checkout.payment.filter.');
        }
        self::$paymentFilters[] = ['manifest' => $manifest, 'callback' => $callback];
    }

    public static function filterShipping(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::CHECKOUT_SHIPPING_FILTER)) {
            throw new InvalidArgumentException('This app did not declare checkout.shipping.filter.');
        }
        self::$shippingFilters[] = ['manifest' => $manifest, 'callback' => $callback];
    }

    /**
     * @param  Collection<int, PaymentMethod>  $methods
     * @param  array<string, mixed>  $context
     * @return Collection<int, PaymentMethod>
     */
    public static function applyPaymentFilters($methods, array $context)
    {
        $hide = self::collectHideIds(self::$paymentFilters, $context, $methods);

        return $methods->reject(fn ($m) => in_array((int) $m->id, $hide, true))->values();
    }

    /**
     * @param  Collection<int, ShippingMethod>  $methods
     * @param  array<string, mixed>  $context
     * @return Collection<int, ShippingMethod>
     */
    public static function applyShippingFilters($methods, array $context)
    {
        $hide = self::collectHideIds(self::$shippingFilters, $context, $methods);

        return $methods->reject(fn ($m) => in_array((int) $m->id, $hide, true))->values();
    }

    /**
     * @param  list<array{manifest: PluginManifest, callback: callable}>  $filters
     * @param  array<string, mixed>  $context
     * @param  Collection<int, object>  $methods
     * @return list<int>
     */
    protected static function collectHideIds(array $filters, array $context, $methods): array
    {
        $hide = [];
        $methodPayload = $methods->map(static fn ($m) => [
            'id' => (int) $m->id,
            'code' => (string) ($m->code ?? ''),
            'name' => (string) ($m->name ?? ''),
            'driver' => (string) ($m->driver ?? ''),
            'type' => (string) ($m->type ?? ''),
        ])->values()->all();

        foreach ($filters as $entry) {
            $result = ($entry['callback'])(array_merge($context, ['methods' => $methodPayload]));
            if (! is_array($result)) {
                continue;
            }
            foreach ((array) ($result['hide_ids'] ?? []) as $id) {
                $hide[] = (int) $id;
            }
            foreach ((array) ($result['hide_codes'] ?? []) as $code) {
                $code = strtolower(trim((string) $code));
                foreach ($methodPayload as $row) {
                    if (strtolower($row['code']) === $code) {
                        $hide[] = $row['id'];
                    }
                }
            }
        }

        return array_values(array_unique($hide));
    }

    public static function resolveLogin(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::AUTH_LOGIN_RESOLVE)) {
            throw new InvalidArgumentException('This app did not declare auth.login.resolve.');
        }
        self::$loginResolvers[] = ['manifest' => $manifest, 'callback' => $callback];
    }

    /**
     * Register a verifier for imported customer password hashes stored as "scheme:hash".
     * Callback: function (string $hash, string $password): bool. Built-in scheme names
     * (LegacyPasswords::SCHEMES) cannot be replaced.
     */
    public static function passwordScheme(PluginManifest $manifest, string $scheme, callable $verify): void
    {
        if (! $manifest->can(Capabilities::AUTH_PASSWORD_LEGACY)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_PASSWORD_LEGACY.'.');
        }
        $scheme = strtolower(trim($scheme));
        if (! preg_match('/^[a-z0-9_]{2,40}$/', $scheme) || array_key_exists($scheme, LegacyPasswords::SCHEMES)) {
            throw new InvalidArgumentException('Invalid or built-in password scheme name: '.$scheme);
        }
        self::$passwordSchemes[$scheme] = ['manifest' => $manifest, 'callback' => $verify];
    }

    /** @return list<string> */
    public static function passwordSchemes(): array
    {
        return array_keys(self::$passwordSchemes);
    }

    public static function verifyPasswordScheme(string $scheme, string $hash, string $password): bool
    {
        $entry = self::$passwordSchemes[$scheme] ?? null;

        return $entry !== null && ($entry['callback'])($hash, $password) === true;
    }

    /**
     * Resolve an alternate login (username) to a customer email, or null.
     */
    public static function resolveCustomerLogin(string $identifier): ?string
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        foreach (self::$loginResolvers as $entry) {
            $result = ($entry['callback'])($identifier);
            if (! is_string($result)) {
                continue;
            }
            $email = trim($result);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }

    public static function configureRegister(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::AUTH_REGISTER)) {
            throw new InvalidArgumentException('This app did not declare auth.register.');
        }
        self::$registerConfigurers[] = ['manifest' => $manifest, 'callback' => $callback];
    }

    public static function onRegistered(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::AUTH_REGISTER)) {
            throw new InvalidArgumentException('This app did not declare auth.register.');
        }
        self::$registerListeners[] = ['manifest' => $manifest, 'callback' => $callback];
    }

    /**
     * @return array{is_enabled: bool, auto_login: bool}
     */
    public static function registerConfig(): array
    {
        $config = ['is_enabled' => true, 'auto_login' => true];
        foreach (self::$registerConfigurers as $entry) {
            $result = ($entry['callback'])();
            if (! is_array($result)) {
                continue;
            }
            if (array_key_exists('is_enabled', $result)) {
                $config['is_enabled'] = (bool) $result['is_enabled'];
            }
            if (array_key_exists('auto_login', $result)) {
                $config['auto_login'] = (bool) $result['auto_login'];
            }
        }

        return $config;
    }

    /**
     * @param  array<string, string>  $extra
     */
    public static function fireRegistered(int $customerId, array $extra = []): void
    {
        foreach (self::$registerListeners as $entry) {
            ($entry['callback'])($customerId, $extra);
        }
    }

    public static function scheduleTick(PluginManifest $manifest, callable $callback): void
    {
        if (! $manifest->can(Capabilities::SCHEDULE_TICK)) {
            throw new InvalidArgumentException('This app did not declare schedule.tick.');
        }
        self::$scheduleTicks[] = ['manifest' => $manifest, 'callback' => $callback];
    }

    /**
     * Run all registered schedule.tick callbacks. Returns how many ran.
     * One failing extension must not stop the rest.
     */
    public static function runScheduleTicks(): int
    {
        $ran = 0;
        foreach (self::$scheduleTicks as $entry) {
            try {
                ($entry['callback'])();
                $ran++;
            } catch (\Throwable) {
                // Keep ticking other extensions.
            }
        }

        return $ran;
    }

    /**
     * Register declared CSS/JS assets for the storefront (requires storefront.assets).
     *
     * @param  array{css?: list<string>, js?: list<string>}  $assets
     */
    public static function addStorefrontAssets(PluginManifest $manifest, array $assets): void
    {
        if (! $manifest->can(Capabilities::STOREFRONT_ASSETS)) {
            throw new InvalidArgumentException('This app did not declare storefront.assets.');
        }
        foreach (['css', 'js'] as $kind) {
            foreach (is_array($assets[$kind] ?? null) ? $assets[$kind] : [] as $file) {
                if (! is_string($file) || trim($file) === '' || str_contains($file, '..') || ! self::roomForAsset($manifest, 'storefront.'.$kind)) {
                    continue;
                }
                self::$storefrontAssets[$kind][] = $manifest->publicAssetUrl($file);
            }
        }
    }

    private static function roomForAsset(PluginManifest $manifest, string $kind): bool
    {
        $key = $manifest->vendor.'/'.$manifest->name.'/'.$kind;
        self::$assetCounts[$key] = (self::$assetCounts[$key] ?? 0) + 1;

        return self::$assetCounts[$key] <= self::ASSETS_PER_EXTENSION;
    }

    /**
     * Register CSS/JS from the app's assets/ folder for every admin page (requires admin.assets.global, certified).
     * Core renders them with the page's CSP nonce, so apps never rewrite the response HTML.
     *
     * @param  array{css?: list<string>, js?: list<string>}  $assets
     */
    public static function addAdminAssets(PluginManifest $manifest, array $assets): void
    {
        if (! $manifest->can(Capabilities::ADMIN_ASSETS_GLOBAL)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::ADMIN_ASSETS_GLOBAL.'.');
        }
        foreach (['css', 'js'] as $kind) {
            foreach (is_array($assets[$kind] ?? null) ? $assets[$kind] : [] as $file) {
                if (! is_string($file) || trim($file) === '' || str_contains($file, '..') || ! str_starts_with(ltrim($file, '/'), 'assets/')
                    || ! self::roomForAsset($manifest, 'admin.'.$kind)) {
                    continue;
                }
                self::$adminAssets[$kind][] = $manifest->publicAssetUrl($file);
            }
        }
    }

    /**
     * @return array{css: list<string>, js: list<string>}
     */
    public static function adminAssets(): array
    {
        return [
            'css' => array_values(array_unique(self::$adminAssets['css'])),
            'js' => array_values(array_unique(self::$adminAssets['js'])),
        ];
    }

    /**
     * @return array{css: list<string>, js: list<string>}
     */
    public static function storefrontAssets(): array
    {
        return [
            'css' => array_values(array_unique(self::$storefrontAssets['css'])),
            'js' => array_values(array_unique(self::$storefrontAssets['js'])),
        ];
    }

    protected static function listenAction(PluginManifest $manifest, string $action, string $when, callable $callback): void
    {
        if (! $manifest->can('hook.listen')) {
            throw new InvalidArgumentException('This app did not declare hook.listen.');
        }
        if (! ActionCatalog::allows($action)) {
            throw new InvalidArgumentException('Unknown action '.$action.'.');
        }
        $hook = 'action.'.$action.'.'.$when;
        if (! in_array($hook, $manifest->hooks, true)) {
            throw new InvalidArgumentException('This app cannot listen to '.$hook.'.');
        }
        // Plain arrays only, as for hooks()->listen(): no live models reach extension code.
        HookManager::listen($hook, static function (array $payload) use ($callback) {
            $result = $callback(HookCatalog::forExtension($payload));

            return is_array($result) ? HookCatalog::restoreModels($payload, $result) : $result;
        });
    }

    protected static function assertOwnClass(PluginManifest $manifest, string $class): void
    {
        $prefix = 'Modules\\'.$manifest::studly($manifest->vendor).'\\'.$manifest::studly($manifest->name).'\\';
        if (! str_starts_with($class, $prefix) || str_contains($class, '..')) {
            throw new InvalidArgumentException('Module controllers must live in '.$prefix);
        }
    }

    public static function guardCustomerImpersonation(PluginManifest $manifest, callable $policy): void
    {
        if (! $manifest->can(Capabilities::AUTH_IMPERSONATE)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_IMPERSONATE.'.');
        }
        self::$impersonationPolicies[] = $policy;
    }

    public static function onCustomerImpersonationStarted(PluginManifest $manifest, callable $listener): void
    {
        if (! $manifest->can(Capabilities::AUTH_IMPERSONATE)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_IMPERSONATE.'.');
        }
        self::$impersonationStartedListeners[] = $listener;
    }

    public static function onCustomerImpersonationStopped(PluginManifest $manifest, callable $listener): void
    {
        if (! $manifest->can(Capabilities::AUTH_IMPERSONATE)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_IMPERSONATE.'.');
        }
        self::$impersonationStoppedListeners[] = $listener;
    }

    public static function registerImpersonationBanner(PluginManifest $manifest, callable $presenter): void
    {
        if (! $manifest->can(Capabilities::AUTH_IMPERSONATE) && ! $manifest->can(Capabilities::STOREFRONT_SLOT)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_IMPERSONATE.' or '.Capabilities::STOREFRONT_SLOT.'.');
        }
        self::$impersonationBanners[] = $presenter;
    }

    /**
     * Evaluate all extension impersonation policies. Returns true if allowed, or string denial reason.
     */
    public static function checkImpersonationPolicies(object $admin, object $customer): bool|string
    {
        $ctx = [
            'admin_id' => (int) ($admin->id ?? 0),
            'role_ids' => method_exists($admin, 'roles') ? $admin->roles()->pluck('id')->map(fn ($id) => (int) $id)->all() : [],
            'customer_id' => (int) ($customer->id ?? 0),
            'customer_email' => (string) ($customer->email ?? ''),
        ];

        foreach (self::$impersonationPolicies as $policy) {
            $res = $policy($ctx);
            if ($res === false) {
                return 'Impersonation denied by extension policy.';
            }
            if (is_array($res) && array_key_exists('allowed', $res) && ! $res['allowed']) {
                return (string) ($res['reason'] ?? 'Impersonation denied by extension policy.');
            }
        }

        return true;
    }

    /** @param array<string, mixed> $context */
    public static function fireImpersonationStarted(array $context): void
    {
        foreach (self::$impersonationStartedListeners as $listener) {
            try {
                $listener($context);
            } catch (\Throwable) {
            }
        }
    }

    /** @param array<string, mixed> $context */
    public static function fireImpersonationStopped(array $context): void
    {
        foreach (self::$impersonationStoppedListeners as $listener) {
            try {
                $listener($context);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function impersonationBanner(object $customer, int $adminId): ?array
    {
        $ctx = [
            'customer_id' => (int) ($customer->id ?? 0),
            'customer_email' => (string) ($customer->email ?? ''),
            'admin_id' => $adminId,
        ];

        foreach (self::$impersonationBanners as $presenter) {
            try {
                $res = $presenter($ctx);
                if (is_array($res) && $res !== []) {
                    return [
                        'message' => isset($res['message']) ? strip_tags((string) $res['message']) : null,
                        'stop_label' => isset($res['stop_label']) ? strip_tags((string) $res['stop_label']) : null,
                        'tone' => isset($res['tone']) && in_array($res['tone'], ['amber', 'blue', 'rose', 'slate'], true) ? $res['tone'] : 'amber',
                    ];
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }
}
