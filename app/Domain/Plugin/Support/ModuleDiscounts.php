<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Checkout\Models\Cart;
use App\Domain\Checkout\Services\CartService;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Promo\Models\DiscountRedemption;
use App\Domain\Promo\Models\DiscountRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Voucher codes for extensions (birthday gifts, rewards, scratch cards, mass codes).
 *
 * Only coupon codes: an extension cannot add automatic cart or catalog discounts here. It sees and changes only the
 * codes it made itself; rules of the merchant and of other extensions stay out of reach. Core checks every
 * value and still applies the code at the cart, with all limits.
 */
class ModuleDiscounts
{
    public const MAX_BATCH = 500;

    private const ACTIONS = ['percent', 'amount', 'set_price', 'buy_x_get_y'];

    private const CONDITIONS = [
        'customer_ids' => 'customer',
        'customer_group_ids' => 'customer_group',
        'product_ids' => 'product',
        'category_ids' => 'category',
        'brand_ids' => 'brand',
    ];

    public function __construct(protected PluginManifest $manifest) {}

    /** Shops that updated get the owner column here when the upgrade patch did not run yet. */
    public static function ensureStorage(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        DiscountRedemption::ensureStorage();
        if (! Schema::hasColumn('discount_rules', 'extension')) {
            Schema::table('discount_rules', function ($table): void {
                $table->string('extension', 120)->nullable()->index();
            });
        }
        $done = true;
    }

    /**
     * Make one voucher code.
     *
     * Input: name, action (percent, amount, set_price, buy_x_get_y), value, and optionally code (else prefix + length
     * of the random part), currency_code, min_cart, min_qty, max_discount, max_uses, max_uses_per_customer,
     * starts_at, expires_at (Y-m-d H:i[:s], shop server time), is_enabled, customer_ids, customer_group_ids,
     * product_ids, category_ids, brand_ids, priority, stop_further.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the voucher, see find()
     */
    public function create(array $input): array
    {
        $this->assertCan();

        return DB::transaction(fn (): array => $this->serialize($this->insert($input)));
    }

    /**
     * Make many codes with the same rules, all or none.
     *
     * @param  array<string, mixed>  $input  as create(), without code
     * @return list<array<string, mixed>>
     */
    public function createMany(array $input, int $count): array
    {
        $this->assertCan();
        if ($count < 1 || $count > self::MAX_BATCH) {
            throw ValidationException::withMessages(['count' => 'Make between 1 and '.self::MAX_BATCH.' codes at once.']);
        }
        unset($input['code']);

        return DB::transaction(function () use ($input, $count): array {
            $out = [];
            for ($i = 0; $i < $count; $i++) {
                $out[] = $this->serialize($this->insert($input));
            }

            return $out;
        });
    }

    /** @return array<string, mixed>|null null when the code is not one of this app */
    public function find(int $id): ?array
    {
        $this->assertCan();
        $rule = $this->own()->with('conditions')->find($id);

        return $rule ? $this->serialize($rule) : null;
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        $this->assertCan();
        $rule = $this->own()->with('conditions')->where('code', self::cleanCode($code))->first();

        return $rule ? $this->serialize($rule) : null;
    }

    /** Whether any voucher in the shop, also one of the merchant, uses this code. */
    public function codeTaken(string $code): bool
    {
        $this->assertCan();

        return DiscountRule::query()->withoutGlobalScope('shop')->where('code', self::cleanCode($code))->exists();
    }

    /**
     * Codes of this app in the order they were made.
     *
     * @param  array{customer_id?: int, live?: bool}  $filter
     * @return list<array<string, mixed>>
     */
    public function page(int $afterId = 0, int $limit = 100, array $filter = []): array
    {
        $this->assertCan();
        $query = $this->own()->with('conditions')->where('id', '>', $afterId)->orderBy('id')->limit(max(1, min(500, $limit)));
        if (! empty($filter['live'])) {
            $query->live();
        }
        if (! empty($filter['customer_id'])) {
            $id = (int) $filter['customer_id'];
            $query->whereHas('conditions', fn ($q) => $q->where('type', 'customer')
                ->where(fn ($w) => $w->whereJsonContains('value_ids', $id)->orWhereJsonContains('value_ids', (string) $id)));
        }

        return $query->get()->map(fn (DiscountRule $rule): array => $this->serialize($rule))->values()->all();
    }

