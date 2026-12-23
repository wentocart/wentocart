<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Checkout\Services\CartService;
use App\Domain\Localization\Money;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use App\Domain\Settings\ProductSettings;
use Modules\Weblytic\Wtsstripe\Plugin;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripeCustomers;
use Modules\Weblytic\Wtsstripe\Support\StripeGateway;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;
use Symfony\Component\HttpFoundation\JsonResponse;

class IntentController extends ModuleController
{
    public function storeResponse(ModuleRequest $request): JsonResponse
    {
        if (ProductSettings::catalogMode()) {
            return response()->json(['ok' => false, 'message' => 'Catalog-only shop.'], 422);
        }

        $values = $this->stripeValues();
        $secret = StripeSettings::secretKey($values);
        $publishable = StripeSettings::publishableKey($values);
        $formType = StripeSettings::normalizeFormType((string) $this->settings()->get('form_type', StripeSettings::FORM_REDIRECT));

        if ($secret === '' || $publishable === '') {
            return response()->json(['ok' => false, 'message' => 'Stripe is not configured.'], 503);
        }

        if (! in_array($formType, [StripeSettings::FORM_CARD, StripeSettings::FORM_PAYMENT], true)) {
            return response()->json(['ok' => false, 'message' => 'Inline Stripe is not enabled for this form type.'], 422);
        }

        $payload = $request->all();
        $paymentMethodId = (int) ($payload['payment_method_id'] ?? 0);
        $payment = PaymentMethod::query()
            ->where('is_enabled', true)
            ->where('driver', 'stripe')
            ->when($paymentMethodId > 0, fn ($q) => $q->whereKey($paymentMethodId))
            ->first();

        if (! $payment) {
            return response()->json(['ok' => false, 'message' => 'Stripe payment method is unavailable.'], 422);
        }

        $customer = auth('customer')->user();
        $cart = app(CartService::class)->current($customer);
        $cart->loadMissing('items.product');

        if ($cart->items->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'Your cart is empty.'], 422);
        }

        $shippingMethodId = (int) ($payload['shipping_method_id'] ?? 0);
        $shipping = $shippingMethodId > 0
            ? \App\Domain\Shipping\Models\ShippingMethod::query()->where('is_enabled', true)->find($shippingMethodId)
            : null;

        $countryCode = (string) (
            data_get($payload, 'shipping_address.country_code')
            ?: data_get($payload, 'billing_address.country_code')
            ?: 'US'
        );

        $carts = app(CartService::class);
        $shippingQuote = $carts->quoteShipping($cart, $shipping, $countryCode);
        $totals = $carts->summary(
            $cart,
            $shippingQuote,
            $countryCode,
            data_get($payload, 'shipping_address.state'),
            $customer,
            Money::currentCode(),
            true,
            $shipping,
        );

        $hasDueNow = array_key_exists('due_now', $totals) && $totals['due_now'] !== null;
        $grand = round((float) $totals['grand_total'], 2);
        $dueNow = $hasDueNow ? round((float) $totals['due_now'], 2) : $grand;
        if ($dueNow < 0) {
            $dueNow = 0.0;
        }

        $currency = strtolower((string) ($totals['currency'] ?? Money::currentCode()));
        $amount = StripeSettings::amountInMinorUnits($dueNow, $currency);
        if ($amount < 50) {
            return response()->json(['ok' => false, 'message' => 'Order total is too small for Stripe.'], 422);
        }

        $api = new StripeApi($this->http(), $secret);
        $existingIntent = trim((string) ($payload['payment_intent_id'] ?? ''));
        // Saved cards: subscriptions must keep the card; signed-in shoppers may choose to.
        $customerId = $customer ? (int) $customer->id : 0;
        $mustSave = $customerId > 0 && StripeCustomers::cartHasSubscription($cart);
        $offerSave = ! $mustSave && $customerId > 0 && (bool) $values['save_cards'];
        $showSaved = $customerId > 0 && (bool) $values['show_saved_cards'] && $formType === StripeSettings::FORM_PAYMENT;
        $stripeCustomer = null;
        if ($mustSave || $offerSave || $showSaved) {
            $stripeCustomer = StripeCustomers::ensure($api, $secret, $customerId, (string) ($payload['email'] ?? $customer?->email ?? ''), trim(((string) ($customer?->first_name ?? '')).' '.((string) ($customer?->last_name ?? ''))));
            if ($mustSave && $stripeCustomer === null) {
                return response()->json(['ok' => false, 'message' => 'Stripe could not prepare your card for subscription renewals. Please try again.'], 502);
            }
        }

        $authorizeOnly = StripeSettings::normalizePaymentAction((string) $values['payment_action']) === StripeSettings::ACTION_AUTHORIZE && ! $mustSave;
        $form = [
            'amount' => $amount,
            'currency' => $currency,
            'capture_method' => $authorizeOnly ? 'manual' : 'automatic',
            'metadata[cart_id]' => (string) $cart->id,
            // Server-made binding to this cart: checkout verification accepts this intent before its session exists.
            'metadata[wts_bind]' => StripeGateway::inlineBinding((int) $cart->id),
        ];
        $suffix = StripeSettings::normalizeDescriptorSuffix((string) $values['statement_descriptor_suffix']);
        if ($suffix !== '') {
            $form['statement_descriptor_suffix'] = $suffix;
        }
        if ($stripeCustomer !== null) {
            $form['customer'] = $stripeCustomer;
            $form['metadata[wento_customer_id]'] = (string) $customerId;
        }
        if ($mustSave) {
            $form['setup_future_usage'] = 'off_session';
        } elseif ($existingIntent !== '') {
            // The shopper decides (checkbox) on this attempt; drop a choice left from an earlier one.
            $form['setup_future_usage'] = '';
        }

        $email = trim((string) ($payload['email'] ?? $customer?->email ?? ''));
        if ($email !== '') {
            $form['receipt_email'] = $email;
        }

        if ($formType === StripeSettings::FORM_PAYMENT) {
            $form['automatic_payment_methods[enabled]'] = 'true';
        } else {
            $form['payment_method_types[0]'] = 'card';
        }

        if ($existingIntent !== '') {
            $response = $api->post('payment_intents/'.$existingIntent, $form);
        } else {
            $response = $api->post('payment_intents', $form);
        }

        $json = is_array($response['json']) ? $response['json'] : [];
        if (($response['status'] ?? 0) >= 400 || empty($json['client_secret'])) {
            return response()->json([
                'ok' => false,
                'message' => $api->errorMessage($response, 'Could not prepare Stripe payment.'),
            ], 502);
        }

        $customerSession = '';
        if ($stripeCustomer !== null && $formType === StripeSettings::FORM_PAYMENT && ($offerSave || $showSaved)) {
            $sessionForm = [
                'customer' => $stripeCustomer,
                'components[payment_element][enabled]' => 'true',
                'components[payment_element][features][payment_method_save]' => $offerSave ? 'enabled' : 'disabled',
                'components[payment_element][features][payment_method_redisplay]' => $showSaved ? 'enabled' : 'disabled',
                'components[payment_element][features][payment_method_remove]' => 'disabled',
            ];
            if ($offerSave) {
                $sessionForm['components[payment_element][features][payment_method_save_usage]'] = 'off_session';
            }
            if ($showSaved) {
                // Cards the customer removed in their account must not come back at checkout.
                StripeCustomers::detachRemoved($api, $customerId);
                $sessionForm['components[payment_element][features][payment_method_allow_redisplay_filters][0]'] = 'always';
                $sessionForm['components[payment_element][features][payment_method_allow_redisplay_filters][1]'] = 'limited';
                $sessionForm['components[payment_element][features][payment_method_allow_redisplay_filters][2]'] = 'unspecified';
            }
            $sessionResponse = $api->post('customer_sessions', $sessionForm);
            // Optional: without it the form still works, just without saved cards.
            $customerSession = StripeApi::ok($sessionResponse) ? (string) (StripeApi::json($sessionResponse)['client_secret'] ?? '') : '';
        }

        return response()->json([
            'ok' => true,
            'payment_intent_id' => (string) ($json['id'] ?? ''),
            'customer_session_client_secret' => $customerSession,
            'save_card' => $mustSave ? 'required' : (($offerSave && $stripeCustomer !== null) ? 'optional' : 'off'),
            'client_secret' => (string) ($json['client_secret'] ?? ''),
            'publishable_key' => $publishable,
            'form_type' => $formType,
            'test_mode' => StripeSettings::normalizeMode((string) ($values['stripe_mode'] ?? StripeSettings::MODE_SANDBOX)) === StripeSettings::MODE_SANDBOX,
            'form_layout' => (string) $this->settings()->get('form_layout', 'tabs'),
            'form_theme' => (string) $this->settings()->get('form_theme', 'stripe'),
            'spaced_accordion' => $this->settings()->bool('spaced_accordion', false),
            'complete_url' => '/api/v1/modules/weblytic/wtsstripe/complete',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function stripeValues(): array
    {
        return Plugin::settingsValues($this->settings());
    }
}
