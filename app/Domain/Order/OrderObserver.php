<?php

namespace App\Domain\Order;

use App\Domain\Catalog\Services\GiftCardService;
use App\Domain\Customer\Services\LoyaltyService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Notify\AdminInbox;
use App\Domain\Ops\CommerceTopics;
use App\Domain\Ops\WebhookPayload;
use App\Domain\Order\Models\Order;
use App\Domain\Settings\ShopMailer;
use App\Domain\Subscription\Services\SubscriptionBilling;

class OrderObserver
{
    /** Small plain payload for extension order and payment actions. */
    protected function actionPayload(Order $order): array
    {
        return [
            'id' => (int) $order->id,
            'order_id' => (int) $order->id,
            'number' => (string) $order->number,
            'status' => (string) $order->status,
            'payment_status' => (string) $order->payment_status,
            'grand_total' => (float) $order->grand_total,
            'currency' => (string) ($order->currency_code ?? ''),
            'customer_id' => $order->customer_id ? (int) $order->customer_id : null,
        ];
    }

    public function creating(Order $order): void
    {
        wento_action('order.create', 'before', array_filter([
            'number' => (string) $order->number,
            'customer_id' => $order->customer_id ? (int) $order->customer_id : null,
            'grand_total' => (float) $order->grand_total,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    public function updating(Order $order): void
    {
        $payload = $this->actionPayload($order) + ['previous_status' => (string) $order->getOriginal('status')];
        wento_action('order.save', 'before', $payload);
        if ($order->isDirty('status') && $order->status === 'cancelled') {
            wento_action('order.cancel', 'before', $payload);
        }
    }

    public function created(Order $order): void
    {
        if ($order->payment_status === 'paid') {
            \App\Support\Hooks\HookManager::fire('action.payment.captured', $this->actionPayload($order) + ['amount' => (float) $order->grand_total]);
        } elseif ($order->payment_status === 'authorized') {
            \App\Support\Hooks\HookManager::fire('action.payment.authorized', $this->actionPayload($order) + ['amount' => (float) $order->grand_total]);
        }
        if ($order->payment_status === 'paid') {
            app(ShopMailer::class)->orderPaid($order);
            app(GiftCardService::class)->issueForPaidOrder($order);
            app(SellerService::class)->markOrderPaid($order);
            app(SubscriptionBilling::class)->startFromOrder($order);
        }
        CommerceTopics::notify('order.placed', WebhookPayload::order($order));
        AdminInbox::orderPlaced($order);
    }

    public function updated(Order $order): void
    {
        $action = $this->actionPayload($order) + ['previous_status' => (string) $order->getOriginal('status')];
        wento_action('order.save', 'after', $action);
        if ($order->wasChanged('status') && $order->status === 'cancelled') {
            wento_action('order.cancel', 'after', $action);
        }
        if ($order->wasChanged('payment_status')) {
            // PaymentRefundService writes refunds without model events and fires action.payment.refunded itself.
            $paymentHook = match ((string) $order->payment_status) {
                'paid' => 'action.payment.captured',
                'authorized' => 'action.payment.authorized',
                'failed' => 'action.payment.failed',
                'refunded', 'partially_refunded' => 'action.payment.refunded',
                default => null,
            };
            if ($paymentHook !== null) {
                \App\Support\Hooks\HookManager::fire($paymentHook, $action + [
                    'amount' => (float) ($paymentHook === 'action.payment.refunded' ? $order->refunded_total : $order->grand_total),
                    'previous_payment_status' => (string) $order->getOriginal('payment_status'),
                ]);
            }
        }
        if ($order->wasChanged('payment_status') && $order->payment_status === 'failed') {
            // A renewal charge the provider held for review and then declined.
            app(SubscriptionBilling::class)->renewalPaymentFailed($order);
        }
        if ($order->wasChanged('payment_status') && $order->payment_status === 'paid') {
            app(ShopMailer::class)->orderPaid($order);
            app(GiftCardService::class)->issueForPaidOrder($order);
            app(SellerService::class)->markOrderPaid($order);
            app(SubscriptionBilling::class)->startFromOrder($order);
        }

        if ($order->wasChanged('payment_status') && $order->payment_status === 'failed') {
            app(SubscriptionBilling::class)->handleSignupOrderClosed($order);
        }

        // A refund can be expressed either as an order status or as a payment
        // status; both must cancel/disable the cards issued for this order.
        $refundedByStatus = $order->wasChanged('status') && $order->status === 'refunded';
        $refundedByPayment = $order->wasChanged('payment_status') && $order->payment_status === 'refunded';

        if ($refundedByStatus || $refundedByPayment) {
            app(GiftCardService::class)->handleOrderRefunded($order);
            app(SellerService::class)->markOrderRefunded($order);
            app(SubscriptionBilling::class)->handleSignupOrderClosed($order);
        }

        if (
            ($order->wasChanged('refunded_total') && (float) $order->refunded_total > 0)
            || $refundedByStatus
            || $refundedByPayment
            || ($order->wasChanged('status') && $order->status === 'cancelled')
        ) {
            app(LoyaltyService::class)->syncOrderRefund($order);
        }

        if ($order->wasChanged('status') && $order->status === 'cancelled') {
            app(GiftCardService::class)->handleOrderCancelled($order);
            app(SubscriptionBilling::class)->handleSignupOrderClosed($order);
        }

        if ($order->wasChanged('payment_status') && $order->payment_status === 'paid') {
            // Safety net for payment-first / webhook paths that skip completeDeferredCapture.
            app(GiftCardService::class)->commitHold($order);
        }

        if ($order->wasChanged('status')) {
            app(InvoiceDocument::class)->maybeEmail($order, app(ShopMailer::class));
        }

        $payload = WebhookPayload::order($order);

        if ($order->wasChanged('payment_status') && $order->payment_status === 'paid') {
            CommerceTopics::notify('order.paid', $payload);
        }
        if ($order->wasChanged('payment_status') && in_array($order->payment_status, ['paid', 'failed', 'refunded'], true)) {
            wento_action('order.status', 'after', [
                'id' => (int) $order->id,
                'status' => (string) $order->status,
                'payment_status' => (string) $order->payment_status,
            ]);
        }
        if ($refundedByStatus || $refundedByPayment) {
            CommerceTopics::notify('order.refunded', $payload);
        }
        if ($order->wasChanged('status') && $order->status === 'cancelled') {
            CommerceTopics::notify('order.cancelled', $payload);
        }

        if ($order->wasChanged('payment_status') && $order->payment_status === 'paid') {
            AdminInbox::paymentReceived($order);
        }
        if ($order->wasChanged('payment_status') && $order->payment_status === 'failed') {
            AdminInbox::paymentFailed($order);
        }
        if (
            $order->wasChanged('status')
            && $order->status === 'cancelled'
            && ! ($order->wasChanged('payment_status') && $order->payment_status === 'failed')
        ) {
            AdminInbox::orderCancelled($order);
        }

        if ($order->wasChanged(['status', 'payment_status', 'grand_total', 'email'])) {
            CommerceTopics::notify('order.updated', array_merge($payload, [
                'previous' => [
                    'status' => $order->getOriginal('status'),
                    'payment_status' => $order->getOriginal('payment_status'),
                ],
            ]));
        }
    }
}