    /**
     * Change a voucher of this app. Fields that are not given stay as they are; the code cannot change.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(int $id, array $input): array
    {
        $this->assertCan();
        $rule = $this->require($id);

        return DB::transaction(function () use ($rule, $input): array {
            $now = $this->serialize($rule);
            $clean = $this->clean(array_merge(array_diff_key($now, ['id' => 1, 'code' => 1]), array_diff_key($input, ['code' => 1])));
            $rule->fill($clean['fields'])->save();
            if (array_intersect_key($input, self::CONDITIONS) !== []) {
                $rule->conditions()->delete();
                foreach ($clean['conditions'] as $condition) {
                    $rule->conditions()->create($condition);
                }
            }

            return $this->serialize($rule->refresh()->load('conditions'));
        });
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->assertCan();
        $this->require($id)->update(['is_enabled' => $enabled]);
    }

    public function delete(int $id): bool
    {
        $this->assertCan();
        $rule = $this->own()->find($id);
        if (! $rule) {
            return false;
        }

        return (bool) $rule->delete();
    }

    /**
     * Orders that used the voucher.
     *
     * @return list<array{order_id: ?int, customer_id: ?int, used_at: string}>
     */
    public function uses(int $id, int $limit = 100): array
    {
        $this->assertCan();
        $this->require($id);

        return DiscountRedemption::query()->where('discount_rule_id', $id)->orderBy('id')->limit(max(1, min(500, $limit)))->get()
            ->map(fn (DiscountRedemption $row): array => [
                'order_id' => $row->order_id ? (int) $row->order_id : null,
                'customer_id' => $row->customer_id ? (int) $row->customer_id : null,
                'used_at' => (string) $row->created_at,
            ])->all();
    }

    /** Give a use back, for example after the order was cancelled. False when the order did not use it. */
    public function giveBack(int $id, int $orderId): bool
    {
        $this->assertCan();
        $rule = $this->require($id);

        return DB::transaction(function () use ($rule, $orderId): bool {
            if (DiscountRedemption::query()->where('discount_rule_id', $rule->id)->where('order_id', $orderId)->delete() === 0) {
                return false;
            }
            DiscountRule::query()->whereKey($rule->id)->where('used_count', '>', 0)->decrement('used_count');

            return true;
        });
    }

    /**
     * Voucher codes the merchant made in the admin (requires discounts.read). Codes that belong to certain
     * customers have "customer_ids": do not show them to others.
     *
     * @return list<array<string, mixed>>
     */
    public function shopCodes(int $afterId = 0, int $limit = 100): array
    {
        $this->assertCanRead();

        return $this->codes()->whereNull('extension')->whereNull('seller_id')->where('id', '>', $afterId)->orderBy('id')->limit(max(1, min(500, $limit)))->get()
            ->map(fn (DiscountRule $rule): array => $this->serialize($rule))->all();
    }

    /**
     * Live codes that are bound to this customer, whoever made them (requires discounts.read).
     *
     * @return list<array<string, mixed>>
     */
    public function customerCodes(int $customerId, int $limit = 50): array
    {
        $this->assertCanRead();
        if ($customerId < 1) {
            return [];
        }
        $rules = DB::table('discount_rule_conditions')->where('type', 'customer')
            ->where(fn ($query) => $query->whereJsonContains('value_ids', $customerId)->orWhereJsonContains('value_ids', (string) $customerId))
            ->orderByDesc('discount_rule_id')->limit(500)->pluck('discount_rule_id');

        return $this->codes()->live()->whereIn('id', $rules)->orderByDesc('id')->limit(max(1, min(200, $limit)))->get()
            ->map(fn (DiscountRule $rule): array => $this->serialize($rule))->all();
    }

