<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\Services\PaymentCheckoutService;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Support\PaypalLog;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;
use Modules\Weblytic\Wtspaypal\Support\PaypalShopperPages;

/**
 * PayPal approve return — capture via verify, then create the shop order.
 */
class ReturnController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        $payload = $request->all();
        $sessionToken = trim((string) ($payload['session_token'] ?? ''));
        $paypalOrderId = trim((string) ($payload['token'] ?? $payload['paypal_order_id'] ?? ''));
        $successPath = PaypalSettings::DEFAULT_SUCCESS_PATH;

        if ($sessionToken === '' && $paypalOrderId === '') {
            return $this->page(PaypalShopperPages::failed('Missing payment return parameters.'));
        }

        if ($sessionToken === '' && $paypalOrderId !== '') {
            $session = PaymentCheckout::query()
                ->where('driver', PaypalSettings::DRIVER)
                ->where(function ($q) use ($paypalOrderId) {
                    $q->where('provider_reference', $paypalOrderId)
                        ->orWhere('meta->paypal->paypal_order_id', $paypalOrderId);
                })
                ->orderByDesc('id')
                ->first();
            $sessionToken = (string) ($session?->token ?? '');
        }

        if ($sessionToken === '') {
            return $this->page(PaypalShopperPages::failed('Checkout session not found for this payment.'));
        }

        // Already fulfilled — send the shopper to the existing order (interrupted return / refresh).
        $existing = PaymentCheckout::query()->where('token', $sessionToken)->first();
        if ($existing?->isFulfilled() && $existing->order) {
            $path = str_replace('{number}', $existing->order->number, $successPath);
            if (! str_starts_with($path, '/')) {
                $path = '/'.$path;
            }

            return $this->page(PaypalShopperPages::redirect($path, 'Payment complete'));
        }

        try {
            $result = app(PaymentCheckoutService::class)->finalize($sessionToken, array_filter([
                'paypal_order_id' => $paypalOrderId !== '' ? $paypalOrderId : null,
                'token' => $paypalOrderId !== '' ? $paypalOrderId : null,
            ]));
            $order = $result['order'] ?? null;
            if (! $order) {
                return $this->page(PaypalShopperPages::failed('Order could not be created.'));
            }

            $path = str_replace('{number}', $order->number, $successPath);
            if (! str_starts_with($path, '/')) {
                $path = '/'.$path;
            }

            return $this->page(PaypalShopperPages::redirect($path, 'Payment complete'));
        } catch (\Throwable $e) {
            $message = $this->shopperMessageFromThrowable($e);
            PaypalLog::error($this->ctx->manifest(), 'return.finalize', $message, null, $paypalOrderId);

            return $this->page(PaypalShopperPages::failed($message));
        }
    }

    protected function shopperMessageFromThrowable(\Throwable $e): string
    {
        if (method_exists($e, 'errors')) {
            /** @var mixed $errors */
            $errors = $e->errors();
            if (is_array($errors)) {
                foreach ($errors as $messages) {
                    if (is_array($messages)) {
                        foreach ($messages as $message) {
                            if (is_string($message) && trim($message) !== '') {
                                return trim($message);
                            }
                        }
                    } elseif (is_string($messages) && trim($messages) !== '') {
                        return trim($messages);
                    }
                }
            }
        }

        $raw = trim($e->getMessage());
        if ($raw !== '' && ! str_contains($raw, '\\') && strlen($raw) < 280) {
            return $raw;
        }

        return 'Payment was not completed.';
    }
}
