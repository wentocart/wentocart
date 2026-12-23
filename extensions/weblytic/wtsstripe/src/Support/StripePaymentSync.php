<?php

namespace Modules\Weblytic\Wtsstripe\Support;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\PluginManifest;

class StripePaymentSync
{
    /**
     * @return array{ok: bool, message?: string, order_number?: string}
     */
    public static function completeCheckoutSession(
        Order $order,
        string $sessionId,
        StripeApi $api,
        PluginManifest $manifest,
        string $successStatus,
    ): array {
        $sessionId = trim($sessionId);
        if ($sessionId === '' || ! str_starts_with($sessionId, 'cs_')) {
            return ['ok' => false, 'message' => 'Invalid checkout session.'];
        }

        $storedSession = (string) data_get($order->payment_details, 'gateway.session_id', '');
        if ($storedSession !== '' && $storedSession !== $sessionId) {
            StripeLog::error($manifest, 'checkout.return', 'Session ID mismatch', $order, $sessionId);

            return ['ok' => false, 'message' => 'Checkout session does not match this order.'];
        }

        $response = $api->get('checkout/sessions/'.$sessionId);
        $json = is_array($response['json']) ? $response['json'] : [];
        if (($response['status'] ?? 0) === StripeApi::TRANSPORT_STATUS) {
            StripeLog::error($manifest, 'checkout.return', 'Unable to reach Stripe.', $order, $sessionId);

            return ['ok' => false, 'message' => 'Could not reach Stripe.', 'transport' => true];
        }
        if (($response['status'] ?? 0) >= 400) {
            StripeLog::error($manifest, 'checkout.return', StripeApi::parseError($response, 'Could not retrieve checkout session.'), $order, $sessionId);

            return ['ok' => false, 'message' => 'Could not verify checkout session.'];
        }

        $reference = (string) ($json['client_reference_id'] ?? $json['metadata']['order_number'] ?? '');
        if ($reference !== '' && $reference !== $order->number) {
            StripeLog::error($manifest, 'checkout.return', 'Order reference mismatch', $order, $sessionId);

            return ['ok' => false, 'message' => 'Checkout session belongs to another order.'];
        }

        // Bound to this order: the session was stored on it, or Stripe carries its number.
        if ($storedSession !== $sessionId && $reference !== $order->number) {
            StripeLog::error($manifest, 'checkout.return', 'Session not bound to this order', $order, $sessionId);

            return ['ok' => false, 'message' => 'Checkout session does not match this order.'];
        }

        $paymentStatus = (string) ($json['payment_status'] ?? '');
        $sessionStatus = (string) ($json['status'] ?? '');

        if ($sessionStatus === 'expired') {
            return ['ok' => false, 'message' => 'Checkout session expired.'];
        }

        if ($sessionStatus === 'open' || $paymentStatus === 'unpaid') {
            return ['ok' => false, 'message' => 'Payment was not completed.'];
        }

        if (! in_array($paymentStatus, ['paid', 'no_payment_required'], true)) {
            return ['ok' => false, 'message' => 'Payment was not completed.'];
        }

        if (! StripeOrderSync::chargedOrderTotal($order, $json['amount_total'] ?? null, $json['currency'] ?? null)) {
            StripeLog::error($manifest, 'checkout.return', 'Amount or currency mismatch', $order, $sessionId);

            return ['ok' => false, 'message' => 'Payment amount does not match the order total.'];
        }

        $intentId = (string) ($json['payment_intent'] ?? '');
        $meta = [
            'session_id' => $json['id'] ?? $sessionId,
            'payment_intent' => $intentId !== '' ? $intentId : null,
            'trans_status' => 'captured',
            'form_type' => StripeSettings::FORM_REDIRECT,
        ];

        StripeOrderSync::markPaid($order, array_filter($meta), 'Stripe Checkout completed', $successStatus, $manifest);

        return ['ok' => true, 'order_number' => $order->number];
    }

