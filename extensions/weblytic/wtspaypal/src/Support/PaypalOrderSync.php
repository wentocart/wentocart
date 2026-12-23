<?php

namespace Modules\Weblytic\Wtspaypal\Support;

use App\Domain\Order\Models\Order;

class PaypalOrderSync
{
    public static function orderFromCaptureId(string $captureId): ?Order
    {
        $captureId = trim($captureId);
        if ($captureId === '') {
            return null;
        }

        return Order::query()
            ->where('payment_details->gateway->driver', PaypalSettings::DRIVER)
            ->where('payment_details->gateway->capture_id', $captureId)
            ->orderByDesc('id')
            ->first();
    }

    public static function orderFromPaypalOrderId(string $paypalOrderId): ?Order
    {
        $paypalOrderId = trim($paypalOrderId);
        if ($paypalOrderId === '') {
            return null;
        }

        return Order::query()
            ->where('payment_details->gateway->driver', PaypalSettings::DRIVER)
            ->where('payment_details->gateway->paypal_order_id', $paypalOrderId)
            ->orderByDesc('id')
            ->first();
    }

    public static function orderFromAuthorizationId(string $authorizationId): ?Order
    {
        $authorizationId = trim($authorizationId);
        if ($authorizationId === '') {
            return null;
        }

        return Order::query()
            ->where('payment_details->gateway->driver', PaypalSettings::DRIVER)
            ->where('payment_details->gateway->authorization_id', $authorizationId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $gatewayPatch
     */
    public static function mergeGateway(Order $order, array $gatewayPatch): void
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $gateway = is_array($details['gateway'] ?? null) ? $details['gateway'] : [];
        $details['gateway'] = array_merge($gateway, $gatewayPatch, [
            'driver' => PaypalSettings::DRIVER,
        ]);
        $order->update(['payment_details' => $details]);
    }

    /**
     * Gateway meta merged with trusted order columns (payment_status, amount_paid...) in one save.
     *
     * @param  array<string, mixed>  $gatewayPatch
     * @param  array<string, mixed>  $columns
     */
    public static function writeTrusted(Order $order, array $gatewayPatch, array $columns = []): void
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $gateway = is_array($details['gateway'] ?? null) ? $details['gateway'] : [];
        $details['gateway'] = array_merge($gateway, $gatewayPatch, ['driver' => PaypalSettings::DRIVER]);
        $order->updateTrusted(array_merge($columns, ['payment_details' => $details]));
    }

    public static function note(Order $order, string $comment): void
    {
        try {
            $order->statusHistories()->create([
                'status' => (string) $order->fresh()?->status ?: (string) $order->status,
                'comment' => mb_substr($comment, 0, 1000),
            ]);
        } catch (\Throwable) {
            // A missing note must never break payment handling.
        }
    }

