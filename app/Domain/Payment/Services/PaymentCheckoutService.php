<?php

namespace App\Domain\Payment\Services;

use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Checkout\Services\CheckoutService;
use App\Domain\Checkout\Services\CheckoutSnapshotBuilder;
use App\Domain\Customer\Models\Customer;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\CheckoutLifecycle;
use App\Domain\Payment\Contracts\PreparesCheckoutPayment;
use App\Domain\Payment\Contracts\VerifiesCheckoutPayment;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentCheckoutResult;
use App\Domain\Payment\PaymentCheckoutStatus;
use App\Domain\Payment\PaymentGatewayRegistry;
use App\Domain\Payment\PaymentVerificationResult;
use App\Domain\Store\StoreContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentCheckoutService
{
    public function __construct(
        protected CheckoutSnapshotBuilder $snapshots,
        protected CheckoutService $checkout,
        protected PaymentGatewayRegistry $gateways,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     checkout_lifecycle: string,
     *     order?: Order,
     *     payment: array<string, mixed>,
     *     seller_orders?: list<array<string, mixed>>,
     *     session_token?: string,
     * }
     */
    public function settle(Cart $cart, array $payload, ?Customer $customer = null): array
    {
        return $this->committed(function () use ($cart, $payload, $customer) {
            $snapshot = $this->snapshots->build($cart, $payload, $customer);
            $gateway = $this->gateways->get($snapshot->paymentDriver());

            if (! $gateway instanceof PreparesCheckoutPayment || ! $gateway instanceof VerifiesCheckoutPayment) {
                throw ValidationException::withMessages([
                    'payment' => 'This payment method does not support payment-first checkout.',
                ]);
            }

            $paymentProof = is_array($payload['payment_proof'] ?? null) ? $payload['payment_proof'] : [];
            $sessionToken = trim((string) ($payload['session_token'] ?? ''));
            // Only a fresh "start payment" call may re-bind a session to a changed cart;
            // a payment proof is always checked against the cart it was started for.
            $session = $this->resolveSession($snapshot, $sessionToken, $paymentProof === []);

            if ($session?->isFulfilled()) {
                return $this->fulfilledResponse($session);
            }

            if ($paymentProof !== []) {
                return $this->verifyAndFulfill($snapshot, $session, $paymentProof, $gateway);
            }

            return $this->preparePayment($snapshot, $session, $gateway);
        });
    }

    /**
     * @param  array<string, mixed>  $paymentProof
     * @return array<string, mixed>
     */
    public function finalize(string $sessionToken, array $paymentProof): array
    {
        // Security (R7): the session is locked and its status re-read inside the same
        // transaction that creates the order, so two concurrent finalize calls for one
        // payment are serialised and the second one only replays the first order.
        // Locks are taken cart first, then session (same order as settle()).
        return $this->committed(function () use ($sessionToken, $paymentProof) {
            $cartId = PaymentCheckout::query()->where('token', $sessionToken)->value('cart_id');
            if ($cartId !== null) {
                Cart::query()->whereKey($cartId)->lockForUpdate()->first();
            }

            $session = PaymentCheckout::query()
                ->where('token', $sessionToken)
                ->lockForUpdate()
                ->firstOrFail();

            if ($session->isFulfilled()) {
                return $this->fulfilledResponse($session);
            }

            $snapshot = $this->snapshotFromSession($session);
            $gateway = $this->gateways->get($snapshot->paymentDriver());

            if (! $gateway instanceof VerifiesCheckoutPayment) {
                throw ValidationException::withMessages([
                    'payment' => 'This payment session cannot be finalized.',
                ]);
            }

            return $this->verifyAndFulfill($snapshot, $session, $paymentProof, $gateway);
        });
    }

    /**
     * Run $work in a transaction. A failed fulfilment after a verified payment is
     * returned (not thrown) by verifyAndFulfill() so the PaidUnfulfilled state and the
     * provider reference are committed; it is rethrown here, after the commit.
     *
     * @param  callable(): (array<string, mixed>|PaidButUnfulfilled)  $work
     * @return array<string, mixed>
     */
    protected function committed(callable $work): array
    {
        $result = DB::transaction($work);
        if ($result instanceof PaidButUnfulfilled) {
            throw $result->cause;
        }

        return $result;
    }

    /**
     * @param  PreparesCheckoutPayment&VerifiesCheckoutPayment  $gateway
     * @return array<string, mixed>
     */
    protected function preparePayment(
        CheckoutSnapshot $snapshot,
        ?PaymentCheckout $session,
        PreparesCheckoutPayment $gateway,
    ): array {
        $session = $this->ensureSession($snapshot, $session, true);
        $result = $gateway->prepareCheckoutPayment($snapshot, $session);

        $session->update([
            'status' => $result->status->value,
            'provider_reference' => $result->meta['provider_reference'] ?? $session->provider_reference,
            'meta' => array_merge(is_array($session->meta) ? $session->meta : [], $result->meta),
        ]);

        if ($result->status === PaymentCheckoutStatus::Failed) {
            throw ValidationException::withMessages([
                'payment' => $result->message ?: 'Payment could not be started.',
            ]);
        }

        return [
            'checkout_lifecycle' => CheckoutLifecycle::PaymentFirst->value,
            'session_token' => $session->token,
            'payment' => $result->toPaymentResponse(),
            'order' => null,
        ];
    }

    /**
     * @param  PreparesCheckoutPayment&VerifiesCheckoutPayment  $gateway
     * @param  array<string, mixed>  $paymentProof
     * @return array<string, mixed>
     */
    protected function verifyAndFulfill(
        CheckoutSnapshot $snapshot,
        ?PaymentCheckout $session,
        array $paymentProof,
        PreparesCheckoutPayment $gateway,
    ): array|PaidButUnfulfilled {
        $session = $this->ensureSession($snapshot, $session);

        if ($session->checkoutStatus() === PaymentCheckoutStatus::PaidUnfulfilled) {
            return $this->recoverFulfillment($session, $snapshot);
        }

        $verification = $gateway->verifyCheckoutPayment($snapshot, $session, $paymentProof);

        if (! $verification->verified) {
            $session->update([
                'status' => $verification->status->value,
                'payment_proof' => $verification->paymentProof ?: $paymentProof,
                'meta' => array_merge(is_array($session->meta) ? $session->meta : [], $verification->meta),
            ]);

            if ($verification->status === PaymentCheckoutStatus::RequiresAction) {
                return [
                    'checkout_lifecycle' => CheckoutLifecycle::PaymentFirst->value,
                    'session_token' => $session->token,
                    'payment' => PaymentCheckoutResult::requiresAction(
                        $session->token,
                        $verification->meta,
                        $snapshot->paymentContext,
                        $verification->meta,
                    )->toPaymentResponse(),
                    'order' => null,
                ];
            }

            throw ValidationException::withMessages([
                'payment' => $verification->message ?: 'Payment verification failed.',
            ]);
        }

        // Security: the provider must have charged exactly what this cart costs.
        $this->assertVerifiedAmount($verification, $session, $snapshot);

        // Security (R7): one provider payment belongs to one checkout session. Any other
        // session already holding this reference (fulfilled, or paid but not yet
        // fulfilled) owns it; the unique index on provider_reference backs this up when
        // two requests race past this check.
        $reference = trim((string) $verification->providerReference);
        if ($reference === '') {
            throw ValidationException::withMessages([
                'payment' => 'Payment verification failed.',
            ]);
        }
        $consumed = PaymentCheckout::query()
            ->where('provider_reference', $reference)
            ->where('id', '!=', $session->id)
            ->exists();

        if ($consumed) {
            throw $this->paymentAlreadyUsed();
        }

        try {
            $session->update([
                'status' => PaymentCheckoutStatus::Paid->value,
                'provider_reference' => $reference,
                'payment_proof' => $verification->paymentProof,
                'meta' => array_merge(is_array($session->meta) ? $session->meta : [], $verification->meta),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->paymentAlreadyUsed();
        }

        try {
            // Savepoint: a failed fulfilment undoes its own partial writes only.
            $fulfilled = DB::transaction(fn () => $this->checkout->fulfillFromSnapshot($snapshot, $verification));
        } catch (\Throwable $e) {
            // The provider has the money: keep the session (status, reference, proof)
            // so it can be recovered. Returning instead of throwing lets the outer
            // transaction commit this state; committed() rethrows $e afterwards.
            $session->update(['status' => PaymentCheckoutStatus::PaidUnfulfilled->value]);

            return new PaidButUnfulfilled($e);
        }

        $session->update([
            'status' => PaymentCheckoutStatus::Fulfilled->value,
            'order_id' => $fulfilled['order']->id,
        ]);

        session([
            'wento.last_order' => $fulfilled['order']->number,
            'wento.last_order_email' => $fulfilled['order']->email,
            'wento.last_checkout_reference' => $fulfilled['order']->checkout_reference,
        ]);

        return [
            'checkout_lifecycle' => CheckoutLifecycle::PaymentFirst->value,
            'session_token' => $session->token,
            'order' => $fulfilled['order'],
            'payment' => PaymentCaptureResult::paid($verification->meta)->toArray(),
            'seller_orders' => $fulfilled['seller_orders'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function recoverFulfillment(PaymentCheckout $session, CheckoutSnapshot $snapshot): array
    {
        $verification = PaymentVerificationResult::paid(
            (string) $session->provider_reference,
            is_array($session->payment_proof) ? $session->payment_proof : [],
            is_array($session->meta) ? $session->meta : [],
            (float) $session->amount,
            (string) $session->currency_code,
        );

        $fulfilled = $this->checkout->fulfillFromSnapshot($snapshot, $verification);

        $session->update([
            'status' => PaymentCheckoutStatus::Fulfilled->value,
            'order_id' => $fulfilled['order']->id,
        ]);

        session([
            'wento.last_order' => $fulfilled['order']->number,
            'wento.last_order_email' => $fulfilled['order']->email,
            'wento.last_checkout_reference' => $fulfilled['order']->checkout_reference,
        ]);

        return [
            'checkout_lifecycle' => CheckoutLifecycle::PaymentFirst->value,
            'session_token' => $session->token,
            'order' => $fulfilled['order'],
            'payment' => PaymentCaptureResult::paid($verification->meta)->toArray(),
            'seller_orders' => $fulfilled['seller_orders'],
        ];
    }

    protected function paymentAlreadyUsed(): ValidationException
    {
        return ValidationException::withMessages([
            'payment' => 'This payment has already been used for an order.',
        ]);
    }

    protected function ensureSession(CheckoutSnapshot $snapshot, ?PaymentCheckout $session, bool $allowRebind = false): PaymentCheckout
    {
        if ($session) {
            $this->assertSessionMatches($session, $snapshot, $allowRebind);

            return $session;
        }

        if ($snapshot->idempotencyKey) {
            $existing = PaymentCheckout::query()
                ->where('idempotency_key', $snapshot->idempotencyKey)
                ->where('cart_id', $snapshot->cart->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $this->assertSessionMatches($existing, $snapshot, $allowRebind);

                return $existing;
            }
        }

        return PaymentCheckout::query()->create([
            'token' => PaymentCheckout::issueToken(),
            'store_id' => $snapshot->cart->store_id ?: app(StoreContext::class)->requireId(),
            'cart_id' => $snapshot->cart->id,
            'customer_id' => $snapshot->customer?->id,
            'email' => $snapshot->email(),
            'payment_method_id' => $snapshot->paymentMethod->id,
            'driver' => $snapshot->paymentDriver(),
            'status' => PaymentCheckoutStatus::RequiresPayment->value,
            'amount' => $snapshot->captureAmount,
            'currency_code' => $snapshot->currencyCode(),
            'idempotency_key' => $snapshot->idempotencyKey,
            'checkout_snapshot' => $this->boundPayload($snapshot),
            'expires_at' => now()->addHours(24),
        ]);
    }

    protected function resolveSession(CheckoutSnapshot $snapshot, string $sessionToken, bool $allowRebind = false): ?PaymentCheckout
    {
        if ($sessionToken !== '') {
            $session = PaymentCheckout::query()->where('token', $sessionToken)->lockForUpdate()->first();
            if ($session) {
                $this->assertSessionMatches($session, $snapshot, $allowRebind);

                return $session;
            }
        }

        if ($snapshot->idempotencyKey) {
            return PaymentCheckout::query()
                ->where('idempotency_key', $snapshot->idempotencyKey)
                ->where('cart_id', $snapshot->cart->id)
                ->lockForUpdate()
                ->first();
        }

        return null;
    }

    protected function assertSessionMatches(PaymentCheckout $session, CheckoutSnapshot $snapshot, bool $allowRebind = false): void
    {
        if ((int) $session->cart_id !== (int) $snapshot->cart->id) {
            throw ValidationException::withMessages([
                'payment' => 'This payment session belongs to another cart.',
            ]);
        }

        if ((int) $session->payment_method_id !== (int) $snapshot->paymentMethod->id) {
            throw ValidationException::withMessages([
                'payment' => 'This payment session uses a different payment method.',
            ]);
        }

        // A fulfilled session only ever replays its own order.
        if ($session->isFulfilled()) {
            return;
        }

        // Security: a session is bound to the cart contents, amount and currency it was
        // created for. If the cart changed, a payment already started for the old cart must
        // never fulfil the new one: only an unpaid session may re-bind (new amount, new
        // gateway preparation); otherwise the shopper has to start checkout again.
        if ($this->bindingMatches($session, $snapshot)) {
            return;
        }

        $rebindable = in_array($session->checkoutStatus(), [
            PaymentCheckoutStatus::RequiresPayment,
            PaymentCheckoutStatus::RequiresAction,
            PaymentCheckoutStatus::Failed,
            PaymentCheckoutStatus::Canceled,
        ], true);
        if (! $allowRebind || ! $rebindable) {
            throw ValidationException::withMessages([
                'payment' => 'Your cart changed after payment was started. Please review your cart and pay again.',
            ]);
        }

        $session->update([
            'amount' => $snapshot->captureAmount,
            'currency_code' => $snapshot->currencyCode(),
            'checkout_snapshot' => $this->boundPayload($snapshot),
        ]);
    }

    protected function bindingMatches(PaymentCheckout $session, CheckoutSnapshot $snapshot): bool
    {
        if (abs((float) $session->amount - (float) $snapshot->captureAmount) > 0.004) {
            return false;
        }
        if (strtoupper((string) $session->currency_code) !== strtoupper($snapshot->currencyCode())) {
            return false;
        }
        $bound = (string) data_get($session->checkout_snapshot, 'binding', '');

        // Sessions created before binding existed fall back to the amount/currency check.
        return $bound === '' || hash_equals($bound, $snapshot->totalsFingerprint());
    }

    /**
     * @return array<string, mixed>
     */
    protected function boundPayload(CheckoutSnapshot $snapshot): array
    {
        return array_merge($snapshot->toSessionPayload(), ['binding' => $snapshot->totalsFingerprint()]);
    }

    protected function assertVerifiedAmount(PaymentVerificationResult $verification, PaymentCheckout $session, CheckoutSnapshot $snapshot): void
    {
        $expected = round((float) $snapshot->captureAmount, 2);
        $currency = strtoupper($snapshot->currencyCode());
        $mismatch = abs((float) $session->amount - $expected) > 0.004
            || strtoupper((string) $session->currency_code) !== $currency;
        // The gateway must report what the provider actually charged.
        if ($expected > 0 && (abs($verification->amount - $expected) > 0.004 || strtoupper($verification->currency) !== $currency)) {
            $mismatch = true;
        }
        if ($mismatch) {
            throw ValidationException::withMessages([
                'payment' => 'The payment amount does not match this order.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function fulfilledResponse(PaymentCheckout $session): array
    {
        $order = Order::query()->findOrFail($session->order_id);

        return [
            'checkout_lifecycle' => CheckoutLifecycle::PaymentFirst->value,
            'session_token' => $session->token,
            'order' => $order->load(['items.product', 'paymentMethod', 'shippingMethod', 'sellerOrders.seller', 'sellerOrders.items']),
            'payment' => PaymentCaptureResult::paid(is_array($session->meta) ? $session->meta : [])->toArray(),
            'seller_orders' => app(CheckoutService::class)->presentSellerOrdersPublic($order),
        ];
    }

    protected function snapshotFromSession(PaymentCheckout $session): CheckoutSnapshot
    {
        $cart = Cart::query()->whereKey($session->cart_id)->lockForUpdate()->firstOrFail();
        $payload = is_array($session->checkout_snapshot) ? $session->checkout_snapshot : [];

        return $this->snapshots->build($cart, array_merge($payload, [
            'payment_method_id' => $session->payment_method_id,
            'payment_context' => data_get($session->meta, 'payment_context', []),
        ]), $session->customer_id ? Customer::query()->find($session->customer_id) : null);
    }
}
