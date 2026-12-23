<?php

namespace Modules\Weblytic\Wtsstripe\Support;

use App\Domain\Order\Models\Order;
use App\Domain\Payment\PaymentOrderSettlement;
use App\Domain\Plugin\PluginManifest;

class StripeOrderSync
{
    /**
     * @param  array<string, mixed>  $gatewayMeta
     */
    public static function markPaid(Order $order, array $gatewayMeta, string $comment, string $status = 'processing', ?PluginManifest $manifest = null): void
    {
        if ($order->payment_status === 'paid') {
            return;
        }

        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $details['gateway'] = array_merge((array) ($details['gateway'] ?? []), $gatewayMeta + ['driver' => 'stripe']);
        unset($details['gateway']['client_secret'], $details['gateway']['publishable_key']);
        $order->update(['payment_details' => $details]);

        PaymentOrderSettlement::markPaid($order->fresh(), $gatewayMeta);

        $order->refresh();
        $normalized = StripeSettings::normalizeOrderStatus($status, 'processing');
        if ($order->status !== $normalized) {
            $order->update(['status' => $normalized]);
        }

        $order->statusHistories()->create([
            'status' => $order->fresh()->status,
            'comment' => $comment,
        ]);
    }

    public static function markFailed(Order $order, string $comment, string $status = 'cancelled', ?PluginManifest $manifest = null): void
    {
        if (in_array($order->payment_status, ['paid', 'failed', 'refunded', 'partially_refunded'], true)) {
            return;
        }

        // payment_status is not mass assignable on Order; update() would drop it silently.
        $order->forceFill([
            'payment_status' => 'failed',
            'status' => StripeSettings::normalizeOrderStatus($status, 'cancelled'),
        ])->save();
        $order->statusHistories()->create([
            'status' => $order->fresh()->status,
            'comment' => $comment,
        ]);
    }

    /**
     * True when Stripe charged exactly this order's total, in the order's currency. $minor and $currency are the
     * values Stripe reports (amount_received / amount_total and currency), never the shop's own copy.
     */
    public static function chargedOrderTotal(Order $order, mixed $minor, mixed $currency): bool
    {
        $orderCurrency = strtolower((string) ($order->currency_code ?: ''));
        if (! is_numeric($minor) || ! is_string($currency) || $orderCurrency === '' || strtolower($currency) !== $orderCurrency) {
            return false;
        }

        return (int) $minor === StripeSettings::amountInMinorUnits((float) $order->grand_total, $orderCurrency);
    }

    /**
     * Stripe reported a failed payment for an order the shop already holds as paid. Never left silent: the order is
     * flagged for review in its history and payment details, and its payment status becomes failed when Stripe
     * confirms the payment intent did not succeed.
     */
    public static function flagFailureOnPaidOrder(Order $order, string $comment, bool $confirmedUnpaid): void
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $details['gateway']['payment_review'] = $confirmedUnpaid ? 'failed_after_paid' : 'failure_reported_after_paid';
        $update = ['payment_details' => $details];
        if ($confirmedUnpaid) {
            $update['payment_status'] = 'failed';
        }
        $order->forceFill($update)->save();
        $order->statusHistories()->create([
            'status' => $order->fresh()->status,
            'comment' => $comment.($confirmedUnpaid
                ? ' Stripe confirms the payment did not succeed: do not ship this order.'
                : ' Check this payment in the Stripe dashboard before shipping.'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, string>
     */
    public static function cardMetaFromCharge(array $charge): array
    {
        $card = is_array($charge['payment_method_details']['card'] ?? null)
            ? $charge['payment_method_details']['card']
            : [];

        return [
            'card_brand' => (string) ($card['brand'] ?? ''),
            'card_last4' => (string) ($card['last4'] ?? ''),
        ];
    }

    /**
     * Merge keys into payment_details.gateway (never the client secret or publishable key).
     *
     * @param  array<string, mixed>  $values
     */
    public static function mergeGateway(Order $order, array $values): void
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $details['gateway'] = array_merge((array) ($details['gateway'] ?? []), $values);
        unset($details['gateway']['client_secret'], $details['gateway']['publishable_key']);
        $order->forceFill(['payment_details' => $details])->save();
    }

    /**
     * Stripe's fee and the net amount from a balance transaction, in the currency it settled in. Keys match the core
     * order payment panel: gateway.fee, gateway.net, gateway.currency.
     *
     * @return array<string, mixed>
     */
    public static function feeMeta(mixed $balanceTransaction): array
    {
        if (! is_array($balanceTransaction) || ! isset($balanceTransaction['fee'], $balanceTransaction['net'], $balanceTransaction['currency'])) {
            return [];
        }
        $currency = (string) $balanceTransaction['currency'];

        return [
            'fee' => StripeSettings::amountFromMinorUnits((int) $balanceTransaction['fee'], $currency),
            'net' => StripeSettings::amountFromMinorUnits((int) $balanceTransaction['net'], $currency),
            'currency' => strtoupper($currency),
            'balance_transaction' => (string) ($balanceTransaction['id'] ?? ''),
        ];
    }
}