    /**
     * A refund (or reversal) PayPal reports by webhook. Refunds this shop made itself are already listed in
     * gateway.refund_ids and are skipped, so nothing is counted twice.
     *
     * @param  array<string, mixed>  $refund  PayPal refund resource
     * @return array{recorded: bool, order?: Order, amount?: float, message: string}
     */
    public static function recordExternalRefund(Order $order, array $refund, bool $reversal): array
    {
        $orderId = (int) $order->id;
        // Locked so a webhook and an admin refund on the same order are serialised (no double counting).
        $result = Order::query()->getConnection()->transaction(function () use ($orderId, $refund, $reversal) {
            $locked = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }
            $refundId = trim((string) ($refund['id'] ?? ''));
            $status = strtoupper((string) ($refund['status'] ?? 'COMPLETED'));
            if ($refundId === '') {
                return ['recorded' => false, 'message' => 'Refund id missing'];
            }
            if (! in_array($status, ['COMPLETED', ''], true)) {
                return ['recorded' => false, 'message' => 'Refund not completed ('.$status.')'];
            }
            $gateway = is_array(data_get($locked->payment_details, 'gateway')) ? data_get($locked->payment_details, 'gateway') : [];
            $known = array_map('strval', (array) ($gateway['refund_ids'] ?? []));
            if (in_array($refundId, $known, true) || (string) ($gateway['last_refund_id'] ?? '') === $refundId) {
                return ['recorded' => false, 'order' => $locked, 'message' => 'Refund already recorded'];
            }

            $amount = round((float) data_get($refund, 'amount.value', 0), 2);
            $currency = strtoupper((string) data_get($refund, 'amount.currency_code', ''));
            $orderCurrency = strtoupper((string) ($gateway['currency'] ?? $locked->currency_code ?? ''));
            if ($amount <= 0 || ($currency !== '' && $orderCurrency !== '' && $currency !== $orderCurrency)) {
                return ['recorded' => false, 'order' => $locked, 'message' => 'Refund amount/currency not usable'];
            }

            $grand = round((float) $locked->grand_total, 2);
            $gatewayTotal = round((float) ($gateway['amount'] ?? 0), 2) ?: $grand;
            $refunded = round((float) ($gateway['refunded_amount'] ?? 0) + $amount, 2);
            $fromBreakdown = round((float) data_get($refund, 'seller_payable_breakdown.total_refunded_amount.value', 0), 2);
            if ($fromBreakdown > $refunded) {
                $refunded = $fromBreakdown;
            }
            $refunded = min($refunded, $gatewayTotal);

            $known[] = $refundId;
            $patch = [
                'refunded_amount' => $refunded,
                'refund_ids' => array_values(array_unique($known)),
                'last_refund_id' => $refundId,
            ];
            if ($reversal) {
                $patch['reversed'] = true;
            }
            if ($refunded + 0.009 >= $gatewayTotal) {
                $patch['trans_status'] = $reversal ? 'reversed' : 'refunded';
            }

            $columns = [];
            if (in_array((string) $locked->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
                $coreRefunded = round(min($grand, max((float) $locked->refunded_total, $refunded)), 2);
                $columns['refunded_total'] = $coreRefunded;
                $columns['payment_status'] = $coreRefunded + 0.009 >= $grand ? 'refunded' : 'partially_refunded';
            }
            self::writeTrusted($locked, $patch, $columns);
            self::note(
                $locked,
                $reversal
                    ? 'PayPal reversed '.number_format($amount, 2, '.', '').' '.$orderCurrency.' (chargeback or PayPal reversal, ref '.$refundId.').'
                    : 'PayPal refund of '.number_format($amount, 2, '.', '').' '.$orderCurrency.' made in the PayPal account was recorded (ref '.$refundId.').'
            );

            return ['recorded' => true, 'order' => $locked, 'amount' => $amount, 'message' => 'Refund recorded'];
        });

        return is_array($result) ? $result : ['recorded' => false, 'message' => 'Order not found'];
    }

    /**
     * A capture that completed later (PENDING capture of an authorization or a renewal) — mark the shop order paid.
     *
     * @param  array<string, mixed>  $capture
     */
    public static function markPaidFromCapture(Order $order, array $capture): bool
    {
        $orderId = (int) $order->id;
        $result = Order::query()->getConnection()->transaction(function () use ($orderId, $capture) {
            $locked = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }
            if (in_array((string) $locked->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
                return false;
            }
            if (strtoupper((string) ($capture['status'] ?? '')) !== 'COMPLETED') {
                return false;
            }
            $amount = round((float) data_get($capture, 'amount.value', 0), 2);
            $currency = strtoupper((string) data_get($capture, 'amount.currency_code', ''));
            $expected = round((float) $locked->grand_total, 2);
            if (abs($amount - $expected) > 0.009 || ($currency !== '' && $currency !== strtoupper((string) $locked->currency_code))) {
                return false;
            }
            self::writeTrusted($locked, array_filter(array_merge([
                'capture_id' => (string) ($capture['id'] ?? ''),
                'trans_status' => 'captured',
                'captured' => true,
                'authorization_status' => data_get($locked->payment_details, 'gateway.authorization_id') ? 'captured' : null,
                'amount' => $amount,
                'currency' => $currency,
            ], self::feeMeta($capture)), static fn ($v) => $v !== null), [
                'payment_status' => 'paid',
                'amount_paid' => $locked->grand_total,
                'amount_due' => 0,
            ]);
            self::note($locked, 'PayPal completed the payment (capture '.(string) ($capture['id'] ?? '').').');

            return true;
        });

        return $result === true;
    }

    /**
     * Fee / net keys read by the admin order payment panel (gateway.fee, gateway.net).
     *
     * @param  array<string, mixed>  $capture
     * @return array<string, mixed>
     */
    public static function feeMeta(array $capture): array
    {
        $breakdown = PaypalApi::feeBreakdown($capture);
        $out = [];
        if (isset($breakdown['paypal_fee'])) {
            $out['fee'] = $breakdown['paypal_fee'];
        }
        if (isset($breakdown['net_amount'])) {
            $out['net'] = $breakdown['net_amount'];
        }

        return $out;
    }
}