    /**
     * @return array{ok: bool, message?: string, order_number?: string}
     */
    public static function completePaymentIntent(
        Order $order,
        string $intentId,
        StripeApi $api,
        PluginManifest $manifest,
        string $successStatus,
    ): array {
        $intentId = trim($intentId);
        if ($intentId === '' || ! str_starts_with($intentId, 'pi_')) {
            return ['ok' => false, 'message' => 'Invalid payment reference.'];
        }

        $storedIntent = (string) data_get($order->payment_details, 'gateway.payment_intent', '');
        if ($storedIntent !== '' && $storedIntent !== $intentId) {
            StripeLog::error($manifest, 'payment.complete', 'Payment intent mismatch', $order, $intentId);

            return ['ok' => false, 'message' => 'Invalid payment reference.'];
        }

        $response = $api->get('payment_intents/'.$intentId);
        $json = is_array($response['json']) ? $response['json'] : [];
        if (($response['status'] ?? 0) === StripeApi::TRANSPORT_STATUS) {
            StripeLog::error($manifest, 'payment.complete', 'Unable to reach Stripe.', $order, $intentId);

            return ['ok' => false, 'message' => 'Could not reach Stripe.', 'transport' => true];
        }
        if (($response['status'] ?? 0) >= 400) {
            StripeLog::error($manifest, 'payment.complete', StripeApi::parseError($response, 'Could not retrieve payment intent.'), $order, $intentId);

            return ['ok' => false, 'message' => 'Could not verify payment.'];
        }

        $metadataNumber = (string) ($json['metadata']['order_number'] ?? '');
        if ($metadataNumber !== '' && $metadataNumber !== $order->number) {
            StripeLog::error($manifest, 'payment.complete', 'Metadata order mismatch', $order, $intentId);

            return ['ok' => false, 'message' => 'Payment does not belong to this order.'];
        }

        if ($storedIntent !== $intentId && $metadataNumber !== $order->number) {
            StripeLog::error($manifest, 'payment.complete', 'Payment intent not bound to this order', $order, $intentId);

            return ['ok' => false, 'message' => 'Payment does not belong to this order.'];
        }

        // Only a payment that has arrived counts; "processing" bank debits wait for the webhook.
        $status = (string) ($json['status'] ?? '');
        if ($status !== 'succeeded') {
            return ['ok' => false, 'message' => 'Payment was not completed.'];
        }

        if (! StripeOrderSync::chargedOrderTotal($order, $json['amount_received'] ?? null, $json['currency'] ?? null)) {
            StripeLog::error($manifest, 'payment.complete', 'Amount or currency mismatch', $order, $intentId);

            return ['ok' => false, 'message' => 'Payment amount does not match the order total.'];
        }

        $meta = [
            'payment_intent' => $intentId,
            'capture_method' => $json['capture_method'] ?? 'automatic',
            'trans_status' => 'captured',
            'captured' => true,
        ];
        if (! empty($json['metadata']['subscription_renewal'])) {
            // Paid by the customer after the bank asked them to confirm: a billing retry must not charge this period again.
            $meta['subscription_renewal'] = true;
            $meta['settled_after_action'] = true;
        }

        StripeOrderSync::markPaid($order, $meta, 'Stripe payment completed', $successStatus, $manifest);

        return ['ok' => true, 'order_number' => $order->number];
    }

    public static function orderFromIntentId(string $intentId): ?Order
    {
        if ($intentId === '') {
            return null;
        }

        return Order::query()
            ->withoutGlobalScope('shop')
            ->where('payment_details->gateway->payment_intent', $intentId)
            ->first();
    }

    public static function orderFromMetadata(array $object): ?Order
    {
        $number = (string) ($object['metadata']['order_number'] ?? '');
        if ($number === '' && isset($object['client_reference_id'])) {
            $number = (string) $object['client_reference_id'];
        }

        return $number !== '' ? Order::query()->withoutGlobalScope('shop')->where('number', $number)->first() : null;
    }
}
