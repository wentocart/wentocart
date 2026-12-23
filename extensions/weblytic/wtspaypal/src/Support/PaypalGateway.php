<?php

namespace Modules\Weblytic\Wtspaypal\Support;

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
use App\Domain\Payment\PaymentCaptureResult;
use App\Domain\Payment\PaymentCheckoutResult;
use App\Domain\Payment\PaymentCheckoutStatus;
use App\Domain\Payment\PaymentVerificationResult;
use App\Domain\Payment\SavedChargeResult;
use App\Domain\Payment\SavedPaymentMethods;
use App\Domain\Payment\Services\PaymentCheckoutService;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\PluginHttp;
use App\Domain\Plugin\Support\PluginSettings;

/**
 * payment_first: prepare → PayPal approve (redirect or Smart Buttons) → capture/authorize on return → shop order.
 *
 * Also: vaulted renewals (ChargesSavedMethods), refunds, authorization capture/void, and signed webhooks for
 * captures, refunds/reversals, vault tokens and disputes.
 */
class PaypalGateway implements PaymentGateway, PreparesCheckoutPayment, VerifiesCheckoutPayment, RefundsPayments, HandlesPaymentWebhooks, ChargesSavedMethods
{
    /** @var list<string> */
    public const FUNDING = ['paypal', 'paylater', 'venmo', 'card'];

    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        protected PluginHttp $http,
        protected array $values,
        protected ?PluginManifest $manifest = null,
        protected ?PluginSettings $settings = null,
    ) {}

    public function driver(): string
    {
        return PaypalSettings::DRIVER;
    }

    public function checkoutLifecycle(): CheckoutLifecycle
    {
        return CheckoutLifecycle::PaymentFirst;
    }

    public function supportsTransactionalCapture(): bool
    {
        return false;
    }

    public function prepareCheckoutPayment(CheckoutSnapshot $snapshot, PaymentCheckout $session): PaymentCheckoutResult
    {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return PaymentCheckoutResult::failed('PayPal is not configured.');
        }

        $amount = round((float) $snapshot->captureAmount, 2);
        if ($amount <= 0) {
            return PaymentCheckoutResult::failed('Order total must be greater than zero.');
        }

        // Buyer canceled earlier — allow a clean retry on the same payment session.
        if ($session->checkoutStatus() === PaymentCheckoutStatus::Canceled) {
            $session->update(['status' => PaymentCheckoutStatus::RequiresPayment->value]);
        }

        $api = new PaypalApi($this->http, $this->values);
        $currency = strtoupper($snapshot->currencyCode());
        $plan = $this->checkoutPlan($snapshot);
        $existing = trim((string) (
            $session->provider_reference
            ?? data_get($session->meta, 'paypal.paypal_order_id')
            ?? ''
        ));

        // Reuse an unpaid PayPal order only when it was made for the same intent, funding source and vault choice.
        if ($existing !== '' && data_get($session->meta, 'paypal.plan') === $plan) {
            $existingResponse = $api->getOrder($existing);
            $existingJson = is_array($existingResponse['json'] ?? null) ? $existingResponse['json'] : [];
            if ($this->orderReusableForCheckout($existingResponse, $existingJson, $amount, $currency, $session->token, $plan['funding'] === 'card')) {
                return $this->startedResult($session, $existing, PaypalApi::approveUrl($existingJson), $plan);
            }
        }

        $response = $api->createOrder($this->orderBody($snapshot, $session, $plan, $amount, $currency));
        if ($plan['vault'] && ($response['status'] ?? 0) >= 400 && PaypalApi::isVaultPermissionError($response)) {
            // The PayPal account cannot vault: take the payment anyway; renewals fall back to a payment link.
            $this->markVaultUnavailable(PaypalApi::errorMessage($response, 'PayPal refused to save the payment method.'));
            $plan['vault'] = false;
            $response = $api->createOrder($this->orderBody($snapshot, $session, $plan, $amount, $currency));
        }
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        $orderId = trim((string) ($json['id'] ?? ''));
        $approve = PaypalApi::approveUrl($json);

        if (($response['status'] ?? 0) >= 400 || $orderId === '' || ($approve === '' && $plan['funding'] !== 'card')) {
            $message = PaypalApi::errorMessage($response, 'Could not start PayPal Checkout.');
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'prepare.createOrder', $message);
            }

            return PaymentCheckoutResult::failed($message);
        }

        if ($this->manifest) {
            PaypalLog::append(
                $this->manifest,
                'prepare.createOrder | ok | order='.$orderId.' | cart='.$snapshot->cart->id
                    .' | intent='.$plan['intent'].' | funding='.($plan['funding'] ?: 'redirect').($plan['vault'] ? ' | vault' : '')
            );
        }

        return $this->startedResult($session, $orderId, $approve, $plan);
    }

    /**
     * Intent, funding source (Smart Buttons tell us which button was clicked) and whether to vault.
     *
     * @return array{intent: string, funding: string, vault: bool}
     */
    protected function checkoutPlan(CheckoutSnapshot $snapshot): array
    {
        $funding = strtolower(trim((string) ($snapshot->paymentContext['paypal_funding'] ?? '')));
        if (! in_array($funding, self::FUNDING, true)) {
            $funding = '';
        }
        $hasSubscription = SavedPaymentMethods::snapshotHasSubscription($snapshot);
        $customerId = SavedPaymentMethods::customerIdFor($snapshot);
        // Subscriptions are always captured now: the first period is paid and its method is saved for renewals.
        $intent = PaypalSettings::authorizeOnly($this->values) && ! $hasSubscription ? 'AUTHORIZE' : 'CAPTURE';
        // Pay Later cannot be saved for later charges.
        $vault = $customerId !== null && $hasSubscription && $funding !== 'paylater' && PaypalSettings::vaultActive($this->values);

        return ['intent' => $intent, 'funding' => $funding, 'vault' => $vault];
    }

    /**
     * @param  array{intent: string, funding: string, vault: bool}  $plan
     * @return array<string, mixed>
     */
    protected function orderBody(CheckoutSnapshot $snapshot, PaymentCheckout $session, array $plan, float $amount, string $currency): array
    {
        $brand = trim((string) config('wento.name', 'Shop'));
        $returnUrl = url('/m/weblytic/wtspaypal/return?session_token='.rawurlencode($session->token));
        $cancelUrl = url('/m/weblytic/wtspaypal/cancel?session_token='.rawurlencode($session->token));
        $experience = array_filter([
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
            'user_action' => 'PAY_NOW',
            'brand_name' => $brand !== '' ? mb_substr($brand, 0, 127) : null,
            'shipping_preference' => 'NO_SHIPPING',
        ]);

        $body = [
            'intent' => $plan['intent'],
            'purchase_units' => [[
                'reference_id' => mb_substr($session->token, 0, 256),
                'custom_id' => mb_substr($session->token, 0, 127),
                'description' => mb_substr('Cart #'.$snapshot->cart->id, 0, 127),
                'amount' => [
                    'currency_code' => $currency,
                    'value' => number_format($amount, 2, '.', ''),
                ],
            ]],
        ];

        $source = $plan['funding'] === 'card' ? 'card' : ($plan['funding'] === 'venmo' ? 'venmo' : 'paypal');
        if (! $plan['vault'] && $source !== 'card') {
            $body['application_context'] = $experience;

            return $body;
        }

        $customerId = SavedPaymentMethods::customerIdFor($snapshot);
        $paypalCustomer = $plan['vault'] && $customerId !== null
            ? SavedPaymentMethods::gatewayCustomerRef($customerId, PaypalSettings::DRIVER)
            : null;
        $attributes = $plan['vault'] ? PaypalVault::saveAttributes($source, $paypalCustomer) : [];

        if ($source === 'card') {
            $body['payment_source'] = ['card' => [
                'attributes' => array_merge(['verification' => ['method' => 'SCA_WHEN_REQUIRED']], $attributes),
                'experience_context' => ['return_url' => $returnUrl, 'cancel_url' => $cancelUrl],
            ]];
        } elseif ($source === 'venmo') {
            $body['payment_source'] = ['venmo' => [
                'experience_context' => array_filter([
                    'brand_name' => $experience['brand_name'] ?? null,
                    'shipping_preference' => 'NO_SHIPPING',
                ]),
                'attributes' => $attributes,
            ]];
        } else {
            $body['payment_source'] = ['paypal' => [
                'experience_context' => $experience,
                'attributes' => $attributes,
            ]];
        }

        return $body;
    }

    /**
     * @param  array{intent: string, funding: string, vault: bool}  $plan
     */
    protected function startedResult(PaymentCheckout $session, string $orderId, string $approve, array $plan): PaymentCheckoutResult
    {
        if ($approve !== '') {
            return $this->redirectToApprove($session, $orderId, $approve, $plan);
        }

        // Advanced card fields: the card form on the checkout page approves the order; there is no PayPal page.
        $this->storeSessionOrder($session, $orderId, $plan);

        return PaymentCheckoutResult::requiresAction(
            $session->token,
            ['client_action' => 'paypal_card_fields'],
            [],
            ['provider_reference' => $orderId, 'paypal_order_id' => $orderId],
        );
    }

    protected function markVaultUnavailable(string $message): void
    {
        $this->values['vault_unavailable_at'] = gmdate('c');
        if ($this->manifest) {
            PaypalLog::error($this->manifest, 'vault.unavailable', $message);
        }
        try {
            $this->settings?->set('vault_unavailable_at', gmdate('c'));
            $this->settings?->set('vault_unavailable_message', mb_substr($message, 0, 300));
        } catch (\Throwable) {
            // Settings are informational here.
        }
    }

    public function verifyCheckoutPayment(
        CheckoutSnapshot $snapshot,
        PaymentCheckout $session,
        array $paymentProof,
    ): PaymentVerificationResult {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return PaymentVerificationResult::failed('PayPal is not configured.');
        }

        $orderId = trim((string) (
            $paymentProof['paypal_order_id']
            ?? $paymentProof['token']
            ?? $paymentProof['order_id']
            ?? $session->provider_reference
            ?? data_get($session->meta, 'paypal.paypal_order_id')
            ?? ''
        ));

        if ($orderId === '') {
            return PaymentVerificationResult::failed('Payment reference is missing.');
        }

        $cached = $this->paidFromSessionCache($session, $orderId, $snapshot);
        if ($cached !== null) {
            return $cached;
        }

        $api = new PaypalApi($this->http, $this->values);
        $getResponse = $api->getOrder($orderId);
        $orderJson = is_array($getResponse['json'] ?? null) ? $getResponse['json'] : [];

        if (($getResponse['status'] ?? 0) === PaypalApi::TRANSPORT_STATUS) {
            return PaymentVerificationResult::failed('Could not reach PayPal.');
        }

        if (($getResponse['status'] ?? 0) >= 400) {
            return PaymentVerificationResult::failed(
                PaypalApi::errorMessage($getResponse, 'Could not verify PayPal payment.')
            );
        }

        $status = strtoupper((string) ($orderJson['status'] ?? ''));

        if (in_array($status, ['VOIDED', 'EXPIRED'], true)) {
            $message = PaypalShopperPages::messageForOrderStatus($status);
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'verify.status', $message.' | order='.$orderId.' | status='.$status);
            }

            return PaymentVerificationResult::failed($message);
        }

        if (in_array($status, ['CREATED', 'PAYER_ACTION_REQUIRED'], true)) {
            return PaymentVerificationResult::requiresAction(
                PaypalShopperPages::messageForOrderStatus($status),
                ['paypal_order_id' => $orderId, 'order_status' => $status],
            );
        }

        $intent = strtoupper((string) ($orderJson['intent'] ?? 'CAPTURE'));

        if ($status === 'APPROVED') {
            $captureResponse = $intent === 'AUTHORIZE'
                ? $api->authorizeOrder($orderId, 'authorize-'.$session->token)
                : $api->captureOrder($orderId, 'capture-'.$session->token);
            $orderJson = is_array($captureResponse['json'] ?? null) ? $captureResponse['json'] : [];

            if (PaypalApi::isAlreadyCaptured($captureResponse)) {
                $getResponse = $api->getOrder($orderId);
                $orderJson = is_array($getResponse['json'] ?? null) ? $getResponse['json'] : [];
            } elseif (($captureResponse['status'] ?? 0) === PaypalApi::TRANSPORT_STATUS) {
                return PaymentVerificationResult::failed('Could not reach PayPal.');
            } elseif (($captureResponse['status'] ?? 0) >= 400) {
                $raw = PaypalApi::errorMessage($captureResponse, 'Payment was not completed.');
                $message = PaypalShopperPages::sanitizeMessage($raw);
                if ($this->manifest) {
                    PaypalLog::error($this->manifest, 'verify.capture', $raw.' | order='.$orderId);
                }

                return PaymentVerificationResult::failed($message);
            }

            $status = strtoupper((string) ($orderJson['status'] ?? ''));
        }

        if ($status !== 'COMPLETED') {
            $message = PaypalShopperPages::messageForOrderStatus($status);
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'verify.status', $message.' | order='.$orderId.' | status='.$status);
            }

            return PaymentVerificationResult::failed($message);
        }

        $bindingError = $this->assertOrderBoundToSession($orderJson, $session->token);
        if ($bindingError !== null) {
            return PaymentVerificationResult::failed($bindingError);
        }

        if ($intent === 'AUTHORIZE') {
            return $this->verifiedAuthorization($snapshot, $session, $orderId, $orderJson);
        }

        $capture = PaypalApi::primaryCapture($orderJson);
        if ($capture === null) {
            return PaymentVerificationResult::failed('Payment was not completed.');
        }

        $captureStatus = strtoupper((string) ($capture['status'] ?? ''));
        if ($captureStatus === 'PENDING') {
            // eCheck, review holds and similar: PayPal has not moved the money and may still deny it. The
            // PAYMENT.CAPTURE.COMPLETED webhook places the order once it has.
            return new PaymentVerificationResult(
                verified: false,
                status: PaymentCheckoutStatus::Processing,
                meta: ['paypal_order_id' => $orderId, 'capture_status' => $captureStatus],
                message: 'PayPal is still processing this payment. Your order will be placed as soon as PayPal completes it.',
            );
        }
        if ($captureStatus !== 'COMPLETED') {
            return PaymentVerificationResult::failed('Payment was not completed.');
        }

        $paidAmount = round((float) ($capture['amount']['value'] ?? 0), 2);
        $expected = round((float) $snapshot->captureAmount, 2);
        if (abs($paidAmount - $expected) > 0.001) {
            return PaymentVerificationResult::failed('Payment amount does not match the order total.');
        }

        $paidCurrency = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));
        $expectedCurrency = strtoupper($snapshot->currencyCode());
        if ($paidCurrency !== $expectedCurrency) {
            return PaymentVerificationResult::failed('Payment currency does not match the order.');
        }

        $captureId = trim((string) ($capture['id'] ?? ''));
        if ($captureId === '') {
            return PaymentVerificationResult::failed('Payment was not completed.');
        }

        $successStatus = PaypalSettings::normalizeOrderStatus(
            (string) ($this->values['success_status'] ?? 'processing')
        );

        $gatewayMeta = [
            'driver' => PaypalSettings::DRIVER,
            'paypal_order_id' => $orderId,
            'capture_id' => $captureId,
            'trans_status' => 'captured',
            'payer_email' => (string) data_get($orderJson, 'payer.email_address', ''),
            'payer_id' => (string) data_get($orderJson, 'payer.payer_id', ''),
            'currency' => $paidCurrency,
            'amount' => $paidAmount,
            'refunded_amount' => 0,
            'captured' => true,
            'preferred_order_status' => $successStatus,
        ] + PaypalOrderSync::feeMeta($capture) + $this->vaultAfterPayment($snapshot, $orderJson);

        $this->rememberSuccessfulPayment($session, $orderId, $gatewayMeta);

        if ($this->manifest) {
            PaypalLog::append(
                $this->manifest,
                'verify.capture | ok | order='.$orderId.' | capture='.$captureId
            );
        }

        return PaymentVerificationResult::paid(
            $orderId,
            [
                'paypal_order_id' => $orderId,
                'capture_id' => $captureId,
            ],
            ['gateway' => $gatewayMeta],
            $paidAmount,
            $paidCurrency,
        );
    }

    /**
     * AUTHORIZE intent: funds are held; the shop order is placed and the merchant captures later.
     *
     * @param  array<string, mixed>  $orderJson
     */
    protected function verifiedAuthorization(CheckoutSnapshot $snapshot, PaymentCheckout $session, string $orderId, array $orderJson): PaymentVerificationResult
    {
        $authorization = PaypalApi::primaryAuthorization($orderJson);
        if ($authorization === null) {
            return PaymentVerificationResult::failed('Payment was not completed.');
        }
        $authStatus = strtoupper((string) ($authorization['status'] ?? ''));
        if ($authStatus === 'PENDING') {
            return new PaymentVerificationResult(
                verified: false,
                status: PaymentCheckoutStatus::Processing,
                meta: ['paypal_order_id' => $orderId, 'authorization_status' => $authStatus],
                message: 'PayPal is still processing this payment. Your order will be placed as soon as PayPal approves it.',
            );
        }
        if ($authStatus !== 'CREATED') {
            return PaymentVerificationResult::failed('Payment was not completed.');
        }

        $amount = round((float) ($authorization['amount']['value'] ?? 0), 2);
        if (abs($amount - round((float) $snapshot->captureAmount, 2)) > 0.001) {
            return PaymentVerificationResult::failed('Payment amount does not match the order total.');
        }
        $currency = strtoupper((string) ($authorization['amount']['currency_code'] ?? ''));
        if ($currency !== strtoupper($snapshot->currencyCode())) {
            return PaymentVerificationResult::failed('Payment currency does not match the order.');
        }
        $authorizationId = trim((string) ($authorization['id'] ?? ''));
        if ($authorizationId === '') {
            return PaymentVerificationResult::failed('Payment was not completed.');
        }

        $created = strtotime((string) ($authorization['create_time'] ?? '')) ?: time();
        $gatewayMeta = [
            'driver' => PaypalSettings::DRIVER,
            'paypal_order_id' => $orderId,
            'authorization_id' => $authorizationId,
            'trans_status' => 'authorized',
            'authorization_status' => 'authorized',
            'captured' => false,
            // PayPal honours an authorization for 3 days and lets it be captured for up to 29 days.
            'honor_until' => gmdate('c', $created + 3 * 86400),
            'auth_expires_at' => (string) ($authorization['expiration_time'] ?? gmdate('c', $created + 29 * 86400)),
            'payer_email' => (string) data_get($orderJson, 'payer.email_address', ''),
            'payer_id' => (string) data_get($orderJson, 'payer.payer_id', ''),
            'currency' => $currency,
            'amount' => $amount,
            'refunded_amount' => 0,
            'preferred_order_status' => PaypalSettings::normalizeOrderStatus((string) ($this->values['success_status'] ?? 'processing')),
        ];

        $this->rememberSuccessfulPayment($session, $orderId, $gatewayMeta);
        if ($this->manifest) {
            PaypalLog::append($this->manifest, 'verify.authorize | ok | order='.$orderId.' | authorization='.$authorizationId);
        }

        $args = [
            $orderId,
            ['paypal_order_id' => $orderId, 'authorization_id' => $authorizationId],
            ['gateway' => $gatewayMeta],
            $amount,
            $currency,
        ];

        return method_exists(PaymentVerificationResult::class, 'authorized')
            ? PaymentVerificationResult::authorized(...$args)
            : PaymentVerificationResult::paid(...$args);
    }

    /**
     * Save the vaulted PayPal / card for renewals. Never fails the payment itself.
     *
     * @param  array<string, mixed>  $orderJson
     * @return array<string, mixed>  gateway meta about the saved method
     */
    protected function vaultAfterPayment(CheckoutSnapshot $snapshot, array $orderJson): array
    {
        try {
            if (! SavedPaymentMethods::mustSave($snapshot)) {
                return [];
            }
            $vaulted = PaypalVault::fromOrder($orderJson);
            if ($vaulted === null || $vaulted['token'] === '') {
                // PayPal may finish vaulting a moment later and send VAULT.PAYMENT-TOKEN.CREATED.
                return ['vault_pending' => true];
            }
            $saved = PaypalVault::remember((int) SavedPaymentMethods::customerIdFor($snapshot), $vaulted);
            if ($this->manifest) {
                PaypalLog::append($this->manifest, 'vault.save | '.($saved ? 'ok' : 'skipped').' | source='.$vaulted['source'].' | status='.$vaulted['status']);
            }

            return $saved ? ['vault_saved' => true, 'vault_source' => $vaulted['source']] : ['vault_pending' => true];
        } catch (\Throwable $e) {
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'vault.save', $e->getMessage());
            }

            return [];
        }
    }

    public function capture(Order $order, array $payload = []): PaymentCaptureResult
    {
        return PaymentCaptureResult::failed('PayPal uses payment-first checkout. Complete payment before the shop order is created.');
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     * @return array{ok: bool, order_number?: string, payment_status?: string, message?: string}
     */
    public function handleWebhook(string $body, array $headers = []): array
    {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return ['ok' => false, 'message' => 'PayPal is not configured.'];
        }

        $webhookId = trim((string) ($this->values['webhook_id'] ?? ''));
        if ($webhookId === '') {
            return ['ok' => false, 'message' => 'PayPal Webhook ID is not configured.'];
        }

        $transmission = PaypalWebhook::transmissionHeaders($headers);
        foreach (['transmission_id', 'transmission_time', 'transmission_sig', 'cert_url', 'auth_algo'] as $key) {
            if ($transmission[$key] === '') {
                return ['ok' => false, 'message' => 'Missing PayPal webhook signature headers.'];
            }
        }

        if (! PaypalWebhook::certUrlAllowed($transmission['cert_url'])) {
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'webhook.cert', 'Rejected cert URL host.');
            }

            return ['ok' => false, 'message' => 'Invalid PayPal certificate URL.'];
        }

        $event = json_decode($body, true);
        if (! is_array($event)) {
            return ['ok' => false, 'message' => 'Invalid JSON.'];
        }

        $api = new PaypalApi($this->http, $this->values);
        $verify = $api->verifyWebhookSignature([
            'auth_algo' => $transmission['auth_algo'],
            'cert_url' => $transmission['cert_url'],
            'transmission_id' => $transmission['transmission_id'],
            'transmission_sig' => $transmission['transmission_sig'],
            'transmission_time' => $transmission['transmission_time'],
            'webhook_id' => $webhookId,
            'webhook_event' => $event,
        ]);
        $verifyJson = is_array($verify['json'] ?? null) ? $verify['json'] : [];
        $verificationStatus = strtoupper((string) ($verifyJson['verification_status'] ?? ''));

        if (($verify['status'] ?? 0) >= 400 || $verificationStatus !== 'SUCCESS') {
            if ($this->manifest) {
                PaypalLog::error(
                    $this->manifest,
                    'webhook.signature',
                    'Invalid PayPal webhook signature | status='.$verificationStatus
                );
            }

            return ['ok' => false, 'message' => 'Invalid PayPal webhook signature.'];
        }

        $eventType = PaypalWebhook::eventType($event);
        if ($eventType === '') {
            return ['ok' => true, 'message' => 'Ignored empty event type'];
        }

        if (PaypalWebhook::isExcludedEvent($eventType)) {
            return ['ok' => true, 'message' => 'Ignored '.$eventType.' (out of scope)'];
        }

        $resource = PaypalWebhook::resource($event);

        return match ($eventType) {
            'PAYMENT.CAPTURE.COMPLETED' => $this->handleCaptureCompleted($resource, $eventType),
            'PAYMENT.AUTHORIZATION.CREATED' => $this->handleAuthorizationCreated($resource, $eventType),
            'PAYMENT.AUTHORIZATION.VOIDED' => $this->handleAuthorizationVoided($resource, $eventType),
            'CHECKOUT.ORDER.APPROVED' => $this->handleOrderApproved($resource, $eventType),
            'PAYMENT.CAPTURE.DENIED',
            'PAYMENT.CAPTURE.DECLINED' => $this->handleCaptureFailed($resource, $eventType),
            'PAYMENT.CAPTURE.REFUNDED' => $this->handleCaptureRefunded($resource, $eventType, false),
            'PAYMENT.CAPTURE.REVERSED' => $this->handleCaptureRefunded($resource, $eventType, true),
            'VAULT.PAYMENT-TOKEN.CREATED' => $this->handleVaultTokenCreated($resource, $eventType),
            'VAULT.PAYMENT-TOKEN.DELETED' => $this->handleVaultTokenDeleted($resource, $eventType),
            'CUSTOMER.DISPUTE.CREATED',
            'CUSTOMER.DISPUTE.UPDATED',
            'CUSTOMER.DISPUTE.RESOLVED' => $this->handleDispute($resource, $eventType),
            default => ['ok' => true, 'message' => 'Ignored '.$eventType],
        };
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleCaptureCompleted(array $resource, string $eventType): array
    {
        $captureId = PaypalWebhook::captureId($resource);
        $paypalOrderId = PaypalWebhook::paypalOrderId($resource);

        $finalized = $this->finalizeSessionFromWebhook($resource);
        if ($finalized !== null) {
            return $finalized;
        }

        $order = ($captureId !== '' ? PaypalOrderSync::orderFromCaptureId($captureId) : null)
            ?? ($paypalOrderId !== '' ? PaypalOrderSync::orderFromPaypalOrderId($paypalOrderId) : null);

        if (! $order) {
            return ['ok' => true, 'message' => 'No checkout session or order for '.$eventType];
        }

        // Authorization capture or renewal that PayPal held as PENDING: now paid.
        if (! in_array((string) $order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
            $paid = PaypalOrderSync::markPaidFromCapture($order, $resource);
            if ($this->manifest) {
                PaypalLog::append($this->manifest, 'webhook.'.$eventType.' | order='.$order->number.' | marked_paid='.($paid ? 'yes' : 'no'));
            }

            return ['ok' => true, 'order_number' => $order->number, 'payment_status' => $paid ? 'paid' : (string) $order->payment_status, 'message' => $eventType];
        }

        if (! in_array((string) data_get($order->payment_details, 'gateway.trans_status'), ['refunded', 'reversed'], true)) {
            PaypalOrderSync::mergeGateway($order, array_filter([
                'capture_id' => $captureId !== '' ? $captureId : null,
                'paypal_order_id' => $paypalOrderId !== '' ? $paypalOrderId : null,
                'trans_status' => 'captured',
                'captured' => true,
            ]) + PaypalOrderSync::feeMeta($resource));
        }

        if ($this->manifest) {
            PaypalLog::append(
                $this->manifest,
                'webhook.'.$eventType.' | order='.$order->number
                    .($captureId !== '' ? ' | capture='.$captureId : '')
            );
        }

        return [
            'ok' => true,
            'order_number' => $order->number,
            'payment_status' => 'paid',
            'message' => $eventType,
        ];
    }

    /**
     * Place the shop order when the shopper never came back from PayPal (closed tab, lost connection).
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>|null  null when no unfinished checkout session matches
     */
    protected function finalizeSessionFromWebhook(array $resource): ?array
    {
        $paypalOrderId = PaypalWebhook::paypalOrderId($resource);
        $sessionToken = PaypalWebhook::sessionToken($resource);

        if ($sessionToken !== '') {
            $session = PaymentCheckout::query()
                ->where('token', $sessionToken)
                ->where('driver', PaypalSettings::DRIVER)
                ->first();
            if ($session && ! $session->isFulfilled()) {
                return $this->finalizePaymentCheckoutSession($sessionToken, array_filter([
                    'paypal_order_id' => $paypalOrderId !== '' ? $paypalOrderId : ($session->provider_reference ?: null),
                    'token' => $paypalOrderId !== '' ? $paypalOrderId : null,
                ]));
            }
        }

        if ($paypalOrderId !== '') {
            $session = PaymentCheckout::query()
                ->where('driver', PaypalSettings::DRIVER)
                ->where(function ($q) use ($paypalOrderId) {
                    $q->where('provider_reference', $paypalOrderId)
                        ->orWhere('meta->paypal->paypal_order_id', $paypalOrderId);
                })
                ->orderByDesc('id')
                ->first();
            if ($session && ! $session->isFulfilled()) {
                return $this->finalizePaymentCheckoutSession($session->token, [
                    'paypal_order_id' => $paypalOrderId,
                    'token' => $paypalOrderId,
                ]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleAuthorizationCreated(array $resource, string $eventType): array
    {
        $finalized = $this->finalizeSessionFromWebhook($resource);

        return $finalized ?? ['ok' => true, 'message' => 'Acknowledged '.$eventType];
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleAuthorizationVoided(array $resource, string $eventType): array
    {
        $order = PaypalOrderSync::orderFromAuthorizationId(trim((string) ($resource['id'] ?? '')));
        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for '.$eventType];
        }
        if (data_get($order->payment_details, 'gateway.authorization_status') !== 'voided') {
            PaypalOrderSync::writeTrusted(
                $order,
                ['trans_status' => 'voided', 'authorization_status' => 'voided', 'captured' => false],
                $order->payment_status === 'authorized' ? ['payment_status' => 'voided', 'amount_paid' => 0] : [],
            );
            PaypalOrderSync::note($order, 'PayPal authorization voided (it expired or was voided in PayPal). No money was taken.');
        }

        return ['ok' => true, 'order_number' => $order->number, 'message' => $eventType];
    }

    /**
     * Approved but not yet captured — wait for capture/return; do not create an order.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleOrderApproved(array $resource, string $eventType): array
    {
        $paypalOrderId = PaypalWebhook::paypalOrderId($resource);
        if ($this->manifest && $paypalOrderId !== '') {
            PaypalLog::append($this->manifest, 'webhook.'.$eventType.' | order='.$paypalOrderId.' | awaiting capture');
        }

        return ['ok' => true, 'message' => 'Acknowledged '.$eventType];
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleCaptureFailed(array $resource, string $eventType): array
    {
        $sessionToken = PaypalWebhook::sessionToken($resource);
        $paypalOrderId = PaypalWebhook::paypalOrderId($resource);

        $session = null;
        if ($sessionToken !== '') {
            $session = PaymentCheckout::query()
                ->where('token', $sessionToken)
                ->where('driver', PaypalSettings::DRIVER)
                ->first();
        }
        if (! $session && $paypalOrderId !== '') {
            $session = PaymentCheckout::query()
                ->where('driver', PaypalSettings::DRIVER)
                ->where('provider_reference', $paypalOrderId)
                ->orderByDesc('id')
                ->first();
        }

        if ($session && ! $session->isFulfilled()) {
            $session->update(['status' => PaymentCheckoutStatus::Failed->value]);
        }

        // A denied capture on an order the shop already holds as paid (for example one placed on a PENDING capture):
        // never leave it paid.
        $captureId = PaypalWebhook::captureId($resource);
        $order = ($captureId !== '' ? PaypalOrderSync::orderFromCaptureId($captureId) : null)
            ?? ($paypalOrderId !== '' ? PaypalOrderSync::orderFromPaypalOrderId($paypalOrderId) : null);
        if ($order && in_array($order->payment_status, ['paid', 'pending', 'partial'], true)) {
            $wasPaid = $order->payment_status === 'paid';
            $details = is_array($order->payment_details) ? $order->payment_details : [];
            $details['gateway'] = array_merge((array) ($details['gateway'] ?? []), [
                'trans_status' => 'denied',
                'payment_review' => $wasPaid ? 'denied_after_paid' : 'denied',
            ]);
            // payment_status is not mass assignable on Order.
            $order->forceFill(['payment_status' => 'failed', 'payment_details' => $details])->save();
            $order->statusHistories()->create([
                'status' => $order->fresh()->status,
                'comment' => 'PayPal '.$eventType.($wasPaid ? ': the payment was reversed after the order was marked paid. Do not ship this order.' : '.'),
            ]);
        }

        if ($this->manifest) {
            PaypalLog::error(
                $this->manifest,
                'webhook.'.$eventType,
                'Capture failed'
                    .($paypalOrderId !== '' ? ' | order='.$paypalOrderId : '')
            );
        }

        return ['ok' => true, 'message' => $eventType];
    }

    /**
     * PAYMENT.CAPTURE.REFUNDED / REVERSED: refunds made in the PayPal account (or reversals) reach the shop order.
     * Refunds the shop made itself carry their id in gateway.refund_ids and are not counted again.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleCaptureRefunded(array $resource, string $eventType, bool $reversal): array
    {
        $captureId = PaypalWebhook::captureIdFromRefund($resource);
        $refund = $resource;
        if ($captureId === '' && $reversal) {
            // Some reversals arrive as the capture itself (status REVERSED): treat as a full reversal.
            $captureId = trim((string) ($resource['id'] ?? ''));
            $refund = [
                'id' => 'reversal-'.$captureId,
                'status' => 'COMPLETED',
                'amount' => $resource['amount'] ?? [],
            ];
        }
        $order = $captureId !== '' ? PaypalOrderSync::orderFromCaptureId($captureId) : null;
        if (! $order) {
            $paypalOrderId = PaypalWebhook::paypalOrderId($resource);
            $order = $paypalOrderId !== '' ? PaypalOrderSync::orderFromPaypalOrderId($paypalOrderId) : null;
        }

        if (! $order) {
            return ['ok' => true, 'message' => 'Order not found for '.$eventType];
        }

        $result = PaypalOrderSync::recordExternalRefund($order, $refund, $reversal);

        if ($this->manifest) {
            PaypalLog::append(
                $this->manifest,
                'webhook.'.$eventType.' | order='.$order->number.' | '.$result['message']
            );
        }

        return [
            'ok' => true,
            'order_number' => $order->number,
            'message' => $eventType.': '.$result['message'],
        ];
    }

    /**
     * Vaulting finished after the payment (token status was APPROVED in the capture response).
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleVaultTokenCreated(array $resource, string $eventType): array
    {
        $vaulted = PaypalVault::fromTokenResource($resource);
        $paypalOrderId = trim((string) data_get($resource, 'metadata.order_id', ''));
        if ($vaulted === null || $paypalOrderId === '') {
            return ['ok' => true, 'message' => 'Ignored '.$eventType.' (no order reference)'];
        }

        $order = PaypalOrderSync::orderFromPaypalOrderId($paypalOrderId);
        if (! $order) {
            $session = PaymentCheckout::query()
                ->where('driver', PaypalSettings::DRIVER)
                ->where('provider_reference', $paypalOrderId)
                ->first();
            if ($session && ! $session->isFulfilled()) {
                // The shop order is not placed yet: answer non-2xx so PayPal sends this event again later.
                return ['ok' => false, 'message' => 'Order not placed yet; retry later.'];
            }

            return ['ok' => true, 'message' => 'Order not found for '.$eventType];
        }

        if (! $order->customer_id || ! SavedPaymentMethods::orderHasSubscription($order)) {
            return ['ok' => true, 'message' => 'Ignored '.$eventType.' (nothing to renew)'];
        }

        $saved = PaypalVault::remember((int) $order->customer_id, $vaulted);
        if ($saved) {
            PaypalOrderSync::mergeGateway($order, ['vault_saved' => true, 'vault_pending' => false, 'vault_source' => $vaulted['source']]);
        }
        if ($this->manifest) {
            PaypalLog::append($this->manifest, 'webhook.'.$eventType.' | order='.$order->number.' | saved='.($saved ? 'yes' : 'no'));
        }

        return ['ok' => true, 'order_number' => $order->number, 'message' => $eventType];
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleVaultTokenDeleted(array $resource, string $eventType): array
    {
        $count = PaypalVault::revokeToken(trim((string) ($resource['id'] ?? '')));
        if ($this->manifest) {
            PaypalLog::append($this->manifest, 'webhook.'.$eventType.' | revoked='.$count);
        }

        return ['ok' => true, 'message' => $eventType.': revoked '.$count];
    }

    /**
     * CUSTOMER.DISPUTE.*: flag the order (gateway.dispute) and add a history note.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    protected function handleDispute(array $resource, string $eventType): array
    {
        $dispute = array_filter([
            'id' => trim((string) ($resource['dispute_id'] ?? $resource['id'] ?? '')),
            'status' => strtolower((string) ($resource['status'] ?? '')),
            'reason' => strtolower((string) ($resource['reason'] ?? '')),
            'amount' => is_numeric(data_get($resource, 'dispute_amount.value')) ? round((float) data_get($resource, 'dispute_amount.value'), 2) : null,
            'currency' => (string) data_get($resource, 'dispute_amount.currency_code', ''),
            'stage' => strtolower((string) ($resource['dispute_life_cycle_stage'] ?? '')),
            'outcome' => strtolower((string) data_get($resource, 'dispute_outcome.outcome_code', '')),
            'updated_at' => (string) ($resource['update_time'] ?? gmdate('c')),
        ], static fn ($v) => $v !== null && $v !== '');

        $numbers = [];
        foreach (PaypalWebhook::disputedCaptureIds($resource) as $captureId) {
            $order = PaypalOrderSync::orderFromCaptureId($captureId);
            if (! $order) {
                continue;
            }
            $previous = data_get($order->payment_details, 'gateway.dispute');
            $previousStatus = is_array($previous) ? (string) ($previous['status'] ?? '') : '';
            PaypalOrderSync::mergeGateway($order, ['dispute' => $dispute]);

            $amount = isset($dispute['amount']) ? number_format((float) $dispute['amount'], 2, '.', '').' '.($dispute['currency'] ?? '') : '';
            $note = match ($eventType) {
                'CUSTOMER.DISPUTE.CREATED' => 'PayPal dispute opened'.($amount !== '' ? ' for '.$amount : '')
                    .(isset($dispute['reason']) ? ' (reason: '.str_replace('_', ' ', $dispute['reason']).')' : '')
                    .'. Respond in the PayPal Resolution Center; hold shipping until it is settled.',
                'CUSTOMER.DISPUTE.RESOLVED' => 'PayPal dispute resolved'
                    .(isset($dispute['outcome']) ? ': '.str_replace('_', ' ', $dispute['outcome']) : '').'.',
                default => ($previousStatus !== ($dispute['status'] ?? ''))
                    ? 'PayPal dispute updated: '.str_replace('_', ' ', (string) ($dispute['status'] ?? 'updated')).'.'
                    : '',
            };
            if ($note !== '') {
                PaypalOrderSync::note($order, $note);
            }
            $numbers[] = $order->number;
        }

        if ($this->manifest) {
            PaypalLog::append($this->manifest, 'webhook.'.$eventType.' | dispute='.($dispute['id'] ?? '').' | orders='.implode(',', $numbers));
        }

        return ['ok' => true, 'order_number' => $numbers[0] ?? null, 'message' => $eventType];
    }

    /**
     * @param  array<string, mixed>  $paymentProof
     * @return array<string, mixed>
     */
    protected function finalizePaymentCheckoutSession(string $sessionToken, array $paymentProof): array
    {
        try {
            $result = app(PaymentCheckoutService::class)->finalize($sessionToken, $paymentProof);

            return [
                'ok' => true,
                'order_number' => $result['order']?->number,
                'payment_status' => 'paid',
            ];
        } catch (\Throwable $e) {
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'webhook.finalize', $e->getMessage());
            }

            return ['ok' => false, 'message' => PaypalShopperPages::sanitizeMessage($e->getMessage() ?: 'Could not finalize payment.')];
        }
    }

    public function refund(Order $order, float $amount, array $payload = []): PaymentCaptureResult
    {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return PaymentCaptureResult::failed('PayPal is not configured.');
        }

        if (data_get($order->payment_details, 'gateway.driver') !== PaypalSettings::DRIVER) {
            return PaymentCaptureResult::failed('This order was not paid with PayPal.');
        }

        $captureId = trim((string) data_get($order->payment_details, 'gateway.capture_id', ''));
        if ($captureId === '') {
            return PaymentCaptureResult::failed(
                data_get($order->payment_details, 'gateway.authorization_status') === 'authorized'
                    ? 'This PayPal payment is only authorized. Capture it first, or void the authorization instead of refunding.'
                    : 'This order has no PayPal capture to refund.'
            );
        }
        if (! data_get($order->payment_details, 'gateway.captured', true)
            && data_get($order->payment_details, 'gateway.trans_status') === 'pending') {
            return PaymentCaptureResult::failed('PayPal has not completed this payment yet, so it cannot be refunded.');
        }

        $amount = round($amount, 2);
        if ($amount <= 0) {
            return PaymentCaptureResult::failed('Refund amount must be greater than zero.');
        }

        $already = round((float) data_get($order->payment_details, 'gateway.refunded_amount', 0), 2);
        $orderTotal = round((float) (
            data_get($order->payment_details, 'gateway.amount') ?: $order->grand_total
        ), 2);
        $remaining = round(max(0, $orderTotal - $already), 2);

        if ($remaining <= 0.009) {
            return PaymentCaptureResult::failed('This PayPal payment has already been refunded in full.');
        }

        if ($amount > $remaining + 0.009) {
            return PaymentCaptureResult::failed(
                'Refund amount exceeds the refundable balance ('.number_format($remaining, 2, '.', '').').'
            );
        }

        $currency = strtoupper((string) (
            data_get($order->payment_details, 'gateway.currency')
            ?: $order->currency_code
            ?: 'USD'
        ));

        $refundIds = array_values(array_map('strval', (array) data_get($order->payment_details, 'gateway.refund_ids', [])));
        $api = new PaypalApi($this->http, $this->values);
        $body = [
            'amount' => [
                'currency_code' => $currency,
                'value' => number_format($amount, 2, '.', ''),
            ],
            'note_to_payer' => mb_substr('Refund for order '.$order->number, 0, 255),
        ];
        // The refund number keeps two equal partial refunds apart while a retry of the same one stays idempotent.
        $response = $api->refundCapture(
            $captureId,
            $body,
            'refund-'.$order->number.'-'.(count($refundIds) + 1).'-'.number_format($amount, 2, '', '')
        );
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];

        if (($response['status'] ?? 0) >= 400) {
            $message = PaypalApi::errorMessage($response, 'PayPal refund failed.');
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'refund', $message.' | capture='.$captureId);
            }

            return PaymentCaptureResult::failed($message, ['paypal' => $json]);
        }

        $refundId = trim((string) ($json['id'] ?? ''));
        $refundStatus = strtoupper((string) ($json['status'] ?? ''));
        if ($refundStatus === 'CANCELLED' || $refundStatus === 'FAILED') {
            return PaymentCaptureResult::failed('PayPal did not complete the refund ('.$refundStatus.').');
        }

        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $details['gateway'] = is_array($details['gateway'] ?? null) ? $details['gateway'] : [];
        $details['gateway']['refunded_amount'] = round($already + $amount, 2);
        $details['gateway']['last_refund_id'] = $refundId !== '' ? $refundId : null;
        if ($refundId !== '') {
            $refundIds[] = $refundId;
            $details['gateway']['refund_ids'] = array_values(array_unique($refundIds));
        }
        if (round((float) $details['gateway']['refunded_amount'], 2) + 0.009 >= $orderTotal) {
            $details['gateway']['trans_status'] = 'refunded';
        }
        $order->update(['payment_details' => $details]);

        if ($this->manifest) {
            PaypalLog::append(
                $this->manifest,
                'refund | ok | capture='.$captureId.' | amount='.number_format($amount, 2, '.', '')
                    .' | refund='.$refundId.' | status='.$refundStatus
            );
        }

        return PaymentCaptureResult::paid([
            'refund_id' => $refundId !== '' ? $refundId : null,
            'capture_id' => $captureId,
            'amount' => $amount,
            'refund_status' => $refundStatus,
        ]);
    }

    /**
     * Capture a held authorization (admin "Capture" on the order). Core calls this while authorization_status is
     * "authorized".
     */
    public function captureAuthorizedPayment(Order $order): PaymentCaptureResult
    {
        $gateway = is_array(data_get($order->payment_details, 'gateway')) ? data_get($order->payment_details, 'gateway') : [];
        if (($gateway['driver'] ?? '') !== PaypalSettings::DRIVER) {
            return PaymentCaptureResult::failed('This order was not paid with PayPal.');
        }
        if (! empty($gateway['captured']) || ($gateway['authorization_status'] ?? '') === 'captured') {
            return PaymentCaptureResult::paid(['idempotent' => true, 'capture_id' => $gateway['capture_id'] ?? null]);
        }
        $authorizationId = trim((string) ($gateway['authorization_id'] ?? ''));
        if ($authorizationId === '' || ($gateway['authorization_status'] ?? '') !== 'authorized') {
            return PaymentCaptureResult::failed('This order has no PayPal authorization waiting to be captured.');
        }

        $amount = round((float) (($gateway['amount'] ?? 0) ?: $order->grand_total), 2);
        $currency = strtoupper((string) (($gateway['currency'] ?? '') ?: $order->currency_code ?: 'USD'));
        $api = new PaypalApi($this->http, $this->values);
        $response = $api->captureAuthorization($authorizationId, [
            'amount' => ['currency_code' => $currency, 'value' => number_format($amount, 2, '.', '')],
            'final_capture' => true,
            'note_to_payer' => mb_substr('Order '.$order->number, 0, 255),
        ], 'authcap-'.$order->number);
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];

        if (($response['status'] ?? 0) >= 400) {
            $issues = PaypalApi::errorIssues($response);
            $message = in_array('AUTHORIZATION_EXPIRED', $issues, true)
                ? 'This PayPal authorization has expired (PayPal allows capture for up to 29 days). Ask the customer to pay again.'
                : (in_array('AUTHORIZATION_VOIDED', $issues, true)
                    ? 'This PayPal authorization was voided and can no longer be captured.'
                    : PaypalApi::errorMessage($response, 'PayPal could not capture this authorization.'));
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'authorization.capture', $message, $order, $authorizationId);
            }
            if (in_array('AUTHORIZATION_EXPIRED', $issues, true) || in_array('AUTHORIZATION_VOIDED', $issues, true)) {
                PaypalOrderSync::mergeGateway($order, ['authorization_status' => in_array('AUTHORIZATION_EXPIRED', $issues, true) ? 'expired' : 'voided']);
            }

            return PaymentCaptureResult::failed($message);
        }

        $captureId = trim((string) ($json['id'] ?? ''));
        $status = strtoupper((string) ($json['status'] ?? ''));
        if ($captureId === '' || ! in_array($status, ['COMPLETED', 'PENDING'], true)) {
            return PaymentCaptureResult::failed('PayPal did not complete the capture ('.($status ?: 'unknown').').');
        }

        $patch = [
            'capture_id' => $captureId,
            'authorization_status' => 'captured',
            'captured_at' => gmdate('c'),
        ] + PaypalOrderSync::feeMeta($json);

        if ($status === 'COMPLETED') {
            PaypalOrderSync::writeTrusted($order, $patch + ['trans_status' => 'captured', 'captured' => true], [
                'payment_status' => 'paid',
                'amount_paid' => $order->grand_total,
                'amount_due' => 0,
            ]);
            PaypalOrderSync::note($order, 'PayPal payment captured: '.number_format($amount, 2, '.', '').' '.$currency.' (capture '.$captureId.').');
        } else {
            PaypalOrderSync::writeTrusted($order, $patch + ['trans_status' => 'pending', 'captured' => false], ['payment_status' => 'pending']);
            PaypalOrderSync::note($order, 'PayPal accepted the capture but is reviewing it (capture '.$captureId.'). The order becomes paid when PayPal completes it.');
        }
        if ($this->manifest) {
            PaypalLog::append($this->manifest, 'authorization.capture | ok | order='.$order->number.' | capture='.$captureId.' | status='.$status);
        }

        return $status === 'COMPLETED'
            ? PaymentCaptureResult::paid(['capture_id' => $captureId])
            : PaymentCaptureResult::pending(['capture_id' => $captureId]);
    }

    /**
     * Release a held authorization (order cancelled, or admin "Void").
     */
    public function voidAuthorization(Order $order): PaymentCaptureResult
    {
        $gateway = is_array(data_get($order->payment_details, 'gateway')) ? data_get($order->payment_details, 'gateway') : [];
        if (($gateway['driver'] ?? '') !== PaypalSettings::DRIVER) {
            return PaymentCaptureResult::failed('This order was not paid with PayPal.');
        }
        if (($gateway['authorization_status'] ?? '') === 'voided') {
            return PaymentCaptureResult::paid(['idempotent' => true]);
        }
        $authorizationId = trim((string) ($gateway['authorization_id'] ?? ''));
        if ($authorizationId === '' || ($gateway['authorization_status'] ?? '') !== 'authorized' || ! empty($gateway['captured'])) {
            return PaymentCaptureResult::failed('This order has no open PayPal authorization to void.');
        }

        $api = new PaypalApi($this->http, $this->values);
        $response = $api->voidAuthorization($authorizationId, 'void-'.$order->number);
        $issues = PaypalApi::errorIssues($response);
        $alreadyVoided = in_array('AUTHORIZATION_ALREADY_VOIDED', $issues, true) || in_array('AUTHORIZATION_VOIDED', $issues, true);
        if (($response['status'] ?? 0) >= 400 && ! $alreadyVoided) {
            $message = PaypalApi::errorMessage($response, 'PayPal could not void this authorization.');
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'authorization.void', $message, $order, $authorizationId);
            }
            PaypalOrderSync::note($order, 'Could not void the PayPal authorization: '.$message.' Void it in your PayPal account.');

            return PaymentCaptureResult::failed($message);
        }

        PaypalOrderSync::writeTrusted(
            $order,
            ['trans_status' => 'voided', 'authorization_status' => 'voided', 'captured' => false],
            in_array((string) $order->payment_status, ['authorized', 'pending'], true) ? ['payment_status' => 'voided', 'amount_paid' => 0] : [],
        );
        PaypalOrderSync::note($order, 'PayPal authorization voided. The held funds were released to the customer.');
        if ($this->manifest) {
            PaypalLog::append($this->manifest, 'authorization.void | ok | order='.$order->number);
        }

        return PaymentCaptureResult::paid(['voided' => true]);
    }

    /**
     * Renewal: charge a vaulted PayPal wallet / card without the customer present.
     *
     * @param  array<string, mixed>  $payload
     */
    public function chargeStored(Order $order, string $reference, array $payload = []): SavedChargeResult
    {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return SavedChargeResult::failed('PayPal is not configured.');
        }
        [$source, $token] = PaypalVault::parse($reference);
        if ($token === '') {
            return SavedChargeResult::failed('The saved PayPal payment method is not usable.');
        }

        $amount = round((float) ($payload['amount'] ?? $order->grand_total), 2);
        $currency = strtoupper((string) (($payload['currency'] ?? '') ?: $order->currency_code ?: 'USD'));
        if ($amount <= 0) {
            return SavedChargeResult::failed('Renewal total must be greater than zero.');
        }
        $key = trim((string) ($payload['idempotency_key'] ?? '')) ?: 'renewal-'.$order->number;
        $api = new PaypalApi($this->http, $this->values);

        // A previous attempt for this order is still with PayPal: check it instead of charging again.
        $previousCapture = trim((string) data_get($order->payment_details, 'gateway.capture_id', ''));
        if ($previousCapture !== '' && data_get($order->payment_details, 'gateway.trans_status') === 'pending') {
            $check = $api->getCapture($previousCapture);
            $captureJson = is_array($check['json'] ?? null) ? $check['json'] : [];
            if (strtoupper((string) ($captureJson['status'] ?? '')) === 'COMPLETED') {
                PaypalOrderSync::mergeGateway($order, ['trans_status' => 'captured', 'captured' => true] + PaypalOrderSync::feeMeta($captureJson));

                return SavedChargeResult::paid(['driver' => PaypalSettings::DRIVER, 'capture_id' => $previousCapture]);
            }
            if (strtoupper((string) ($captureJson['status'] ?? '')) === 'PENDING') {
                return SavedChargeResult::failed('PayPal is still reviewing the previous renewal payment.');
            }
        }

        $paymentSource = match ($source) {
            'card' => ['card' => [
                'vault_id' => $token,
                'stored_credential' => [
                    'payment_initiator' => 'MERCHANT',
                    'payment_type' => 'RECURRING',
                    'usage' => 'SUBSEQUENT',
                ],
            ]],
            'venmo' => ['venmo' => ['vault_id' => $token]],
            default => ['paypal' => ['vault_id' => $token]],
        };
        $body = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => mb_substr('order-'.$order->number, 0, 256),
                'custom_id' => mb_substr('order:'.$order->number, 0, 127),
                'description' => mb_substr('Subscription renewal, order '.$order->number, 0, 127),
                'amount' => ['currency_code' => $currency, 'value' => number_format($amount, 2, '.', '')],
            ]],
            'payment_source' => $paymentSource,
        ];

        $response = $api->createOrder($body, 'charge-'.$key);
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        if (($response['status'] ?? 0) >= 400) {
            $message = PaypalApi::errorMessage($response, 'PayPal declined the renewal payment.');
            if ($this->manifest) {
                PaypalLog::error($this->manifest, 'renewal.charge', $message, $order);
            }

            return SavedChargeResult::failed(PaypalShopperPages::sanitizeMessage($message));
        }

        $paypalOrderId = trim((string) ($json['id'] ?? ''));
        $status = strtoupper((string) ($json['status'] ?? ''));
        if ($status === 'PAYER_ACTION_REQUIRED') {
            $link = PaypalApi::approveUrl($json);
            PaypalOrderSync::mergeGateway($order, ['paypal_order_id' => $paypalOrderId, 'trans_status' => 'payer_action_required', 'renewal' => true]);

            return SavedChargeResult::requiresAction($link, ['driver' => PaypalSettings::DRIVER, 'paypal_order_id' => $paypalOrderId]);
        }
        if (in_array($status, ['CREATED', 'APPROVED'], true) && $paypalOrderId !== '') {
            $captureResponse = $api->captureOrder($paypalOrderId, 'capture-'.$key);
            if (($captureResponse['status'] ?? 0) >= 400 && ! PaypalApi::isAlreadyCaptured($captureResponse)) {
                $message = PaypalApi::errorMessage($captureResponse, 'PayPal declined the renewal payment.');
                if ($this->manifest) {
                    PaypalLog::error($this->manifest, 'renewal.capture', $message, $order, $paypalOrderId);
                }

                return SavedChargeResult::failed(PaypalShopperPages::sanitizeMessage($message));
            }
            if (is_array($captureResponse['json'] ?? null) && isset($captureResponse['json']['status'])) {
                $json = $captureResponse['json'];
            } else {
                $fresh = $api->getOrder($paypalOrderId);
                $json = is_array($fresh['json'] ?? null) ? $fresh['json'] : [];
            }
            $status = strtoupper((string) ($json['status'] ?? ''));
        }

        $capture = PaypalApi::primaryCapture($json);
        $captureStatus = strtoupper((string) ($capture['status'] ?? ''));
        $captureId = trim((string) ($capture['id'] ?? ''));
        $paidAmount = round((float) ($capture['amount']['value'] ?? 0), 2);
        $paidCurrency = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));

        $gatewayMeta = array_filter([
            'paypal_order_id' => $paypalOrderId,
            'capture_id' => $captureId,
            'currency' => $paidCurrency ?: $currency,
            'amount' => $paidAmount ?: $amount,
            'refunded_amount' => 0,
            'renewal' => true,
            'vault_source' => $source,
            'payer_email' => (string) data_get($json, 'payment_source.paypal.email_address', ''),
        ], static fn ($v) => $v !== '' && $v !== null) + PaypalOrderSync::feeMeta($capture ?? []);

        if ($status === 'COMPLETED' && $captureStatus === 'COMPLETED' && $captureId !== '') {
            if (abs($paidAmount - $amount) > 0.009 || $paidCurrency !== $currency) {
                if ($this->manifest) {
                    PaypalLog::error($this->manifest, 'renewal.amount', 'Captured amount differs from the renewal total', $order, $captureId);
                }
                PaypalOrderSync::mergeGateway($order, $gatewayMeta + ['trans_status' => 'amount_mismatch', 'captured' => true]);

                return SavedChargeResult::failed('PayPal charged a different amount than the renewal total. Check the order.');
            }
            PaypalOrderSync::mergeGateway($order, $gatewayMeta + ['trans_status' => 'captured', 'captured' => true]);
            if ($this->manifest) {
                PaypalLog::append($this->manifest, 'renewal.charge | ok | order='.$order->number.' | capture='.$captureId);
            }

            return SavedChargeResult::paid(['driver' => PaypalSettings::DRIVER, 'paypal_order_id' => $paypalOrderId, 'capture_id' => $captureId]);
        }

        if ($captureStatus === 'PENDING' && $captureId !== '') {
            // Money not moved yet: the PAYMENT.CAPTURE.COMPLETED webhook marks the renewal order paid.
            PaypalOrderSync::mergeGateway($order, $gatewayMeta + ['trans_status' => 'pending', 'captured' => false]);

            $message = 'PayPal is reviewing this renewal payment. The order is marked paid once PayPal completes it.';
            $meta = ['driver' => PaypalSettings::DRIVER, 'paypal_order_id' => $paypalOrderId, 'capture_id' => $captureId];

            // Newer cores keep the subscription active while PayPal reviews; older ones only know paid/failed.
            return method_exists(SavedChargeResult::class, 'pending')
                ? SavedChargeResult::pending($message, $meta)
                : SavedChargeResult::failed($message, $meta);
        }

        if ($this->manifest) {
            PaypalLog::error($this->manifest, 'renewal.charge', 'Unexpected status '.$status.'/'.$captureStatus, $order, $paypalOrderId);
        }

        return SavedChargeResult::failed('PayPal did not complete the renewal payment.');
    }

    public function storedReferenceIsUsable(?string $reference): bool
    {
        [, $token] = PaypalVault::parse($reference);
        if ($token === '') {
            return false;
        }
        if (! PaypalSettings::credentialsReady($this->values)) {
            // Cannot ask PayPal; do not revoke on configuration problems.
            return true;
        }
        $response = (new PaypalApi($this->http, $this->values))->getPaymentToken($token);
        $status = (int) ($response['status'] ?? 0);

        // Only a definite "gone" revokes; network trouble or rate limits keep the method.
        return ! in_array($status, [404, 410], true);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    protected function redirectToApprove(PaymentCheckout $session, string $orderId, string $approveUrl, array $plan = []): PaymentCheckoutResult
    {
        $this->storeSessionOrder($session, $orderId, $plan);

        return PaymentCheckoutResult::redirect(
            $session->token,
            $approveUrl,
            [
                'provider_reference' => $orderId,
                'paypal_order_id' => $orderId,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    protected function storeSessionOrder(PaymentCheckout $session, string $orderId, array $plan): void
    {
        $meta = is_array($session->meta) ? $session->meta : [];
        $meta['paypal'] = array_merge(
            is_array($meta['paypal'] ?? null) ? $meta['paypal'] : [],
            array_filter(['paypal_order_id' => $orderId, 'plan' => $plan !== [] ? $plan : null]),
        );
        $session->update([
            'provider_reference' => $orderId,
            'meta' => $meta,
        ]);
    }

    /**
     * @param  array{status?: int, json?: mixed}  $response
     * @param  array<string, mixed>  $json
     */
    protected function orderReusableForCheckout(
        array $response,
        array $json,
        float $amount,
        string $currency,
        string $sessionToken,
        bool $cardFields = false,
    ): bool {
        $statusCode = (int) ($response['status'] ?? 0);
        if ($statusCode < 200 || $statusCode >= 300) {
            return false;
        }

        $status = strtoupper((string) ($json['status'] ?? ''));
        if (! in_array($status, ['CREATED', 'APPROVED', 'PAYER_ACTION_REQUIRED'], true)) {
            return false;
        }

        if ($this->assertOrderBoundToSession($json, $sessionToken) !== null) {
            return false;
        }

        $unit = is_array($json['purchase_units'][0] ?? null) ? $json['purchase_units'][0] : [];
        $paid = (float) ($unit['amount']['value'] ?? 0);
        $paidCurrency = strtoupper((string) ($unit['amount']['currency_code'] ?? ''));
        if ($paidCurrency !== '' && $paidCurrency !== $currency) {
            return false;
        }
        if ($paid > 0 && abs($paid - $amount) > 0.01) {
            return false;
        }

        return $cardFields || PaypalApi::approveUrl($json) !== '';
    }

    /**
     * @param  array<string, mixed>  $orderJson
     */
    protected function assertOrderBoundToSession(array $orderJson, string $sessionToken): ?string
    {
        $unit = is_array($orderJson['purchase_units'][0] ?? null) ? $orderJson['purchase_units'][0] : [];
        $customId = trim((string) ($unit['custom_id'] ?? ''));
        $referenceId = trim((string) ($unit['reference_id'] ?? ''));
        $tokenPrefix = mb_substr($sessionToken, 0, 127);

        if ($customId === '' && $referenceId === '') {
            return 'Checkout session does not match this cart.';
        }
        if ($customId !== '' && $customId !== $tokenPrefix && $customId !== $sessionToken) {
            return 'Checkout session does not match this cart.';
        }
        if ($referenceId !== '' && $referenceId !== $sessionToken && $referenceId !== $tokenPrefix) {
            return 'Checkout session does not match this cart.';
        }

        return null;
    }

    protected function paidFromSessionCache(
        PaymentCheckout $session,
        string $orderId,
        CheckoutSnapshot $snapshot,
    ): ?PaymentVerificationResult {
        $storedOrder = trim((string) (
            $session->provider_reference
            ?? data_get($session->meta, 'paypal.paypal_order_id')
            ?? ''
        ));
        $storedStatus = strtolower((string) data_get($session->meta, 'paypal.gateway.trans_status', ''));
        if ($storedOrder === '' || $storedOrder !== $orderId || ! in_array($storedStatus, ['captured', 'authorized'], true)) {
            return null;
        }

        $gatewayMeta = is_array(data_get($session->meta, 'paypal.gateway'))
            ? data_get($session->meta, 'paypal.gateway')
            : [
                'driver' => PaypalSettings::DRIVER,
                'paypal_order_id' => $orderId,
                'trans_status' => $storedStatus,
            ];

        $args = [
            $orderId,
            [
                'paypal_order_id' => $orderId,
                'capture_id' => (string) ($gatewayMeta['capture_id'] ?? ''),
                'reuse' => 'session',
            ],
            ['gateway' => $gatewayMeta],
            // What PayPal captured, as recorded when it was verified; core compares it with this cart.
            round((float) ($gatewayMeta['amount'] ?? 0), 2),
            strtoupper((string) ($gatewayMeta['currency'] ?? '')),
        ];

        return $storedStatus === 'authorized' && method_exists(PaymentVerificationResult::class, 'authorized')
            ? PaymentVerificationResult::authorized(...$args)
            : PaymentVerificationResult::paid(...$args);
    }

    /**
     * @param  array<string, mixed>  $gatewayMeta
     */
    protected function rememberSuccessfulPayment(
        PaymentCheckout $session,
        string $orderId,
        array $gatewayMeta,
    ): void {
        $meta = is_array($session->meta) ? $session->meta : [];
        $meta['paypal'] = [
            'paypal_order_id' => $orderId,
            'gateway' => $gatewayMeta,
        ];
        $session->update([
            'provider_reference' => $orderId,
            'meta' => $meta,
        ]);
    }
}
