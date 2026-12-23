<?php

namespace Modules\Weblytic\Wtsstripe\Support;

use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\CheckoutLifecycle;
use App\Domain\Payment\Contracts\ChargesSavedMethods;
use App\Domain\Payment\Contracts\HandlesPaymentWebhooks;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Domain\Payment\Contracts\PreparesCheckoutPayment;
use App\Domain\Payment\Contracts\RefundsPayments;
use App\Domain\Payment\Contracts\VerifiesCheckoutPayment;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentCheckoutResult;
use App\Domain\Payment\PaymentCheckoutStatus;
use App\Domain\Payment\PaymentVerificationResult;
use App\Domain\Payment\SavedChargeResult;
use App\Domain\Payment\SavedPaymentMethods;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\PluginHttp;

class StripeGateway implements PaymentGateway, HandlesPaymentWebhooks, RefundsPayments, PreparesCheckoutPayment, VerifiesCheckoutPayment, ChargesSavedMethods
{
    /**
     * Set while a refund that already happened at Stripe (dashboard refund, released authorization) is recorded through
     * core's refund service: refund() must then record it without asking Stripe to refund a second time.
     */
    protected static bool $recordOnlyRefund = false;

    public function __construct(
        protected PluginHttp $http,
        protected string $secretKey,
        protected string $publishableKey = '',
        protected string $webhookSecret = '',
        protected string $formType = StripeSettings::FORM_REDIRECT,
        protected string $shopName = 'Order',
        protected string $shopDescription = '',
        protected string $successStatus = 'processing',
        protected string $failCancelStatus = 'cancelled',
        protected ?PluginManifest $manifest = null,
        protected string $paymentAction = StripeSettings::ACTION_CAPTURE,
        protected bool $saveCards = true,
        protected bool $showSavedCards = true,
        protected string $descriptorSuffix = '',
    ) {}

    public function driver(): string
    {
        return 'stripe';
    }

    public function checkoutLifecycle(): CheckoutLifecycle
    {
        return CheckoutLifecycle::PaymentFirst;
    }

    protected function api(): StripeApi
    {
        return new StripeApi($this->http, $this->secretKey);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Checkout
    // ---------------------------------------------------------------------------------------------------------------

    public function prepareCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session): PaymentCheckoutResult
    {
        if ($this->secretKey === '') {
            return PaymentCheckoutResult::failed('Configure Stripe keys in Extensions → Stripe All-in-One.');
        }

        $api = $this->api();
        $currency = strtolower($snapshot->currencyCode());
        $amount = StripeSettings::amountInMinorUnits($snapshot->captureAmount, $currency);
        if ($amount < 50) {
            return PaymentCheckoutResult::failed('Order total is too small for Stripe.');
        }

        $plan = $this->checkoutPlan($snapshot, $api);
        if ($plan['must_save'] && $plan['customer'] === null) {
            return PaymentCheckoutResult::failed('Stripe could not prepare your card for subscription renewals. Please try again.');
        }

        if ($this->formType === StripeSettings::FORM_REDIRECT) {
            return $this->prepareRedirectCheckout($snapshot, $session, $api, $amount, $currency, $plan);
        }

        return $this->prepareInlineIntent($snapshot, $session, $api, $amount, $currency, $plan);
    }

    /**
     * What this checkout needs from Stripe: a Customer (saved cards / subscriptions), whether the payment method must be
     * kept for renewals, whether the shopper may choose to keep it, and the capture method.
     *
     * @return array{customer: ?string, customer_id: ?int, must_save: bool, offer_save: bool, capture_method: string}
     */
    protected function checkoutPlan(CheckoutSnapshot $snapshot, StripeApi $api): array
    {
        $customerId = SavedPaymentMethods::customerIdFor($snapshot);
        try {
            $mustSave = SavedPaymentMethods::mustSave($snapshot);
        } catch (\Throwable) {
            $mustSave = false;
        }
        $offerSave = ! $mustSave && $customerId !== null && $this->saveCards;
        $wantsCustomer = $customerId !== null && ($mustSave || $offerSave || $this->showSavedCards);

        $customer = null;
        if ($wantsCustomer) {
            $customer = StripeCustomers::ensure($api, $this->secretKey, $customerId, $snapshot->email(), $this->customerName($snapshot->payload));
        }

        // A subscription's first payment is always taken in full: the subscription starts on a paid order.
        $capture = ($this->paymentAction === StripeSettings::ACTION_AUTHORIZE && ! $mustSave) ? 'manual' : 'automatic';

        return [
            'customer' => $customer,
            'customer_id' => $customerId,
            'must_save' => $mustSave,
            'offer_save' => $offerSave && $customer !== null,
            'capture_method' => $capture,
        ];
    }

