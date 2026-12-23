<?php

namespace App\Domain\Customer\Services;

use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\LoyaltyMovement;
use App\Domain\Localization\Money;
use App\Domain\Order\Models\Order;
use App\Domain\Settings\LoyaltySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class LoyaltyService
{
    public function balance(Customer $customer): int
    {
        if (! Schema::hasTable('loyalty_movements')) {
            return 0;
        }

        return (int) LoyaltyMovement::query()->where('customer_id', $customer->id)->sum('points');
    }

    public function earn(Customer $customer, Order $order): void
    {
        if (! LoyaltySettings::enabled()) {
            return;
        }
        $points = $this->pointsEarnedFor($order);
        if ($points < 1) {
            return;
        }
        $ref = 'earn:'.$order->number;
        if (LoyaltyMovement::query()->where('customer_id', $customer->id)->where('reference', $ref)->exists()) {
            return;
        }
        LoyaltyMovement::query()->create([
            'customer_id' => $customer->id,
            'points' => $points,
            'type' => LoyaltyMovement::TYPE_EARN,
            'reference' => $ref,
            'order_id' => $order->id,
        ]);
    }

    /**
     * Points for a paid order. Earned on the default-currency value of what was paid
     * (orders.grand_total is in the shopper's currency), so the same purchase earns the
     * same points whichever currency the shopper picked; points are redeemed in the
     * default currency too.
     */
    public function pointsEarnedFor(Order $order): int
    {
        $paid = Money::toDefaultAtRate((float) $order->grand_total, (float) ($order->currency_rate ?: 1));

        return (int) floor(round($paid * LoyaltySettings::earnPercent() / 100, 6));
    }

    /**
     * Spend exactly $points. Refuses (validation error) when the balance is short
     * instead of silently spending fewer points than the order was credited for.
     */
    public function redeem(Customer $customer, int $points, string $reference, ?int $orderId = null): void
    {
        if ($points < 1) {
            return;
        }
        DB::transaction(function () use ($customer, $points, $reference, $orderId) {
            // Serialize per-customer redemption so concurrent checkouts
            // cannot both spend the same points.
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            if (LoyaltyMovement::query()->where('customer_id', $customer->id)->where('reference', $reference)->exists()) {
                return;
            }
            $this->assertCanRedeem($customer, $points);
            LoyaltyMovement::query()->create([
                'customer_id' => $customer->id,
                'points' => -$points,
                'type' => LoyaltyMovement::TYPE_REDEEM,
                'reference' => $reference,
                'order_id' => $orderId,
            ]);
        });
    }

    /**
     * Reverse loyalty points after an order is (partly) refunded or cancelled.
     *
     * Earned points are clawed back in proportion to the refunded share of the
     * order (all of them on a full refund or cancellation). Points the customer
     * spent on the order are given back once the order is fully refunded or
     * cancelled. Safe to call repeatedly: every call reconciles the ledger
     * against what was already reversed for this order, so nothing is reversed
     * twice. A reversal never takes the balance below zero; the part that could
     * not be taken back is logged and noted on the order instead.
     */
    public function syncOrderRefund(Order $order): void
    {
        if (! $order->customer_id || ! Schema::hasTable('loyalty_movements')) {
            return;
        }

        $full = in_array((string) $order->status, ['cancelled', 'refunded'], true)
            || (string) $order->payment_status === 'refunded';
        $fraction = $full ? 1.0 : $this->refundedFraction($order);
        if ($fraction <= 0) {
            return;
        }

        DB::transaction(function () use ($order, $full, $fraction) {
            $customer = Customer::query()->whereKey($order->customer_id)->lockForUpdate()->first();
            if (! $customer) {
                return;
            }
            $number = (string) $order->number;

            $earned = (int) LoyaltyMovement::query()
                ->where('customer_id', $customer->id)
                ->where('reference', 'earn:'.$number)
                ->sum('points');
            if ($earned > 0) {
                $target = $full ? $earned : min($earned, (int) floor($earned * $fraction));
                $prefix = 'earn-reversal:'.$number.':';
                // References carry the cumulative number of points due back, so
                // a later call only books the difference.
                $accounted = 0;
                foreach (LoyaltyMovement::query()
                    ->where('customer_id', $customer->id)
                    ->where('order_id', $order->id)
                    ->where('reference', 'like', $prefix.'%')
                    ->pluck('reference') as $reference) {
                    if (! str_starts_with((string) $reference, $prefix)) {
                        continue;
                    }
                    $accounted = max($accounted, (int) substr((string) $reference, strlen($prefix)));
                }
                $due = $target - $accounted;
                if ($due > 0) {
                    $take = min($due, max(0, $this->balance($customer)));
                    LoyaltyMovement::query()->create([
                        'customer_id' => $customer->id,
                        'points' => -$take,
                        'type' => LoyaltyMovement::TYPE_ADJUST,
                        'reference' => $prefix.$target,
                        'order_id' => $order->id,
                    ]);
                    if ($take < $due) {
                        $short = $due - $take;
                        Log::warning('Loyalty reversal capped at customer balance.', [
                            'order' => $number,
                            'customer_id' => (int) $customer->id,
                            'points_due' => $due,
                            'points_reversed' => $take,
                        ]);
                        $order->statusHistories()->create([
                            'status' => (string) $order->status,
                            'comment' => 'Loyalty: '.$short.' earned point(s) could not be reversed because the customer had already spent them.',
                        ]);
                    }
                }
            }

            if ($full) {
                $spent = -1 * (int) LoyaltyMovement::query()
                    ->where('customer_id', $customer->id)
                    ->where('order_id', $order->id)
                    ->where('type', LoyaltyMovement::TYPE_REDEEM)
                    ->where('reference', 'order:'.$number)
                    ->sum('points');
                $restoreRef = 'redeem-restore:'.$number;
                if ($spent > 0 && ! LoyaltyMovement::query()
                    ->where('customer_id', $customer->id)
                    ->where('reference', $restoreRef)
                    ->exists()) {
                    LoyaltyMovement::query()->create([
                        'customer_id' => $customer->id,
                        'points' => $spent,
                        'type' => LoyaltyMovement::TYPE_ADJUST,
                        'reference' => $restoreRef,
                        'order_id' => $order->id,
                    ]);
                }
            }
        });
    }

    /** Refunded share of what was paid for the order (0..1). */
    protected function refundedFraction(Order $order): float
    {
        $refunded = (float) ($order->refunded_total ?? 0);
        if ($refunded <= 0) {
            return 0.0;
        }
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        // Admin item refunds shrink grand_total and remember the original paid total.
        $basis = max((float) $order->grand_total, (float) ($details['paid_total'] ?? 0));
        if ($basis <= 0) {
            return 1.0;
        }

        return min(1.0, $refunded / $basis);
    }

    /**
     * @throws ValidationException when the customer holds fewer than $points
     */
    public function assertCanRedeem(Customer $customer, int $points): void
    {
        if ($points > 0 && $this->balance($customer) < $points) {
            throw ValidationException::withMessages([
                'loyalty' => 'Your loyalty points balance has changed. Review your order and try again.',
            ]);
        }
    }

    /** Default-currency value of $points, rounded down to the cent. */
    public function valueOf(int $points): float
    {
        return floor(round(max(0, $points) * LoyaltySettings::pointValue() * 100, 6)) / 100;
    }

    /** Points needed to cover a default-currency amount (rounded up: no free fraction). */
    public function pointsForAmount(float $amount): int
    {
        $value = LoyaltySettings::pointValue();
        if ($value <= 0) {
            return 0;
        }

        return (int) ceil(round(max(0, $amount) / $value, 6));
    }
}
