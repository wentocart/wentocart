<?php

namespace App\Domain\Payment\Support;

use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\Services\SavedMethodCharger;
use App\Domain\Security\SafeRedirect;
use App\Domain\Subscription\Models\CustomerSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read side of saved payment methods for the account page, the subscription pages and the
 * admin customer card. Renewals pick the method the same way SavedMethodCharger::methodFor()
 * does: the customer's usable method for the subscription's gateway, default first, newest next.
 * There is no per-subscription method column, so "which card renews this" is always derived.
 */
final class SavedMethodView
{
    /** Subscription statuses that will (or may again) try to charge a saved method. */
    public const LIVE_STATUSES = [
        CustomerSubscription::STATUS_ACTIVE,
        CustomerSubscription::STATUS_TRIALING,
        CustomerSubscription::STATUS_PAUSED,
        CustomerSubscription::STATUS_PAST_DUE,
    ];

    /**
     * @return Collection<int, SavedPaymentMethod>
     */
    public static function methodsFor(int $customerId, bool $withRevoked = false): Collection
    {
        return SavedPaymentMethod::query()
            ->where('customer_id', $customerId)
            ->when(! $withRevoked, fn ($q) => $q->whereNull('revoked_at'))
            ->orderByRaw('revoked_at IS NULL DESC')
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Rows for the UI, with how many live subscriptions each method currently renews.
     *
     * @return list<array<string, mixed>>
     */
    public static function present(int $customerId, bool $withRevoked = false): array
    {
        $methods = self::methodsFor($customerId, $withRevoked);
        $counts = self::subscriptionCounts($customerId, $methods);

        return $methods->map(fn (SavedPaymentMethod $m) => self::row($m, $counts[(int) $m->id] ?? 0))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(SavedPaymentMethod $m, int $subscriptions = 0): array
    {
        return [
            'id' => (int) $m->id,
            'driver' => (string) $m->driver,
            'kind' => self::isWallet($m) ? 'wallet' : 'card',
            'label' => self::label($m),
            'brand' => $m->brand,
            'last4' => $m->last4,
            'exp_month' => $m->exp_month,
            'exp_year' => $m->exp_year,
            'expiry' => $m->exp_year ? sprintf('%02d/%d', (int) ($m->exp_month ?: 12), (int) $m->exp_year) : null,
            'is_default' => (bool) $m->is_default && ! $m->isRevoked(),
            'is_expired' => $m->isExpired(),
            'is_revoked' => $m->isRevoked(),
            'revoked_at' => optional($m->revoked_at)?->toIso8601String(),
            'created_at' => optional($m->created_at)?->toIso8601String(),
            'pending_action_url' => $m->isRevoked() ? null : SafeRedirect::sanitize($m->pending_action_url),
            'subscriptions' => $subscriptions,
        ];
    }

    /** "Visa •••• 4242", "PayPal", "PayPal (name@example.com)". */
    public static function label(SavedPaymentMethod $m): string
    {
        if (self::isWallet($m) && strcasecmp((string) $m->brand, 'paypal') === 0) {
            return 'PayPal';
        }

        return $m->label();
    }

    public static function isWallet(SavedPaymentMethod $m): bool
    {
        return str_contains(strtolower((string) $m->driver), 'paypal') && ! $m->last4;
    }

    /**
     * The method the next renewal of this subscription would charge, or null when it is
     * paid by link (no usable method, gateway cannot charge off-session, or the store
     * turned automatic charging off).
     */
    public static function renewalMethod(CustomerSubscription $row, ?Collection $methods = null): ?SavedPaymentMethod
    {
        $order = $row->order;
        if (! $order instanceof Order || ! $row->customer_id || ! SavedMethodCharger::enabled()) {
            return null;
        }
        $charger = app(SavedMethodCharger::class);
        if (! $charger->canCharge($order)) {
            return null;
        }
        $driver = self::driverOf($order);
        $methods ??= self::methodsFor((int) $row->customer_id);

        return $methods
            ->filter(fn (SavedPaymentMethod $m) => strtolower((string) $m->driver) === $driver && $m->isUsable())
            ->sortByDesc(fn (SavedPaymentMethod $m) => ((int) $m->is_default) * 1_000_000_000_000 + (int) $m->id)
            ->first();
    }

    /**
     * Summary for subscription pages.
     *
     * @return array{mode: string, method_id: int|null, label: string|null, pending_action_url: string|null}
     */
    public static function renewalSummary(CustomerSubscription $row, ?Collection $methods = null): array
    {
        $method = self::renewalMethod($row, $methods);

        return [
            'mode' => $method ? 'saved' : 'link',
            'method_id' => $method ? (int) $method->id : null,
            'label' => $method ? self::label($method) : null,
            'pending_action_url' => $method ? SafeRedirect::sanitize($method->pending_action_url) : null,
        ];
    }

    /**
     * method id => number of live subscriptions it would renew.
     *
     * @param  Collection<int, SavedPaymentMethod>  $methods
     * @return array<int, int>
     */
    public static function subscriptionCounts(int $customerId, Collection $methods): array
    {
        $usable = $methods->filter(fn (SavedPaymentMethod $m) => $m->isUsable());
        if ($usable->isEmpty()) {
            return [];
        }
        $counts = [];
        $rows = CustomerSubscription::query()
            ->where('customer_id', $customerId)
            ->whereIn('status', self::LIVE_STATUSES)
            ->with('order.paymentMethod')
            ->get();
        foreach ($rows as $row) {
            $m = self::renewalMethod($row, $usable);
            if ($m) {
                $counts[(int) $m->id] = ($counts[(int) $m->id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Live subscriptions that would lose automatic renewal if this method were removed
     * (it renews them and there is no other usable method for the same gateway).
     */
    public static function subscriptionsLosingAutoRenew(SavedPaymentMethod $method): int
    {
        $methods = self::methodsFor((int) $method->customer_id);
        $others = $methods->reject(fn (SavedPaymentMethod $m) => (int) $m->id === (int) $method->id);
        $lost = 0;
        $rows = CustomerSubscription::query()
            ->where('customer_id', $method->customer_id)
            ->whereIn('status', self::LIVE_STATUSES)
            ->with('order.paymentMethod')
            ->get();
        foreach ($rows as $row) {
            $current = self::renewalMethod($row, $methods);
            if ($current && (int) $current->id === (int) $method->id && ! self::renewalMethod($row, $others)) {
                $lost++;
            }
        }

        return $lost;
    }

    /** Make this the customer's one default method. */
    public static function makeDefault(SavedPaymentMethod $method): void
    {
        DB::transaction(function () use ($method) {
            SavedPaymentMethod::query()->where('customer_id', $method->customer_id)->update(['is_default' => false]);
            $method->forceFill(['is_default' => true])->save();
        });
    }

    /** Soft-revoke; when it was the default, the newest usable method becomes the default. */
    public static function remove(SavedPaymentMethod $method): void
    {
        DB::transaction(function () use ($method) {
            $wasDefault = (bool) $method->is_default;
            $method->revoke();
            if (! $wasDefault) {
                return;
            }
            $next = self::methodsFor((int) $method->customer_id)
                ->first(fn (SavedPaymentMethod $m) => $m->isUsable());
            if ($next) {
                $next->forceFill(['is_default' => true])->save();
            }
        });
    }

    private static function driverOf(Order $order): string
    {
        $order->loadMissing('paymentMethod');

        return strtolower(trim((string) ($order->paymentMethod?->driver ?: '')));
    }
}
