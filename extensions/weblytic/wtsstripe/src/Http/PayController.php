<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripeLog;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;

class PayController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        $number = trim((string) ($request->all()['order'] ?? ''));
        $order = $number !== '' ? Order::query()->where('number', $number)->first() : null;
        if (! $order) {
            return $this->page([
                'title' => 'Payment unavailable',
                'blocks' => [
                    ['type' => 'text', 'text' => 'Order not found. Return to checkout and try again.'],
                ],
            ]);
        }

        if ($order->payment_status === 'paid') {
            return $this->page([
                'title' => 'Already paid',
                'blocks' => [
                    ['type' => 'link', 'label' => 'View order', 'href' => '/order/'.$order->number],
                ],
            ]);
        }

        $intentId = (string) data_get($order->payment_details, 'gateway.payment_intent', '');
        $formType = (string) data_get($order->payment_details, 'gateway.form_type', StripeSettings::FORM_PAYMENT);
        $publishable = StripeSettings::publishableKey([
            'stripe_mode' => $this->settings()->get('stripe_mode', StripeSettings::MODE_SANDBOX),
            'test_publishable_key' => $this->settings()->get('test_publishable_key', ''),
            'live_publishable_key' => $this->settings()->get('live_publishable_key', ''),
        ]);

        $clientSecret = '';
        if ($intentId !== '') {
            $secret = StripeSettings::secretKey([
                'stripe_mode' => $this->settings()->get('stripe_mode', StripeSettings::MODE_SANDBOX),
                'test_secret_key' => $this->settings()->get('test_secret_key', ''),
                'live_secret_key' => $this->settings()->get('live_secret_key', ''),
            ]);
            if ($secret !== '') {
                $response = (new StripeApi($this->http(), $secret))->get('payment_intents/'.$intentId);
                $json = is_array($response['json']) ? $response['json'] : [];
                if (($response['status'] ?? 0) < 400) {
                    $clientSecret = (string) ($json['client_secret'] ?? '');
                } else {
                    StripeLog::error(
                        $this->manifest(),
                        'pay.page',
                        StripeApi::parseError($response, 'Could not load payment intent.'),
                        $order,
                        $intentId,
                    );
                }
            }
        }

        if ($clientSecret === '' || $publishable === '') {
            return $this->page([
                'title' => 'Payment unavailable',
                'blocks' => [
                    ['type' => 'text', 'text' => 'Stripe payment was not initialized for this order.'],
                ],
            ]);
        }

        return $this->page([
            'title' => 'Complete payment',
            'hint' => 'Order '.$order->number,
            'mount' => 'wtsstripe-pay-root',
            'assets' => [
                'css' => ['assets/stripe-pay.css'],
                'js' => ['assets/stripe-pay.js'],
            ],
            'blocks' => [
                [
                    'type' => 'text',
                    'text' => 'module-config:'.json_encode([
                        'order' => $order->number,
                        'clientSecret' => $clientSecret,
                        'publishableKey' => $publishable,
                        'formType' => $formType,
                        'formLayout' => (string) $this->settings()->get('form_layout', 'tabs'),
                        'formTheme' => (string) $this->settings()->get('form_theme', 'stripe'),
                        'spacedAccordion' => $this->settings()->bool('spaced_accordion', false),
                        'completeUrl' => '/api/v1/modules/weblytic/wtsstripe/complete',
                        'returnUrl' => '/order/'.$order->number,
                        'mount' => 'wtsstripe-pay-root',
                    ], JSON_THROW_ON_ERROR),
                ],
            ],
        ]);
    }
}
