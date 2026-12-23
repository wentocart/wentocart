<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Payment\Services\PaymentCheckoutService;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;

class SessionReturnController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        $payload = $request->all();
        $sessionToken = trim((string) ($payload['session_token'] ?? ''));
        $stripeSessionId = trim((string) ($payload['session_id'] ?? ''));

        $cancelPath = StripeSettings::DEFAULT_CANCEL_PATH;
        $successPath = StripeSettings::DEFAULT_SUCCESS_PATH;

        if ($sessionToken === '' || $stripeSessionId === '') {
            return $this->failurePage('Missing payment return parameters.', $cancelPath);
        }

        $secret = StripeSettings::secretKey([
            'stripe_mode' => $this->settings()->get('stripe_mode', StripeSettings::MODE_SANDBOX),
            'test_secret_key' => $this->settings()->get('test_secret_key', ''),
            'live_secret_key' => $this->settings()->get('live_secret_key', ''),
        ]);
        if ($secret === '') {
            return $this->failurePage('Stripe is not configured.', $cancelPath);
        }

        $api = new StripeApi($this->http(), $secret);
        $response = $api->get('checkout/sessions/'.$stripeSessionId);
        $json = is_array($response['json']) ? $response['json'] : [];

        if (($response['status'] ?? 0) >= 400) {
            return $this->failurePage('Could not verify checkout session.', $cancelPath);
        }

        $reference = (string) ($json['client_reference_id'] ?? $json['metadata']['checkout_session'] ?? '');
        if ($reference !== '' && $reference !== $sessionToken) {
            return $this->failurePage('Checkout session does not match this cart.', $cancelPath);
        }

        $paymentStatus = (string) ($json['payment_status'] ?? '');
        $sessionStatus = (string) ($json['status'] ?? '');
        if ($sessionStatus === 'expired' || ($sessionStatus === 'open' && $paymentStatus === 'unpaid')) {
            return $this->failurePage('Payment was not completed.', $cancelPath);
        }

        try {
            $result = app(PaymentCheckoutService::class)->finalize($sessionToken, [
                'payment_intent_id' => (string) ($json['payment_intent'] ?? ''),
                'checkout_session_id' => $stripeSessionId,
            ]);
            $order = $result['order'] ?? null;
            if (! $order) {
                return $this->failurePage('Order could not be created.', $cancelPath);
            }

            $orderNumber = rawurlencode((string) $order->number);

            return $this->page([
                'title' => 'Payment complete',
                'hint' => 'Taking you to your order…',
                'mount' => 'wtsstripe-return',
                'assets' => [
                    'js' => ['assets/return-redirect.js'],
                ],
                'blocks' => [[
                    'type' => 'text',
                    'text' => 'module-config:'.json_encode([
                        'mount' => 'wtsstripe-return',
                        'order_url' => '/order/'.$orderNumber,
                    ], JSON_THROW_ON_ERROR),
                ]],
            ]);
        } catch (\Throwable $e) {
            return $this->failurePage($e->getMessage() ?: 'Payment was not completed.', $cancelPath);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function failurePage(string $message, string $cancelPath): array
    {
        if (! str_starts_with($cancelPath, '/')) {
            $cancelPath = '/'.$cancelPath;
        }

        return $this->page([
            'title' => 'Payment incomplete',
            'blocks' => [
                ['type' => 'text', 'text' => $message],
                ['type' => 'link', 'label' => 'Return to checkout', 'href' => $cancelPath],
            ],
        ]);
    }
}