    /** @param  array<string, mixed>  $payload */
    protected function customerName(array $payload): string
    {
        foreach (['billing_address', 'shipping_address'] as $key) {
            $address = is_array($payload[$key] ?? null) ? $payload[$key] : [];
            $name = trim(((string) ($address['first_name'] ?? '')).' '.((string) ($address['last_name'] ?? '')));
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    public function verifyCheckoutPayment(
        CheckoutSnapshot $snapshot,
        PaymentCheckout $session,
        array $paymentProof,
    ): PaymentVerificationResult {
        if ($this->secretKey === '') {
            return PaymentVerificationResult::failed('Stripe is not configured.');
        }

        $intentId = trim((string) (
            $paymentProof['payment_intent_id']
            ?? $paymentProof['payment_intent']
            ?? $session->provider_reference
            ?? ''
        ));

        if ($intentId === '') {
            return PaymentVerificationResult::failed('Payment reference is missing.');
        }

        $api = $this->api();
        $response = $api->get('payment_intents/'.$intentId, ['expand' => ['latest_charge.balance_transaction', 'payment_method']]);
        $json = StripeApi::json($response);

        if (($response['status'] ?? 0) === StripeApi::TRANSPORT_STATUS) {
            return PaymentVerificationResult::failed('Could not reach Stripe.');
        }

        if (($response['status'] ?? 0) >= 400) {
            return PaymentVerificationResult::failed($api->errorMessage($response, 'Could not verify payment.'));
        }

        $status = (string) ($json['status'] ?? '');
        if ($status === 'requires_action' || $status === 'requires_confirmation') {
            return PaymentVerificationResult::requiresAction(
                'Additional customer action is required.',
                ['payment_intent' => $intentId, 'client_secret' => $json['client_secret'] ?? null],
            );
        }

        if ($status === 'processing') {
            // Bank debits and other delayed methods: the money has not arrived. The payment_intent.succeeded webhook
            // places the order once it has.
            return new PaymentVerificationResult(
                verified: false,
                status: PaymentCheckoutStatus::Processing,
                meta: ['payment_intent' => $intentId],
                message: 'Your payment is still processing. Your order will be placed as soon as Stripe confirms it.',
            );
        }

        // "Authorize only": the bank holds the full amount for us and Stripe reports it as capturable. Anything short of
        // a manual-capture intent holding the whole amount is not a payment.
        $authorized = $status === 'requires_capture' && ($json['capture_method'] ?? '') === 'manual';

        if ($status !== 'succeeded' && ! $authorized) {
            $message = (string) ($json['last_payment_error']['message'] ?? 'Payment was not completed.');

            return PaymentVerificationResult::failed($message);
        }

        // The intent must have been created for this checkout: both bindings are always set when it is prepared.
        $cartId = (string) ($json['metadata']['cart_id'] ?? '');
        if ($cartId === '' || (int) $cartId !== (int) $snapshot->cart->id) {
            return PaymentVerificationResult::failed('Payment does not belong to this cart.');
        }

        $sessionToken = (string) ($json['metadata']['checkout_session'] ?? '');
        $boundToSession = $sessionToken !== '' && hash_equals((string) $session->token, $sessionToken);
        // The on-page form confirms the intent before the checkout session exists. That intent carries a server-made
        // binding to this cart instead (metadata can only be written with the secret key); core still refuses to use
        // one Stripe payment for two checkout sessions.
        $boundInline = $sessionToken === '' && self::inlineBindingMatches($json['metadata']['wts_bind'] ?? null, (int) $snapshot->cart->id);
        if (! $boundToSession && ! $boundInline) {
            return PaymentVerificationResult::failed('Payment session mismatch.');
        }

        $paidCurrency = strtolower((string) ($json['currency'] ?? ''));
        if ($paidCurrency === '' || $paidCurrency !== strtolower($snapshot->currencyCode())) {
            return PaymentVerificationResult::failed('Payment currency does not match the order.');
        }

        $paidMinor = (int) ($authorized ? ($json['amount_capturable'] ?? 0) : ($json['amount_received'] ?? 0));
        $expectedMinor = StripeSettings::amountInMinorUnits($snapshot->captureAmount, $paidCurrency);
        if ($paidMinor !== $expectedMinor) {
            return PaymentVerificationResult::failed('Payment amount does not match the order total.');
        }

        $meta = [
            'driver' => 'stripe',
            'payment_intent' => $intentId,
            'capture_method' => $json['capture_method'] ?? 'automatic',
            'trans_status' => $authorized ? 'authorized' : 'captured',
            'authorization_status' => $authorized ? 'authorized' : null,
            'captured' => ! $authorized,
            'form_type' => $this->formType,
            'livemode' => ! empty($json['livemode']),
        ];
        if ($authorized) {
            $meta['authorized_amount'] = StripeSettings::amountFromMinorUnits($paidMinor, $paidCurrency);
            $meta['preferred_order_status'] = $this->successStatus;
        }

        $charge = $json['latest_charge'] ?? null;
        if (is_string($charge) && $charge !== '') {
            $chargeResponse = $api->get('charges/'.$charge, ['expand' => ['balance_transaction']]);
            $charge = StripeApi::ok($chargeResponse) ? StripeApi::json($chargeResponse) : null;
        }
        if (is_array($charge)) {
            $meta = array_merge($meta, StripeOrderSync::cardMetaFromCharge($charge), StripeOrderSync::feeMeta($charge['balance_transaction'] ?? null));
            if (! empty($charge['id'])) {
                $meta['charge_id'] = (string) $charge['id'];
            }
        }

        $saved = $this->rememberFromIntent($json, SavedPaymentMethods::customerIdFor($snapshot), $api);
        if ($saved !== null) {
            $meta['saved_payment_method'] = $saved->label();
        }

        if ($boundInline) {
            // Best effort: later webhooks for this intent then know their checkout session.
            $api->post('payment_intents/'.$intentId, ['metadata[checkout_session]' => (string) $session->token]);
        }

        // Report what Stripe charged, so core's own amount check compares against the provider's figures.
        // A held (authorize-only) payment is reported as such, so core creates the order as 'authorized'.
        $args = [
            $intentId,
            ['payment_intent_id' => $intentId],
            ['gateway' => array_filter($meta, fn ($v) => $v !== null && $v !== '')],
            StripeSettings::amountFromMinorUnits($paidMinor, $paidCurrency),
            strtoupper($paidCurrency),
        ];

        return $authorized && method_exists(PaymentVerificationResult::class, 'authorized')
            ? PaymentVerificationResult::authorized(...$args)
            : PaymentVerificationResult::paid(...$args);
    }

    /** Binding the on-page intent endpoint writes into the PaymentIntent metadata for a cart. */
    public static function inlineBinding(int $cartId): string
    {
        return substr(hash_hmac('sha256', 'wtsstripe-inline|'.$cartId, (string) config('app.key')), 0, 40);
    }

    public static function inlineBindingMatches(mixed $value, int $cartId): bool
    {
        return is_string($value) && $value !== '' && $cartId > 0 && hash_equals(self::inlineBinding($cartId), $value);
    }

    /**
     * Keep the payment method of a verified payment for the signed-in customer when Stripe attached it to the
     * customer we created for them (subscription, or the shopper ticked "save").
     *
     * @param  array<string, mixed>  $intent
     */
    protected function rememberFromIntent(array $intent, ?int $customerId, StripeApi $api): ?SavedPaymentMethod
    {
        $stripeCustomer = (string) ($intent['customer'] ?? '');
        if (! $customerId || $stripeCustomer === '' || (string) ($intent['metadata']['wento_customer_id'] ?? '') !== (string) $customerId) {
            return null;
        }
        if (empty($intent['setup_future_usage'])) {
            return null;
        }

        $method = $intent['payment_method'] ?? null;
        if (is_string($method) && str_starts_with($method, 'pm_')) {
            $response = $api->get('payment_methods/'.$method);
            $method = StripeApi::ok($response) ? StripeApi::json($response) : null;
        }
        if (! is_array($method) || (string) ($method['customer'] ?? '') !== $stripeCustomer) {
            return null;
        }

        return StripeCustomers::remember($customerId, $stripeCustomer, $method);
    }

    /**
     * @param  array{customer: ?string, customer_id: ?int, must_save: bool, offer_save: bool, capture_method: string}  $plan
     */
    protected function prepareRedirectCheckout(
        CheckoutSnapshot $snapshot,
        PaymentCheckout $session,
        StripeApi $api,
        int $amount,
        string $currency,
        array $plan,
    ): PaymentCheckoutResult {
        $returnUrl = url('/m/weblytic/wtsstripe/return?session_token='.urlencode($session->token));
        $cancel = url(StripeSettings::DEFAULT_CANCEL_PATH);

        $form = [
            'mode' => 'payment',
            'success_url' => $returnUrl.'&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancel,
            'client_reference_id' => $session->token,
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => $currency,
            'line_items[0][price_data][unit_amount]' => $amount,
            'line_items[0][price_data][product_data][name]' => $this->shopName ?: 'Checkout',
            'line_items[0][price_data][product_data][description]' => $this->shopDescription ?: 'Cart #'.$snapshot->cart->id,
            'payment_intent_data[capture_method]' => $plan['capture_method'],
            'metadata[cart_id]' => (string) $snapshot->cart->id,
            'metadata[checkout_session]' => $session->token,
            'payment_intent_data[metadata][cart_id]' => (string) $snapshot->cart->id,
            'payment_intent_data[metadata][checkout_session]' => $session->token,
        ];
        if ($this->descriptorSuffix !== '') {
            $form['payment_intent_data[statement_descriptor_suffix]'] = $this->descriptorSuffix;
        }

        if ($plan['customer'] !== null) {
            // Stripe Checkout takes either a customer or an email, not both; the customer carries the email.
            $form['customer'] = $plan['customer'];
            $form['customer_update[address]'] = 'auto';
            $form['payment_intent_data[metadata][wento_customer_id]'] = (string) $plan['customer_id'];
            if ($plan['must_save']) {
                $form['payment_intent_data[setup_future_usage]'] = 'off_session';
            } elseif ($plan['offer_save']) {
                $form['saved_payment_method_options[payment_method_save]'] = 'enabled';
            }
            if ($this->showSavedCards) {
                $form['saved_payment_method_options[allow_redisplay_filters][0]'] = 'always';
                $form['saved_payment_method_options[allow_redisplay_filters][1]'] = 'limited';
                $form['saved_payment_method_options[allow_redisplay_filters][2]'] = 'unspecified';
            }
        } else {
            $form['customer_email'] = $snapshot->email();
        }

        $response = $api->post('checkout/sessions', $form);

        $json = StripeApi::json($response);
        if (($response['status'] ?? 0) >= 400 || empty($json['url'])) {
            $this->logError('checkout.session', StripeApi::parseError($response, 'Could not start Stripe Checkout.'));

            return PaymentCheckoutResult::failed($api->errorMessage($response, 'Could not start Stripe Checkout.'));
        }

        return PaymentCheckoutResult::redirect(
            $session->token,
            (string) $json['url'],
            [
                'provider_reference' => (string) ($json['id'] ?? ''),
                'session_id' => $json['id'] ?? null,
            ],
        );
    }

    /**
     * @param  array{customer: ?string, customer_id: ?int, must_save: bool, offer_save: bool, capture_method: string}  $plan
     */
    protected function prepareInlineIntent(
        CheckoutSnapshot $snapshot,
        PaymentCheckout $session,
        StripeApi $api,
        int $amount,
        string $currency,
        array $plan,
    ): PaymentCheckoutResult {
        $existingIntent = trim((string) ($snapshot->paymentContext['payment_intent_id'] ?? $session->provider_reference ?? ''));

        $form = [
            'amount' => $amount,
            'currency' => $currency,
            'capture_method' => $plan['capture_method'],
            'metadata[cart_id]' => (string) $snapshot->cart->id,
            'metadata[checkout_session]' => $session->token,
            'receipt_email' => $snapshot->email(),
        ];
        if ($this->descriptorSuffix !== '') {
            $form['statement_descriptor_suffix'] = $this->descriptorSuffix;
        }
        if ($plan['customer'] !== null) {
            $form['customer'] = $plan['customer'];
            $form['metadata[wento_customer_id]'] = (string) $plan['customer_id'];
            if ($plan['must_save']) {
                $form['setup_future_usage'] = 'off_session';
            }
        }

        if ($this->formType === StripeSettings::FORM_PAYMENT) {
            $form['automatic_payment_methods[enabled]'] = 'true';
        } else {
            $form['payment_method_types[0]'] = 'card';
        }

        $ship = is_array($snapshot->payload['shipping_address'] ?? null) ? $snapshot->payload['shipping_address'] : [];
        if (($ship['line1'] ?? '') !== '') {
            $form['shipping[name]'] = trim(($ship['first_name'] ?? '').' '.($ship['last_name'] ?? ''));
            $form['shipping[address][line1]'] = (string) ($ship['line1'] ?? '');
            $form['shipping[address][city]'] = (string) ($ship['city'] ?? '');
            $form['shipping[address][postal_code]'] = (string) ($ship['postal_code'] ?? '');
            $form['shipping[address][country]'] = (string) ($ship['country_code'] ?? '');
        }

        if ($existingIntent !== '') {
            $response = $api->post('payment_intents/'.$existingIntent, $form);
        } else {
            $response = $api->post('payment_intents', $form);
        }

        $json = StripeApi::json($response);
        if (($response['status'] ?? 0) >= 400 || empty($json['client_secret'])) {
            return PaymentCheckoutResult::failed($api->errorMessage($response, 'Could not prepare Stripe payment.'));
        }

        $extension = $this->manifest?->id() ?? 'weblytic/wtsstripe';

        return PaymentCheckoutResult::requiresAction(
            $session->token,
            [
                'client_action' => 'inline_confirm',
                'extension' => $extension,
                'payment_intent' => $json['id'] ?? null,
                'client_secret' => $json['client_secret'] ?? null,
            ],
            $snapshot->paymentContext,
            [
                'provider_reference' => (string) ($json['id'] ?? ''),
                'payment_intent' => $json['id'] ?? null,
            ],
        );
    }

    public function capture(Order $order, array $payload = []): PaymentCaptureResult
    {
        if ($this->secretKey === '') {
            return \App\Domain\Payment\PaymentSettings::sandboxCapture(
                'stripe',
                $order,
                'Configure Stripe keys in Extensions → Stripe All-in-One.',
            );
        }

        return PaymentCaptureResult::failed('Stripe uses payment-first checkout. Payment must be verified before order creation.');
    }

    public function supportsTransactionalCapture(): bool
    {
        return false;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Saved payment methods (subscription renewals)
    // ---------------------------------------------------------------------------------------------------------------

    public function storedReferenceIsUsable(?string $reference): bool
    {
        $reference = trim((string) $reference);

        return strlen($reference) > 3 && str_starts_with($reference, 'pm_');
    }

    public function chargeStored(Order $order, string $reference, array $payload = []): SavedChargeResult
    {
        if ($this->secretKey === '') {
            return SavedChargeResult::failed('Stripe is not configured.');
        }
        if (! $this->storedReferenceIsUsable($reference)) {
            return SavedChargeResult::failed('The saved payment method is not a Stripe payment method.');
        }

        $currency = strtolower((string) ($order->currency_code ?: ''));
        if ($currency === '') {
            return SavedChargeResult::failed('The renewal order has no currency.');
        }
        $amount = StripeSettings::amountInMinorUnits((float) $order->grand_total, $currency);
        if ($amount <= 0) {
            return SavedChargeResult::failed('Order total must be greater than zero.');
        }

        $covered = $this->periodAlreadyPaid($order);
        if ($covered !== null) {
            return $covered;
        }

        $customerRef = trim((string) ($payload['customer_ref'] ?? ''));
        if ($customerRef === '') {
            $customerRef = (string) SavedPaymentMethod::query()
                ->where('driver', 'stripe')
                ->where('reference', $reference)
                ->value('gateway_customer_ref');
        }

        $form = [
            'amount' => $amount,
            'currency' => $currency,
            'payment_method' => $reference,
            'confirm' => 'true',
            'off_session' => 'true',
            'capture_method' => 'automatic',
            'description' => 'Subscription renewal '.$order->number,
            'metadata[order_number]' => (string) $order->number,
            'metadata[subscription_renewal]' => '1',
            'return_url' => $this->authenticationUrl($order),
            'expand[0]' => 'latest_charge.balance_transaction',
        ];
        if ($customerRef !== '') {
            $form['customer'] = $customerRef;
        }
        if ($order->customer_id) {
            $form['metadata[wento_customer_id]'] = (string) $order->customer_id;
        }
        if ($this->descriptorSuffix !== '') {
            $form['statement_descriptor_suffix'] = $this->descriptorSuffix;
        }

        // The charger's key is stable per subscription, period and attempt: a retried cron run replays Stripe's first
        // answer instead of charging again.
        $key = trim((string) ($payload['idempotency_key'] ?? ''));
        $key = 'wtsstripe-renewal-'.($key !== '' ? $key : $order->number.'-'.$amount.$currency);

        $api = $this->api();
        $response = $api->postIdempotent('payment_intents', $form, $key);
        $status = (int) ($response['status'] ?? 0);
        $json = StripeApi::json($response);

        if ($status === StripeApi::TRANSPORT_STATUS) {
            $this->logError('renewal.charge', 'Unable to reach Stripe.', $order);

            return SavedChargeResult::failed('Could not reach Stripe. The renewal will be retried.');
        }

        // A decline comes back as an error that still carries the PaymentIntent.
        $intent = $status < 400 ? $json : (is_array($json['error']['payment_intent'] ?? null) ? $json['error']['payment_intent'] : []);
        $intentId = (string) ($intent['id'] ?? '');
        $intentStatus = (string) ($intent['status'] ?? '');
        $meta = array_filter(['payment_intent' => $intentId, 'driver' => 'stripe']);

        $gateway = [
            'driver' => 'stripe',
            'subscription_renewal' => true,
            'payment_method' => $reference,
        ];
        if ($intentId !== '') {
            $gateway['payment_intent'] = $intentId;
        }

        if ($status < 400 && $intentStatus === 'succeeded') {
            if (! StripeOrderSync::chargedOrderTotal($order, $intent['amount_received'] ?? null, $intent['currency'] ?? null)) {
                StripeOrderSync::mergeGateway($order, $gateway + ['trans_status' => 'amount_mismatch']);
                $this->logError('renewal.charge', 'Charged amount does not match the renewal order.', $order, $intentId);

                return SavedChargeResult::failed('Stripe charged an amount that does not match the renewal order.', $meta);
            }
            $charge = is_array($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : [];
            $gateway = array_merge(
                $gateway,
                ['trans_status' => 'captured', 'captured' => true, 'capture_method' => 'automatic'],
                $charge !== [] ? StripeOrderSync::cardMetaFromCharge($charge) : [],
                $charge !== [] ? StripeOrderSync::feeMeta($charge['balance_transaction'] ?? null) : [],
                ! empty($charge['id']) ? ['charge_id' => (string) $charge['id']] : [],
            );
            StripeOrderSync::mergeGateway($order, array_filter($gateway, fn ($v) => $v !== ''));

            return SavedChargeResult::paid($meta + array_filter([
                'charge_id' => $gateway['charge_id'] ?? null,
                'card_brand' => $gateway['card_brand'] ?? null,
                'card_last4' => $gateway['card_last4'] ?? null,
            ]));
        }

        $errorCode = (string) ($json['error']['code'] ?? '');
        $needsCustomer = in_array($intentStatus, ['requires_action', 'requires_confirmation'], true)
            || $errorCode === 'authentication_required';
        if ($needsCustomer && $intentId !== '') {
            StripeOrderSync::mergeGateway($order, $gateway + ['trans_status' => 'requires_action']);
            $order->statusHistories()->create([
                'status' => $order->status,
                'comment' => 'The bank asked the customer to confirm this renewal payment (3-D Secure). They were sent a link to finish it.',
            ]);

            return SavedChargeResult::requiresAction($this->authenticationUrl($order), $meta);
        }

        if ($status < 400 && $intentStatus === 'processing') {
            StripeOrderSync::mergeGateway($order, $gateway + ['trans_status' => 'processing']);

            return SavedChargeResult::failed('The payment is processing at the bank. This renewal order is marked paid when Stripe confirms it.', $meta);
        }

        $message = (string) ($json['error']['message'] ?? $intent['last_payment_error']['message'] ?? 'The saved payment method was declined.');
        StripeOrderSync::mergeGateway($order, $gateway + ['trans_status' => 'failed', 'decline_code' => (string) ($json['error']['decline_code'] ?? $errorCode)]);
        $this->logError('renewal.charge', $message, $order, $intentId !== '' ? $intentId : null);

        return SavedChargeResult::failed($message, $meta);
    }

    /** Page where the customer confirms an off-session payment the bank wants authenticated. */
    public function authenticationUrl(Order $order): string
    {
        return url('/m/weblytic/wtsstripe/authenticate?order='.rawurlencode((string) $order->number).'&t='.self::authenticationToken((string) $order->number));
    }

    public static function authenticationToken(string $orderNumber): string
    {
        return substr(hash_hmac('sha256', 'wtsstripe-authenticate|'.$orderNumber, (string) config('app.key')), 0, 32);
    }

    /**
     * Guard against charging one period twice. When a renewal needed the customer (3-D Secure, slow bank debit) and was
     * paid afterwards, the subscription may still be retried by the billing engine with a fresh renewal order. That
     * retry is settled by the earlier payment instead of a second charge.
     */
    protected function periodAlreadyPaid(Order $order): ?SavedChargeResult
    {
        if (! $order->customer_id) {
            return null;
        }
        try {
            $planIds = $order->items()->whereNotNull('subscription_plan_id')->pluck('subscription_plan_id')->all();
            if ($planIds === []) {
                return null;
            }
            $prior = Order::query()
                ->where('customer_id', $order->customer_id)
                ->where('id', '<', $order->id)
                ->where('payment_method_id', $order->payment_method_id)
                ->where('payment_status', 'paid')
                ->where('created_at', '>=', now()->subDays(40))
                ->whereHas('items', fn ($q) => $q->whereIn('subscription_plan_id', $planIds))
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->first(fn (Order $o) => data_get($o->payment_details, 'gateway.settled_after_action') === true
                    && data_get($o->payment_details, 'gateway.covers_retry_order') === null
                    // Core already counted this payment for its own period (no retry order was needed).
                    && empty(data_get($o->payment_details, 'subscription_period_settled'))
                    // A late-settling charge already moved the period on when it was made.
                    && data_get($o->payment_details, 'subscription_charge') === null);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        if (! $prior) {
            return null;
        }

        StripeOrderSync::mergeGateway($prior, ['covers_retry_order' => (string) $order->number]);
        $intent = (string) data_get($prior->payment_details, 'gateway.payment_intent', '');
        StripeOrderSync::mergeGateway($order, [
            'driver' => 'stripe',
            'subscription_renewal' => true,
            'paid_by_order' => (string) $prior->number,
            'payment_intent' => $intent,
            'trans_status' => 'captured',
        ]);
        $order->statusHistories()->create([
            'status' => $order->status,
            'comment' => 'No new Stripe charge: the customer already paid this subscription period on order '.$prior->number.' after confirming with their bank.',
        ]);

        return SavedChargeResult::paid(['payment_intent' => $intent, 'paid_by_order' => (string) $prior->number]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Refunds, capture, void
    // ---------------------------------------------------------------------------------------------------------------

    public function refund(Order $order, float $amount, array $payload = []): PaymentCaptureResult
    {
        if (self::$recordOnlyRefund) {
            return PaymentCaptureResult::paid(['recorded_only' => true]);
        }
        if ($this->secretKey === '') {
            return PaymentCaptureResult::failed('Stripe is not configured.');
        }

        $currency = strtolower((string) ($order->currency_code ?: 'usd'));
        $cents = StripeSettings::amountInMinorUnits($amount, $currency);
        if ($cents < 1) {
            return PaymentCaptureResult::failed('Refund amount is too small.');
        }

        $api = $this->api();
        $intent = $this->intentForOrder($order, $api);
        if ($intent === '') {
            return PaymentCaptureResult::failed('This order has no Stripe payment intent to refund.');
        }

        $response = $api->get('payment_intents/'.$intent, ['expand' => ['latest_charge']]);
        $json = StripeApi::json($response);
        if (($response['status'] ?? 0) === StripeApi::TRANSPORT_STATUS) {
            return PaymentCaptureResult::failed('Could not reach Stripe. Nothing was refunded.');
        }
        if (! StripeApi::ok($response)) {
            $this->logError('refund', StripeApi::parseError($response, 'Could not load the payment.'), $order, $intent);

            return PaymentCaptureResult::failed($api->errorMessage($response, 'Could not load the Stripe payment.'));
        }

        // Only authorized, never captured: no money moved, so the only "refund" is releasing the hold in full.
        if (($json['status'] ?? '') === 'requires_capture') {
            if ($cents < (int) ($json['amount_capturable'] ?? 0)) {
                return PaymentCaptureResult::failed('This Stripe payment is only authorized. Capture it first to refund part of it, or refund the full amount to release the hold.');
            }

            return $this->releaseAuthorization($order, $intent, $api)
                ? PaymentCaptureResult::paid(['payment_intent' => $intent, 'released_authorization' => true])
                : PaymentCaptureResult::failed('Stripe could not release the authorization.');
        }

        $charge = is_array($json['latest_charge'] ?? null) ? $json['latest_charge'] : [];
        if ($charge !== []) {
            $refundable = (int) ($charge['amount_captured'] ?? $charge['amount'] ?? 0) - (int) ($charge['amount_refunded'] ?? 0);
            if ($cents > $refundable) {
                return PaymentCaptureResult::failed(sprintf(
                    'Stripe can refund at most %s %s on this payment (%s already refunded at Stripe).',
                    number_format(StripeSettings::amountFromMinorUnits(max(0, $refundable), $currency), StripeSettings::isZeroDecimal($currency) ? 0 : 2),
                    strtoupper($currency),
                    number_format(StripeSettings::amountFromMinorUnits((int) ($charge['amount_refunded'] ?? 0), $currency), StripeSettings::isZeroDecimal($currency) ? 0 : 2),
                ));
            }
        }

        $alreadyMinor = StripeSettings::amountInMinorUnits((float) $order->refunded_total, $currency);
        $response = $api->postIdempotent('refunds', [
            'payment_intent' => $intent,
            'amount' => $cents,
            'metadata[order_number]' => (string) $order->number,
            'metadata[source]' => 'wentocart_admin',
        ], 'wtsstripe-refund-'.$order->id.'-'.$alreadyMinor.'-'.$cents);
        $json = StripeApi::json($response);
        if (($response['status'] ?? 0) >= 400) {
            $this->logError('refund', StripeApi::parseError($response, 'Stripe refund failed.'), $order, $intent);

            return PaymentCaptureResult::failed($api->errorMessage($response, 'Stripe refund failed.'), ['stripe' => $json]);
        }

        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $refunds = (array) data_get($details, 'gateway.refunds', []);
        $refunds[] = [
            'id' => (string) ($json['id'] ?? ''),
            'amount' => round($amount, 2),
            'status' => (string) ($json['status'] ?? ''),
            'source' => 'admin',
            'at' => now()->toIso8601String(),
        ];
        StripeOrderSync::mergeGateway($order, [
            'refunded_amount' => round((float) data_get($details, 'gateway.refunded_amount', 0) + $amount, 2),
            'last_refund_id' => $json['id'] ?? null,
            'refunds' => array_slice($refunds, -50),
        ]);

        return PaymentCaptureResult::paid(['refund_id' => $json['id'] ?? null]);
    }

    /** The PaymentIntent behind an order: checkout, hosted checkout session, or an off-session renewal. */
    protected function intentForOrder(Order $order, ?StripeApi $api = null): string
    {
        $intent = (string) (data_get($order->payment_details, 'gateway.payment_intent')
            ?: data_get($order->payment_details, 'meta.payment_intent')
            ?: '');
        if ($intent !== '') {
            return $intent;
        }

        $sessionId = (string) data_get($order->payment_details, 'gateway.session_id', '');
        if ($sessionId === '' || ! $api) {
            return '';
        }
        $session = $api->get('checkout/sessions/'.$sessionId);
        $intent = StripeApi::ok($session) ? (string) (StripeApi::json($session)['payment_intent'] ?? '') : '';
        if ($intent !== '') {
            StripeOrderSync::mergeGateway($order, ['payment_intent' => $intent]);
        }

        return $intent;
    }

    public function captureAuthorizedPayment(Order $order): PaymentCaptureResult
    {
        if ($this->secretKey === '') {
            return PaymentCaptureResult::failed('Stripe is not configured.');
        }
        $api = $this->api();
        $intent = $this->intentForOrder($order, $api);
        if ($intent === '') {
            return PaymentCaptureResult::failed('No payment intent on this order.');
        }

        $current = $api->get('payment_intents/'.$intent);
        $currentJson = StripeApi::json($current);
        if (($current['status'] ?? 0) === StripeApi::TRANSPORT_STATUS) {
            return PaymentCaptureResult::failed('Could not reach Stripe. Nothing was captured.');
        }
        $status = (string) ($currentJson['status'] ?? '');
        if ($status === 'succeeded') {
            StripeOrderSync::mergeGateway($order, ['trans_status' => 'captured', 'authorization_status' => 'captured', 'captured' => true]);
            $this->ensurePaidAfterCapture($order, $intent);

            return PaymentCaptureResult::paid(['payment_intent' => $intent, 'idempotent' => true]);
        }
        if ($status !== 'requires_capture') {
            return PaymentCaptureResult::failed($status === 'canceled'
                ? 'This authorization was cancelled or has expired. Ask the customer to pay again.'
                : 'This Stripe payment cannot be captured (status: '.($status ?: 'unknown').').');
        }

        $response = $api->postIdempotent('payment_intents/'.$intent.'/capture', [
            'expand[0]' => 'latest_charge.balance_transaction',
        ], 'wtsstripe-capture-'.$intent);
        $json = StripeApi::json($response);
        if (($response['status'] ?? 0) >= 400 || ($json['status'] ?? '') !== 'succeeded') {
            $this->logError('capture', StripeApi::parseError($response, 'Capture failed.'), $order, $intent);

            return PaymentCaptureResult::failed($api->errorMessage($response, 'Capture failed.'), ['stripe' => $json]);
        }

        $charge = is_array($json['latest_charge'] ?? null) ? $json['latest_charge'] : [];
        StripeOrderSync::mergeGateway($order, array_merge(
            ['trans_status' => 'captured', 'authorization_status' => 'captured', 'captured' => true, 'captured_at' => now()->toIso8601String()],
            StripeOrderSync::feeMeta($charge['balance_transaction'] ?? null),
        ));
        $this->ensurePaidAfterCapture($order, $intent);
        $currency = (string) ($json['currency'] ?? $order->currency_code);
        $order->statusHistories()->create([
            'status' => $order->status,
            'comment' => 'Stripe payment captured: '.number_format(StripeSettings::amountFromMinorUnits((int) ($json['amount_received'] ?? 0), $currency), 2).' '.strtoupper($currency).'.',
        ]);

        return PaymentCaptureResult::paid(['payment_intent' => $intent]);
    }

    /** Authorized orders are normally already "paid" in the shop; if core holds one as authorized, settle it now. */
    protected function ensurePaidAfterCapture(Order $order, string $intent): void
    {
        $order->refresh();
        if (! in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
            StripeOrderSync::markPaid($order, ['payment_intent' => $intent, 'trans_status' => 'captured', 'captured' => true], 'Stripe payment captured', $this->successStatus, $this->manifest);
        }
    }

    public static function isAuthorizedOnly(Order $order): bool
    {
        if (data_get($order->payment_details, 'gateway.captured') === true) {
            return false;
        }

        return (string) data_get($order->payment_details, 'gateway.trans_status', '') === 'authorized'
            || in_array((string) data_get($order->payment_details, 'gateway.authorization_status', ''), ['authorized', 'requires_capture'], true);
    }

    /**
     * Release an authorization (order cancelled, or the merchant chose not to capture) and record it as a full refund
     * of the order, so reports net it out. No money was ever taken from the customer.
     */
    public function voidAuthorization(Order $order, string $reason = 'Order cancelled'): PaymentCaptureResult
    {
        if (! self::isAuthorizedOnly($order)) {
            return PaymentCaptureResult::failed('This order has no Stripe authorization waiting.');
        }
        if ($this->secretKey === '') {
            return PaymentCaptureResult::failed('Stripe is not configured.');
        }
        $api = $this->api();
        $intent = $this->intentForOrder($order, $api);
        if ($intent === '' || ! $this->releaseAuthorization($order, $intent, $api)) {
            return PaymentCaptureResult::failed('Stripe could not release the authorization.');
        }

        $this->recordRefundWithoutStripe(
            $order,
            max(0, (float) $order->grand_total - (float) $order->refunded_total),
            $reason.': the Stripe authorization was released. No money was taken from the customer.',
        );

        return PaymentCaptureResult::paid(['payment_intent' => $intent, 'released_authorization' => true]);
    }

    protected function releaseAuthorization(Order $order, string $intent, StripeApi $api): bool
    {
        $response = $api->postIdempotent('payment_intents/'.$intent.'/cancel', [], 'wtsstripe-void-'.$intent);
        $json = StripeApi::json($response);
        $ok = StripeApi::ok($response) && ($json['status'] ?? '') === 'canceled';
        if (! $ok && ($json['error']['payment_intent']['status'] ?? '') === 'canceled') {
            $ok = true;
        }
        if (! $ok) {
            $this->logError('void', StripeApi::parseError($response, 'Could not cancel the authorization.'), $order, $intent);

            return false;
        }
        StripeOrderSync::mergeGateway($order, ['trans_status' => 'canceled', 'authorization_status' => 'voided', 'captured' => false, 'canceled_at' => now()->toIso8601String()]);

        return true;
    }

    /** Write a refund that already happened at Stripe through core's refund service, without refunding again. */
    protected function recordRefundWithoutStripe(Order $order, float $amount, string $comment): void
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return;
        }
        self::$recordOnlyRefund = true;
        try {
            app(\App\Domain\Order\Services\PaymentRefundService::class)->refundAmount($order, $amount, $comment);
        } finally {
            self::$recordOnlyRefund = false;
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Webhooks
    // ---------------------------------------------------------------------------------------------------------------

    public function handleWebhook(string $body, array $headers = []): array
    {
        if ($this->webhookSecret === '') {
            return ['ok' => false, 'message' => 'Webhook secret is not configured.'];
        }

        $signature = '';
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'stripe-signature') {
                $signature = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
                break;
            }
        }

        if (! $this->verifySignature($body, $signature, $this->webhookSecret)) {
            return ['ok' => false, 'message' => 'Invalid Stripe signature.'];
        }

        $event = json_decode($body, true);
        if (! is_array($event)) {
            return ['ok' => false, 'message' => 'Invalid JSON.'];
        }

        $type = (string) ($event['type'] ?? '');
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];

        return match ($type) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->handleCheckoutCompleted($object),
            'payment_intent.succeeded' => $this->handlePaymentIntentSucceeded($object),
            'payment_intent.amount_capturable_updated' => $this->handlePaymentIntentAuthorized($object),
            'payment_intent.payment_failed' => $this->handlePaymentIntentFailed($object),
            'payment_intent.canceled' => $this->handlePaymentIntentCanceled($object),
            'charge.succeeded' => $this->handleChargeSucceeded($object),
            'charge.updated' => $this->handleChargeUpdated($object),
            'charge.failed', 'charge.canceled' => $this->handleChargeFailed($object, $type),
            'charge.captured' => $this->handleChargeCaptured($object),
            'charge.refunded' => $this->handleChargeRefunded($object),
            'charge.refund.updated', 'refund.updated', 'refund.failed' => $this->handleRefundUpdated($object),
            'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed',
            'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated' => $this->handleDispute($object, $type),
            'payment_method.detached' => $this->handlePaymentMethodDetached($object),
            default => ['ok' => true, 'message' => 'Ignored '.$type],
        };
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    protected function handleCheckoutCompleted(array $session): array
    {
        $sessionToken = (string) ($session['client_reference_id'] ?? $session['metadata']['checkout_session'] ?? '');
        if ($sessionToken !== '') {
            return $this->finalizePaymentCheckoutSession($sessionToken, [
                'payment_intent_id' => (string) ($session['payment_intent'] ?? ''),
                'checkout_session_id' => (string) ($session['id'] ?? ''),
            ]);
        }

        return $this->legacyOrderWebhook($session);
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    protected function handlePaymentIntentSucceeded(array $intent): array
    {
        if (! empty($intent['metadata']['subscription_renewal'])) {
            return $this->handleRenewalSucceeded($intent);
        }

        $sessionToken = (string) ($intent['metadata']['checkout_session'] ?? '');
        if ($sessionToken !== '') {
            return $this->finalizePaymentCheckoutSession($sessionToken, [
                'payment_intent_id' => (string) ($intent['id'] ?? ''),
            ]);
        }

        return $this->syncIntentOrder($intent, 'paid', 'Stripe payment succeeded');
    }

    /**
     * An authorize-only payment is held: place the order for its checkout session like a paid one.
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    protected function handlePaymentIntentAuthorized(array $intent): array
    {
        $sessionToken = (string) ($intent['metadata']['checkout_session'] ?? '');
        if ($sessionToken === '' || ($intent['status'] ?? '') !== 'requires_capture') {
            return ['ok' => true, 'message' => 'Nothing to do for this authorization.'];
        }

        return $this->finalizePaymentCheckoutSession($sessionToken, ['payment_intent_id' => (string) ($intent['id'] ?? '')]);
    }

    /**
     * An off-session renewal that succeeded. Usually the billing engine already recorded it from chargeStored(); this
     * only marks the order paid when the customer finished it later (3-D Secure, slow bank debit). Never twice.
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    protected function handleRenewalSucceeded(array $intent): array
    {
        $order = StripePaymentSync::orderFromMetadata($intent)
            ?? $this->orderByIntent((string) ($intent['id'] ?? ''));
        if (! $order) {
            // The renewal order is written in the same transaction as the charge: ask Stripe to retry later.
            return ['ok' => false, 'message' => 'Renewal order is not visible yet.'];
        }

        if (in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
            if (data_get($order->payment_details, 'gateway.payment_intent') === null) {
                StripeOrderSync::mergeGateway($order, ['driver' => 'stripe', 'payment_intent' => (string) ($intent['id'] ?? '')]);
            }

            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Renewal already recorded.'];
        }

        if (($intent['status'] ?? '') !== 'succeeded'
            || ! StripeOrderSync::chargedOrderTotal($order, $intent['amount_received'] ?? null, $intent['currency'] ?? null)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Intent does not cover the renewal; left unpaid.'];
        }

        $intentId = (string) ($intent['id'] ?? '');
        $meta = [
            'payment_intent' => $intentId,
            'subscription_renewal' => true,
            'settled_after_action' => true,
            'trans_status' => 'captured',
        ];
        $charge = (string) ($intent['latest_charge'] ?? '');
        if ($charge !== '') {
            $meta['charge_id'] = $charge;
        }
        StripeOrderSync::markPaid($order, $meta, 'Stripe renewal payment completed after the customer confirmed it', $this->successStatus, $this->manifest);

        if ($order->customer_id) {
            $this->rememberFromIntent($intent, (int) $order->customer_id, $this->api());
        }

        return ['ok' => true, 'order_number' => $order->number, 'payment_status' => 'paid'];
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    protected function handlePaymentIntentFailed(array $intent): array
    {
        $sessionToken = (string) ($intent['metadata']['checkout_session'] ?? '');
        if ($sessionToken !== '') {
            $checkout = \App\Domain\Payment\Models\PaymentCheckout::query()->where('token', $sessionToken)->first();
            if ($checkout && ! $checkout->isFulfilled()) {
                $checkout->update(['status' => PaymentCheckoutStatus::Failed->value]);

                return ['ok' => true, 'message' => 'payment_intent.payment_failed'];
            }
        }

        $order = StripePaymentSync::orderFromMetadata($intent)
            ?? StripePaymentSync::orderFromIntentId((string) ($intent['id'] ?? ''));

        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for failed payment intent'];
        }

        // Renewal declines are handled by the subscription billing engine (dunning); do not cancel the order here.
        if (! empty($intent['metadata']['subscription_renewal']) && $order->payment_status !== 'paid') {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Renewal decline left to subscription billing.'];
        }

        $message = (string) ($intent['last_payment_error']['message'] ?? 'Stripe payment failed');
        if ($order->payment_status === 'paid') {
            return $this->flagPaidOrderFailure($order, (string) ($intent['id'] ?? ''), $message);
        }
        StripeOrderSync::markFailed($order, 'Stripe payment failed: '.$message, $this->failCancelStatus, $this->manifest);
        $this->logError('webhook.payment_failed', $message, $order, (string) ($intent['id'] ?? ''));

        return ['ok' => true, 'order_number' => $order->number, 'message' => 'payment_intent.payment_failed'];
    }

    /**
     * An authorization was cancelled at Stripe (dashboard, or it expired after about 7 days).
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    protected function handlePaymentIntentCanceled(array $intent): array
    {
        $order = $this->orderByIntent((string) ($intent['id'] ?? ''));
        if (! $order || ! self::isAuthorizedOnly($order)) {
            return ['ok' => true, 'message' => 'Nothing to do for this cancellation.'];
        }

        StripeOrderSync::mergeGateway($order, ['trans_status' => 'canceled', 'authorization_status' => 'voided', 'captured' => false, 'canceled_at' => now()->toIso8601String()]);
        $reason = (string) ($intent['cancellation_reason'] ?? '');
        $order->statusHistories()->create([
            'status' => $order->status,
            'comment' => 'The Stripe authorization was cancelled'.($reason === 'automatic' ? ' because it expired' : '').
                '. No money will be collected for this order: do not ship it unless the customer pays again.',
        ]);

        return ['ok' => true, 'order_number' => $order->number, 'message' => 'Authorization cancelled'];
    }

    /**
     * A payment_failed event for an order already marked paid. A late event for an earlier failed attempt is normal
     * (the intent then succeeded), so ask Stripe for the intent's current state before changing anything.
     *
     * @return array<string, mixed>
     */
    protected function flagPaidOrderFailure(Order $order, string $intentId, string $message): array
    {
        $comment = 'Stripe reported a failed payment ('.$message.') after this order was marked paid.';
        if ($intentId === '' || $this->secretKey === '') {
            StripeOrderSync::flagFailureOnPaidOrder($order, $comment, false);

            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Flagged for review'];
        }

        $api = $this->api();
        $response = $api->get('payment_intents/'.$intentId);
        $json = StripeApi::json($response);
        if (($response['status'] ?? 0) === StripeApi::TRANSPORT_STATUS || ($response['status'] ?? 0) >= 500) {
            // Let Stripe retry the event.
            return ['ok' => false, 'message' => 'Could not reach Stripe to check the payment.'];
        }
        if (($response['status'] ?? 0) < 400 && in_array($json['status'] ?? '', ['succeeded', 'requires_capture'], true)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Earlier attempt failed; the payment succeeded.'];
        }

        StripeOrderSync::flagFailureOnPaidOrder($order, $comment, ($response['status'] ?? 0) < 400);
        $this->logError('webhook.payment_failed_after_paid', $message, $order, $intentId);

        return ['ok' => true, 'order_number' => $order->number, 'message' => 'Flagged for review'];
    }

    /**
     * @param  array<string, mixed>  $paymentProof
     * @return array<string, mixed>
     */
    protected function finalizePaymentCheckoutSession(string $sessionToken, array $paymentProof): array
    {
        try {
            $service = app(\App\Domain\Payment\Services\PaymentCheckoutService::class);
            $result = $service->finalize($sessionToken, $paymentProof);

            return [
                'ok' => true,
                'order_number' => $result['order']?->number,
                'payment_status' => 'paid',
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    protected function legacyOrderWebhook(array $session): array
    {
        $number = (string) ($session['client_reference_id'] ?? $session['metadata']['order_number'] ?? '');
        if ($number === '') {
            return ['ok' => false, 'message' => 'Missing order reference.'];
        }

        $order = \App\Domain\Order\Models\Order::query()->where('number', $number)->first();
        if (! $order) {
            return ['ok' => false, 'message' => 'Order not found.'];
        }
        if (($session['payment_status'] ?? '') !== 'paid'
            || ! StripeOrderSync::chargedOrderTotal($order, $session['amount_total'] ?? null, $session['currency'] ?? null)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Not paid in full; order left unpaid.'];
        }

        StripeOrderSync::markPaid($order, [
            'session_id' => $session['id'] ?? null,
            'payment_intent' => $session['payment_intent'] ?? null,
            'trans_status' => 'captured',
            'form_type' => StripeSettings::FORM_REDIRECT,
        ], 'Stripe Checkout completed', $this->successStatus, $this->manifest);

        return ['ok' => true, 'order_number' => $order->number, 'payment_status' => 'paid'];
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    protected function handleChargeSucceeded(array $charge): array
    {
        $intentId = (string) ($charge['payment_intent'] ?? '');
        if ($intentId === '') {
            return ['ok' => true, 'message' => 'No intent on charge'];
        }

        $order = $this->orderByIntent($intentId);
        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for charge'];
        }

        $this->syncFee($order, $charge);

        // Renewals are recorded by subscription billing or handleRenewalSucceeded, never from the charge.
        if (data_get($order->payment_details, 'gateway.subscription_renewal')) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Renewal charge noted'];
        }
        if (empty($charge['paid']) || ($charge['status'] ?? '') !== 'succeeded' || empty($charge['captured'])
            || ! StripeOrderSync::chargedOrderTotal($order, $charge['amount'] ?? null, $charge['currency'] ?? null)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Charge does not cover the order; left unpaid.'];
        }

        StripeOrderSync::markPaid($order, array_merge([
            'payment_intent' => $intentId,
            'trans_status' => 'captured',
        ], StripeOrderSync::cardMetaFromCharge($charge)), 'Stripe charge succeeded', $this->successStatus, $this->manifest);

        return ['ok' => true, 'order_number' => $order->number];
    }

    /**
     * Stripe sets the balance transaction (fee, net) on a charge shortly after it succeeds.
     *
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    protected function handleChargeUpdated(array $charge): array
    {
        $order = $this->orderByIntent((string) ($charge['payment_intent'] ?? ''));
        if ($order) {
            $this->syncFee($order, $charge);
        }

        return ['ok' => true, 'message' => 'charge.updated'];
    }

    /** @param  array<string, mixed>  $charge */
    protected function syncFee(Order $order, array $charge): void
    {
        if (data_get($order->payment_details, 'gateway.fee') !== null) {
            return;
        }
        $balance = $charge['balance_transaction'] ?? null;
        if (is_string($balance) && str_starts_with($balance, 'txn_') && $this->secretKey !== '') {
            $response = $this->api()->get('balance_transactions/'.$balance);
            $balance = StripeApi::ok($response) ? StripeApi::json($response) : null;
        }
        $fee = StripeOrderSync::feeMeta($balance);
        if ($fee !== []) {
            StripeOrderSync::mergeGateway($order, $fee + (! empty($charge['id']) ? ['charge_id' => (string) $charge['id']] : []));
        }
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    protected function handleChargeFailed(array $charge, string $type): array
    {
        $intentId = (string) ($charge['payment_intent'] ?? '');
        $order = $intentId !== '' ? $this->orderByIntent($intentId) : null;
        if ($order && ! data_get($order->payment_details, 'gateway.subscription_renewal')) {
            StripeOrderSync::markFailed($order, 'Stripe '.$type, $this->failCancelStatus, $this->manifest);
        }

        return ['ok' => true, 'message' => $type];
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    protected function handleChargeCaptured(array $charge): array
    {
        if (empty($charge['captured'])) {
            return ['ok' => true, 'message' => 'Charge not captured'];
        }

        $intentId = (string) ($charge['payment_intent'] ?? '');
        $order = $intentId !== '' ? $this->orderByIntent($intentId) : null;
        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found'];
        }

        $wasAuthorized = self::isAuthorizedOnly($order);
        StripeOrderSync::mergeGateway($order, ['trans_status' => 'captured', 'authorization_status' => $wasAuthorized ? 'captured' : data_get($order->payment_details, 'gateway.authorization_status'), 'captured' => true]);
        if ($wasAuthorized) {
            $order->statusHistories()->create([
                'status' => $order->status,
                'comment' => 'Stripe payment captured in the Stripe dashboard.',
            ]);
        }
        $this->syncFee($order, $charge);

        return ['ok' => true, 'order_number' => $order->number];
    }

    /**
     * Refunds made in the Stripe dashboard. Stripe's charge carries the running total refunded; whatever is beyond
     * what the order already records is new and goes through core's refund service (without refunding again at
     * Stripe). Refunds made from WentoCart are already on the order, so they are never counted twice.
     *
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    protected function handleChargeRefunded(array $charge): array
    {
        $intentId = (string) ($charge['payment_intent'] ?? '');
        $order = $intentId !== '' ? $this->orderByIntent($intentId) : null;
        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for refund'];
        }

        $currency = strtolower((string) ($charge['currency'] ?? ''));
        if ($currency === '' || $currency !== strtolower((string) $order->currency_code)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Refund currency differs from the order.'];
        }
        $stripeTotal = StripeSettings::amountFromMinorUnits((int) ($charge['amount_refunded'] ?? 0), $currency);

        $recorded = 0.0;
        try {
            $this->syncDashboardRefund($order, $charge, $stripeTotal, $recorded);
        } catch (\Throwable $e) {
            $this->logError('webhook.refund', $e->getMessage(), $order, $intentId);

            // Stripe retries the event later.
            return ['ok' => false, 'message' => 'Could not record the refund yet.'];
        }

        return ['ok' => true, 'order_number' => $order->number, 'message' => $recorded > 0 ? 'Dashboard refund recorded' : 'Refund already recorded'];
    }

    /** @param  array<string, mixed>  $charge */
    protected function syncDashboardRefund(Order $order, array $charge, float $stripeTotal, float &$recorded): void
    {
        $order->getConnection()->transaction(function () use ($order, $charge, $stripeTotal, &$recorded) {
            // Waits for a refund started from the admin to finish writing, so it is seen before comparing.
            $locked = Order::query()->withoutGlobalScope('shop')->whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            $refunds = [];
            foreach ((array) ($charge['refunds']['data'] ?? []) as $refund) {
                if (is_array($refund) && ! empty($refund['id'])) {
                    $refunds[(string) $refund['id']] = (string) ($refund['status'] ?? '');
                }
            }
            StripeOrderSync::mergeGateway($locked, array_filter([
                'stripe_refunded_total' => $stripeTotal,
                'refunded_amount' => max($stripeTotal, (float) data_get($locked->payment_details, 'gateway.refunded_amount', 0)),
                'stripe_refund_ids' => $refunds !== [] ? $refunds : null,
            ], fn ($v) => $v !== null));

            $already = round((float) $locked->refunded_total, 2);
            // Same base as core's refunds: after a refund by product, grand_total is already lowered and
            // the amount paid is kept in payment_details.paid_total.
            $details = is_array($locked->payment_details) ? $locked->payment_details : [];
            $base = (! empty($details['refunds']) && (float) ($details['paid_total'] ?? 0) > 0)
                ? (float) $details['paid_total']
                : (float) $locked->grand_total;
            $remaining = round(max(0, $base - $already), 2);
            $delta = round(min($stripeTotal - $already, $remaining), 2);
            if ($delta <= 0.009) {
                return;
            }
            $this->recordRefundWithoutStripe(
                $locked,
                $delta,
                'Refund of '.number_format($delta, 2).' '.strtoupper((string) $locked->currency_code).' made in the Stripe dashboard.',
            );
            $recorded = $delta;
        });
    }

    /**
     * A refund that later fails (closed card account, for example) returns no money: tell the merchant.
     *
     * @param  array<string, mixed>  $refund
     * @return array<string, mixed>
     */
    protected function handleRefundUpdated(array $refund): array
    {
        $status = (string) ($refund['status'] ?? '');
        if (! in_array($status, ['failed', 'canceled'], true)) {
            return ['ok' => true, 'message' => 'Refund '.$status];
        }
        $order = $this->orderByIntent((string) ($refund['payment_intent'] ?? ''));
        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for refund'];
        }
        $id = (string) ($refund['id'] ?? '');
        $failed = (array) data_get($order->payment_details, 'gateway.failed_refunds', []);
        if ($id !== '' && in_array($id, $failed, true)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Already noted'];
        }
        $failed[] = $id;
        StripeOrderSync::mergeGateway($order, ['failed_refunds' => array_values(array_filter($failed))]);
        $currency = (string) ($refund['currency'] ?? $order->currency_code);
        $order->statusHistories()->create([
            'status' => $order->status,
            'comment' => 'Stripe refund '.$id.' of '.number_format(StripeSettings::amountFromMinorUnits((int) ($refund['amount'] ?? 0), $currency), 2).' '.strtoupper($currency)
                .' '.$status.($refund['failure_reason'] ?? '' ? ' ('.str_replace('_', ' ', (string) $refund['failure_reason']).')' : '')
                .'. The money did not reach the customer: refund them another way. The order still shows the refund.',
        ]);

        return ['ok' => true, 'order_number' => $order->number, 'message' => 'Refund failure noted'];
    }

    /**
     * Disputes (chargebacks): note and flag the order; the status is the merchant's call.
     *
     * @param  array<string, mixed>  $dispute
     * @return array<string, mixed>
     */
    protected function handleDispute(array $dispute, string $type): array
    {
        $intentId = (string) ($dispute['payment_intent'] ?? '');
        if ($intentId === '' && ! empty($dispute['charge']) && $this->secretKey !== '') {
            $response = $this->api()->get('charges/'.(string) $dispute['charge']);
            $intentId = StripeApi::ok($response) ? (string) (StripeApi::json($response)['payment_intent'] ?? '') : '';
        }
        $order = $intentId !== '' ? $this->orderByIntent($intentId) : null;
        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for dispute'];
        }

        $currency = (string) ($dispute['currency'] ?? $order->currency_code);
        $amount = StripeSettings::amountFromMinorUnits((int) ($dispute['amount'] ?? 0), $currency);
        $status = (string) ($dispute['status'] ?? '');
        $reason = str_replace('_', ' ', (string) ($dispute['reason'] ?? 'unknown'));
        $dueBy = (int) ($dispute['evidence_details']['due_by'] ?? 0);
        $previous = (array) data_get($order->payment_details, 'gateway.dispute', []);

        StripeOrderSync::mergeGateway($order, ['dispute' => array_filter([
            'id' => (string) ($dispute['id'] ?? ''),
            'status' => $status,
            'reason' => $reason,
            'amount' => $amount,
            'currency' => strtoupper($currency),
            'evidence_due_by' => $dueBy > 0 ? date('Y-m-d', $dueBy) : null,
            'opened_at' => $previous['opened_at'] ?? now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ], fn ($v) => $v !== null && $v !== '')]);

        $money = number_format($amount, 2).' '.strtoupper($currency);
        $comment = match (true) {
            $type === 'charge.dispute.created' && ($previous['id'] ?? '') !== ($dispute['id'] ?? '') => 'The customer disputed this Stripe payment ('.$reason.', '.$money.').'
                .($dueBy > 0 ? ' Respond with evidence in the Stripe dashboard by '.date('j M Y', $dueBy).'.' : ' Respond in the Stripe dashboard.')
                .' Hold shipping until it is resolved.',
            $type === 'charge.dispute.closed' => 'Stripe dispute closed: '.match ($status) {
                'won' => 'won, the money stays with you.',
                'lost' => 'lost, '.$money.' was returned to the customer.',
                'warning_closed' => 'the inquiry was closed without a chargeback.',
                default => $status.'.',
            },
            $type === 'charge.dispute.funds_withdrawn' => 'Stripe withdrew '.$money.' from your balance for the dispute.',
            $type === 'charge.dispute.funds_reinstated' => 'Stripe returned the disputed '.$money.' to your balance.',
            default => null,
        };
        if ($comment !== null) {
            $order->statusHistories()->create(['status' => $order->status, 'comment' => $comment]);
        }

        return ['ok' => true, 'order_number' => $order->number, 'message' => $type];
    }

    /**
     * The customer's card was removed from their Stripe customer (dashboard, or by Stripe): it can no longer be charged.
     *
     * @param  array<string, mixed>  $method
     * @return array<string, mixed>
     */
    protected function handlePaymentMethodDetached(array $method): array
    {
        $id = (string) ($method['id'] ?? '');
        if (! str_starts_with($id, 'pm_')) {
            return ['ok' => true, 'message' => 'No payment method'];
        }
        $count = 0;
        SavedPaymentMethod::query()
            ->where('driver', 'stripe')
            ->where('reference', $id)
            ->whereNull('revoked_at')
            ->get()
            ->each(function (SavedPaymentMethod $saved) use (&$count) {
                $saved->revoke();
                $count++;
            });

        return ['ok' => true, 'message' => $count > 0 ? 'Saved payment method revoked' : 'Not saved here'];
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    protected function syncIntentOrder(array $intent, string $state, string $comment): array
    {
        $number = (string) ($intent['metadata']['order_number'] ?? '');
        $order = $number !== ''
            ? \App\Domain\Order\Models\Order::query()->where('number', $number)->first()
            : $this->orderByIntent((string) ($intent['id'] ?? ''));

        if (! $order) {
            return ['ok' => false, 'message' => 'Order not found for payment intent.'];
        }

        if ($state === 'authorized') {
            return ['ok' => true, 'message' => 'Ignored authorize-only intent'];
        }
        if (($intent['status'] ?? '') !== 'succeeded'
            || ! StripeOrderSync::chargedOrderTotal($order, $intent['amount_received'] ?? null, $intent['currency'] ?? null)) {
            return ['ok' => true, 'order_number' => $order->number, 'message' => 'Intent does not cover the order; left unpaid.'];
        }

        if ($order->payment_status === 'paid' && self::isAuthorizedOnly($order)) {
            StripeOrderSync::mergeGateway($order, ['trans_status' => 'captured', 'authorization_status' => 'captured', 'captured' => true]);
        }

        StripeOrderSync::markPaid($order, [
            'payment_intent' => $intent['id'] ?? null,
            'capture_method' => $intent['capture_method'] ?? null,
            'trans_status' => 'captured',
        ] + [], $comment, $this->successStatus, $this->manifest);

        return ['ok' => true, 'order_number' => $order->number, 'payment_status' => $order->fresh()->payment_status];
    }

    protected function orderByIntent(string $intentId): ?\App\Domain\Order\Models\Order
    {
        return StripePaymentSync::orderFromIntentId($intentId);
    }

    protected function logError(string $operation, string $message, ?\App\Domain\Order\Models\Order $order = null, ?string $stripeId = null): void
    {
        if (! $this->manifest) {
            return;
        }

        StripeLog::error($this->manifest, $operation, $message, $order, $stripeId);
    }

    protected function verifySignature(string $payload, string $header, string $secret): bool
    {
        if ($header === '' || $secret === '') {
            return false;
        }
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, null);
            if ($k && $v) {
                $parts[$k][] = $v;
            }
        }
        $timestamp = $parts['t'][0] ?? null;
        $signatures = $parts['v1'] ?? [];
        if (! $timestamp || $signatures === []) {
            return false;
        }
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $signed = $timestamp.'.'.$payload;
        $expected = hash_hmac('sha256', $signed, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
