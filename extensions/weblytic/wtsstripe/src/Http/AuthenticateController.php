<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Plugin;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripeGateway;
use Modules\Weblytic\Wtsstripe\Support\StripeLog;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;

/**
 * Where a customer confirms an off-session (subscription renewal) payment the bank wants authenticated. The link is
 * signed per order, so an order number alone does not open it. Payment is confirmed in the browser with Stripe.js and
 * then verified server-side by the complete endpoint.
 */
class AuthenticateController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        $payload = $request->all();
        $number = trim((string) ($payload['order'] ?? ''));
        $token = trim((string) ($payload['t'] ?? ''));
        if ($number === '' || $token === '' || ! hash_equals(StripeGateway::authenticationToken($number), $token)) {
            return $this->message('Payment link not valid', 'This payment link is not valid. Use the link from your latest email, or sign in and open the order.');
        }

        $order = Order::query()->withoutGlobalScope('shop')->where('number', $number)->first();
        if (! $order || data_get($order->payment_details, 'gateway.driver') !== 'stripe') {
            return $this->message('Payment unavailable', 'Order not found.');
        }
        if (in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
            return $this->page([
                'title' => 'Already paid',
                'blocks' => [
                    ['type' => 'text', 'text' => 'Order '.$order->number.' is paid. Thank you.'],
                    ['type' => 'link', 'label' => 'View order', 'href' => '/order/'.$order->number],
                ],
            ]);
        }

        $values = Plugin::settingsValues($this->settings());
        $secret = StripeSettings::secretKey($values);
        $publishable = StripeSettings::publishableKey($values);
        $intentId = (string) data_get($order->payment_details, 'gateway.payment_intent', '');
        if ($secret === '' || $publishable === '' || $intentId === '') {
            return $this->message('Payment unavailable', 'This payment cannot be completed online. Please contact the shop.');
        }

        $response = (new StripeApi($this->http(), $secret))->get('payment_intents/'.$intentId, ['expand' => ['payment_method']]);
        $intent = StripeApi::json($response);
        if (! StripeApi::ok($response)) {
            StripeLog::error($this->manifest(), 'authenticate.page', StripeApi::parseError($response, 'Could not load payment intent.'), $order, $intentId);

            return $this->message('Payment unavailable', 'The payment could not be loaded. Please try again in a moment.');
        }
        if ((string) ($intent['metadata']['order_number'] ?? '') !== (string) $order->number) {
            return $this->message('Payment unavailable', 'This payment does not belong to the order.');
        }
        if (($intent['status'] ?? '') === 'succeeded') {
            return $this->message('Payment received', 'Your bank confirmed the payment. The order is updated in a moment.');
        }
        if (($intent['status'] ?? '') === 'canceled') {
            return $this->message('Payment link expired', 'This payment was cancelled. Please contact the shop.');
        }

        $method = is_array($intent['payment_method'] ?? null) ? $intent['payment_method'] : [];
        if ($method === [] && ! empty($intent['last_payment_error']['payment_method']) && is_array($intent['last_payment_error']['payment_method'])) {
            $method = $intent['last_payment_error']['payment_method'];
        }
        $methodId = (string) ($method['id'] ?? data_get($order->payment_details, 'gateway.payment_method', ''));
        $label = '';
        if (($method['type'] ?? '') === 'card' && ! empty($method['card']['last4'])) {
            $label = ucfirst((string) ($method['card']['brand'] ?? 'card')).' •••• '.$method['card']['last4'];
        }
        $currency = (string) ($intent['currency'] ?? $order->currency_code);

        return $this->page([
            'title' => 'Confirm your payment',
            'hint' => 'Order '.$order->number.' · '.number_format(StripeSettings::amountFromMinorUnits((int) ($intent['amount'] ?? 0), $currency), 2).' '.strtoupper($currency),
            'mount' => 'wtsstripe-pay-root',
            'assets' => [
                'css' => ['assets/stripe-pay.css'],
                'js' => ['assets/stripe-pay.js'],
            ],
            'blocks' => [
                ['type' => 'text', 'text' => 'Your bank asks you to confirm this subscription payment. Nothing is charged until you confirm.'],
                [
                    'type' => 'text',
                    'text' => 'module-config:'.json_encode([
                        'order' => $order->number,
                        'clientSecret' => (string) ($intent['client_secret'] ?? ''),
                        'publishableKey' => $publishable,
                        'formType' => 'payment',
                        'savedPaymentMethod' => str_starts_with($methodId, 'pm_') ? $methodId : '',
                        'savedPaymentMethodType' => (string) ($method['type'] ?? 'card'),
                        'savedLabel' => $label,
                        'alternateUrl' => '/m/weblytic/wtsstripe/pay?order='.rawurlencode((string) $order->number),
                        'completeUrl' => '/api/v1/modules/weblytic/wtsstripe/complete',
                        'returnUrl' => '/order/'.$order->number,
                        'mount' => 'wtsstripe-pay-root',
                    ], JSON_THROW_ON_ERROR),
                ],
            ],
        ]);
    }

    protected function message(string $title, string $text): array
    {
        return $this->page([
            'title' => $title,
            'blocks' => [['type' => 'text', 'text' => $text]],
        ]);
    }
}
