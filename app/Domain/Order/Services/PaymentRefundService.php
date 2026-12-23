<?php

namespace App\Domain\Order\Services;

use App\Domain\Catalog\Services\GiftCardService;
use App\Domain\Customer\Services\LoyaltyService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Contracts\RefundsPayments;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Subscription\Services\SubscriptionBilling;
use App\Support\Hooks\HookManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Idempotent customer payment refunds through the configured gateway (when supported).
 */
class PaymentRefundService
{
    public function __construct(
        protected PaymentGatewayRegistry $gateways,
    ) {}

    /**
     * Refund up to $amount on a paid/partially-refunded order and update payment state.
     * No-op when the order is not in a refundable payment state or amount is zero.
     */
    public function refundAmount(Order $order, float $amount, string $comment = ''): void
    {
        $settled = DB::transaction(function () use ($order, $amount, $comment): ?Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('paymentMethod');

            if (! in_array($locked->payment_status, ['paid', 'partially_refunded'], true)) {
                return null;
            }

            $already = round((float) $locked->refunded_total, 2);
            $base = $this->refundBase($locked);
            $remaining = round(max(0, $base - $already), 2);
            $amount = round(min(max(0, $amount), $remaining), 2);
            if ($amount <= 0) {
                return null;
            }

            $hook = wento_action('order.refund', 'before', ['id' => (int) $locked->id, 'number' => (string) $locked->number, 'amount' => $amount]);
            if (! empty($hook['abort']) && is_string($hook['abort'])) {
                throw ValidationException::withMessages(['payment' => $hook['abort']]);
            }

            $driver = (string) ($locked->paymentMethod?->driver ?: 'offline');
            try {
                $gateway = $this->gateways->get($driver);
                if ($gateway instanceof RefundsPayments) {
                    $result = $gateway->refund($locked, $amount);
                    if ($result->status === 'failed') {
                        throw ValidationException::withMessages([
                            'payment' => $result->message ?: 'Payment gateway refund failed.',
                        ]);
                    }
                }
            } catch (ValidationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                report($e);
                throw ValidationException::withMessages([
                    'payment' => 'Could not refund through the payment driver.',
                ]);
            }

            $newRefunded = round($already + $amount, 2);
            $full = $newRefunded + 0.009 >= $base;

            Order::withoutEvents(function () use ($locked, $newRefunded, $full, $comment) {
                // Totals / payment_status are not mass-assignable — use trusted write.
                $locked->updateTrusted([
                    'refunded_total' => $newRefunded,
                    'payment_status' => $full ? 'refunded' : 'partially_refunded',
                ]);
                if ($comment !== '') {
                    $locked->statusHistories()->create([
                        'status' => $locked->status,
                        'comment' => $comment,
                    ]);
                }
            });

            // Model events are skipped above, so reverse loyalty points here.
            app(LoyaltyService::class)->syncOrderRefund($locked);

            wento_action('order.refund', 'after', [
                'id' => (int) $locked->id,
                'number' => (string) $locked->number,
                'amount' => $amount,
                'refunded_total' => $newRefunded,
                'payment_status' => $full ? 'refunded' : 'partially_refunded',
            ]);
            HookManager::fire('action.payment.refunded', [
                'order_id' => $locked->id,
                'number' => $locked->number,
                'amount' => $amount,
                'refunded_total' => $newRefunded,
                'payment_status' => $full ? 'refunded' : 'partially_refunded',
            ]);

            return $locked;
        });

        if ($settled) {
            $this->runRefundSideEffects($settled);
        }
    }

    /**
     * What the customer paid, which refunds are measured against. Refunds by product on the
     * admin order page lower grand_total and keep the original paid amount in
     * payment_details.paid_total, so grand_total alone would count those refunds twice.
     */
    protected function refundBase(Order $order): float
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $paid = (float) ($details['paid_total'] ?? 0);
        if (! empty($details['refunds']) && $paid > 0) {
            return round($paid, 2);
        }

        return round((float) $order->grand_total, 2);
    }

    /**
     * The order is written without model events above, so OrderObserver never sees the
     * refund. Run its refund side effects here (second review R16). Every step is
     * idempotent. They run after the refund is committed: the provider has already
     * returned the money, so a failure here is reported and must not undo the record
     * of the refund (a retry would refund twice).
     *
     * Partial refund: issued gift cards lose the refunded share of their value
     * (GiftCardService::handleOrderPartiallyRefunded). Full refund: issued gift cards
     * are cancelled/disabled, seller orders and earnings are marked refunded and the
     * seller ledger is debited, and a subscription started by this order is cancelled.
     * Stock is not restored here: a money refund does not mean the goods came back;
     * returns and the POS register restock themselves.
     */
    protected function runRefundSideEffects(Order $order): void
    {
        $full = $order->payment_status === 'refunded';
        $steps = $full
            ? [
                fn () => app(GiftCardService::class)->handleOrderRefunded($order),
                fn () => app(SellerService::class)->markOrderRefunded($order, restoreStock: false),
                fn () => app(SubscriptionBilling::class)->handleSignupOrderClosed($order),
            ]
            : [
                fn () => app(GiftCardService::class)->handleOrderPartiallyRefunded($order),
            ];

        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