    /**
     * What codes would bring for a cart, without changing it (requires discounts.read). Amounts in the default currency.
     *
     * @param  list<int>  $ids  at most 100
     * @return array{subtotal: float, discount: float, applied: ?int, applied_gain: float, rules: array<int, array{reason: string, missing_amount: float, missing_qty: int, amount: float, gain: float}>}
     */
    public function preview(int $cartId, array $ids): array
    {
        $this->assertCanRead();
        $cart = Cart::query()->find($cartId);
        if (! $cart) {
            return ['subtotal' => 0.0, 'discount' => 0.0, 'applied' => null, 'applied_gain' => 0.0, 'rules' => []];
        }

        return app(CartService::class)->previewCoupons($cart, $this->codes()->whereIn('id', array_slice(array_map('intval', $ids), 0, 100))->get());
    }

    private function codes()
    {
        self::ensureStorage();

        return DiscountRule::query()->with('conditions')->where('apply_as', 'coupon')->whereNotNull('code')->where('code', '!=', '');
    }

    private function assertCanRead(): void
    {
        if (! $this->manifest->can(Capabilities::DISCOUNTS_READ)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::DISCOUNTS_READ.'.');
        }
    }

    private function own()
    {
        self::ensureStorage();

        return DiscountRule::query()->where('extension', $this->manifest->id());
    }

    private function require(int $id): DiscountRule
    {
        $rule = $this->own()->with('conditions')->find($id);
        if (! $rule) {
            throw ValidationException::withMessages(['id' => 'Voucher '.$id.' was not found.']);
        }

        return $rule;
    }

    /** @param  array<string, mixed>  $input */
    private function insert(array $input): DiscountRule
    {
        self::ensureStorage();
        $clean = $this->clean($input);
        $code = self::cleanCode((string) ($input['code'] ?? ''));
        if ($code !== '') {
            if (strlen($code) < 4) {
                throw ValidationException::withMessages(['code' => 'A code needs at least 4 letters or digits.']);
            }
            if ($this->codeTaken($code)) {
                throw ValidationException::withMessages(['code' => 'The code '.$code.' is used already.']);
            }
        } else {
            $code = $this->freeCode((string) ($input['prefix'] ?? ''), (int) ($input['length'] ?? 8));
        }
        $rule = new DiscountRule($clean['fields'] + ['apply_as' => 'coupon', 'code' => $code]);
        $rule->used_count = 0;
        $rule->forceFill(['extension' => $this->manifest->id()])->save();
        foreach ($clean['conditions'] as $condition) {
            $rule->conditions()->create($condition);
        }

        return $rule->load('conditions');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{fields: array<string, mixed>, conditions: list<array{type: string, value_ids: list<int>}>}
     */
    private function clean(array $input): array
    {
        $errors = [];
        $name = Str::limit(trim(strip_tags((string) ($input['name'] ?? ''))), 190, '');
        if ($name === '') {
            $errors['name'] = 'A voucher needs a name.';
        }
        $action = (string) ($input['action'] ?? 'percent');
        if (! in_array($action, self::ACTIONS, true)) {
            $errors['action'] = 'Unknown kind of discount.';
        }
        $value = round((float) ($input['value'] ?? 0), 2);
        if ($value <= 0 || ($action === 'percent' && $value > 100) || $value > 99999999) {
            $errors['value'] = $action === 'percent' ? 'A percentage lies between 0.01 and 100.' : 'The value must be above 0.';
        }
        $currency = strtoupper(trim((string) ($input['currency_code'] ?? '')));
        if ($currency !== '' && ! preg_match('/^[A-Z]{3}$/', $currency)) {
            $errors['currency_code'] = 'A currency has three letters.';
        }
        $dates = [];
        foreach (['starts_at', 'expires_at'] as $key) {
            $dates[$key] = null;
            if (! empty($input[$key])) {
                try {
                    $dates[$key] = Carbon::parse((string) $input[$key]);
                } catch (\Throwable) {
                    $errors[$key] = 'This is no date.';
                }
            }
        }
        if ($dates['starts_at'] && $dates['expires_at'] && $dates['expires_at']->lt($dates['starts_at'])) {
            $errors['expires_at'] = 'The end lies before the start.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $number = fn (string $key, bool $whole) => ($input[$key] ?? null) === null || $input[$key] === '' || (float) $input[$key] <= 0
            ? null : ($whole ? max(1, (int) $input[$key]) : round((float) $input[$key], 2));
        $conditions = [];
        foreach (self::CONDITIONS as $key => $type) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($input[$key] ?? [])), fn (int $id): bool => $id > 0)));
            if ($ids !== []) {
                $conditions[] = ['type' => $type, 'value_ids' => array_slice($ids, 0, 2000)];
            }
        }

        return [
            'fields' => [
                'name' => $name,
                'action' => $action,
                'value' => $value,
                'currency_code' => $currency !== '' ? $currency : null,
                'priority' => max(1, min(9999, (int) ($input['priority'] ?? 100))),
                'stop_further' => (bool) ($input['stop_further'] ?? false),
                'min_cart' => $number('min_cart', false),
                'min_qty' => $number('min_qty', true),
                'max_discount' => $number('max_discount', false),
                'max_uses' => $number('max_uses', true),
                'max_uses_per_customer' => $number('max_uses_per_customer', true),
                'starts_at' => $dates['starts_at'],
                'expires_at' => $dates['expires_at'],
                'is_enabled' => (bool) ($input['is_enabled'] ?? true),
            ],
            'conditions' => $conditions,
        ];
    }

    private static function cleanCode(string $code): string
    {
        return substr((string) preg_replace('/[^A-Z0-9_-]/', '', strtoupper(trim($code))), 0, 60);
    }

    /** Random part without letters and digits that look alike. */
    private function freeCode(string $prefix, int $length): string
    {
        $signs = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $prefix = self::cleanCode($prefix);
        $length = max(6, min(24, $length));
        for ($try = 0; $try < 20; $try++) {
            $code = $prefix;
            for ($i = 0; $i < $length + intdiv($try, 5); $i++) {
                $code .= $signs[random_int(0, strlen($signs) - 1)];
            }
            if (! $this->codeTaken($code)) {
                return $code;
            }
        }
        throw ValidationException::withMessages(['code' => 'No free code was found, use a longer one.']);
    }

    /** @return array<string, mixed> */
    private function serialize(DiscountRule $rule): array
    {
        $out = [
            'id' => (int) $rule->id,
            'code' => (string) $rule->code,
            'name' => (string) $rule->name,
            'action' => (string) $rule->action,
            'value' => (float) $rule->value,
            'currency_code' => $rule->currency_code ? (string) $rule->currency_code : null,
            'priority' => (int) $rule->priority,
            'stop_further' => (bool) $rule->stop_further,
            'min_cart' => $rule->min_cart !== null ? (float) $rule->min_cart : null,
            'min_qty' => $rule->min_qty !== null ? (int) $rule->min_qty : null,
            'max_discount' => $rule->max_discount !== null ? (float) $rule->max_discount : null,
            'max_uses' => $rule->max_uses !== null ? (int) $rule->max_uses : null,
            'max_uses_per_customer' => $rule->max_uses_per_customer !== null ? (int) $rule->max_uses_per_customer : null,
            'starts_at' => $rule->starts_at?->format('Y-m-d H:i:s'),
            'expires_at' => $rule->expires_at?->format('Y-m-d H:i:s'),
            'is_enabled' => (bool) $rule->is_enabled,
            'used_count' => (int) $rule->used_count,
            'is_live' => $rule->isLive(),
        ];
        foreach (self::CONDITIONS as $key => $type) {
            $condition = $rule->conditions->firstWhere('type', $type);
            $out[$key] = $condition ? array_map('intval', $condition->values()) : [];
        }

        return $out;
    }

    private function assertCan(): void
    {
        if (! $this->manifest->can(Capabilities::DISCOUNTS_WRITE)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::DISCOUNTS_WRITE.'.');
        }
    }
}
