<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\PaymentCheckoutStatus;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Support\PaypalLog;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;
use Modules\Weblytic\Wtspaypal\Support\PaypalShopperPages;

/**
 * GET-safe cancel_url landing. Leaves the cart intact; no shop order is created.
 */
class CancelController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        $payload = $request->all();
        $sessionToken = trim((string) ($payload['session_token'] ?? ''));
        $paypalOrderId = trim((string) ($payload['token'] ?? $payload['paypal_order_id'] ?? ''));

        $session = $this->resolveSession($sessionToken, $paypalOrderId);
        if ($session && ! $session->isFulfilled()) {
            $meta = is_array($session->meta) ? $session->meta : [];
            $paypal = is_array($meta['paypal'] ?? null) ? $meta['paypal'] : [];
            $paypal['canceled_at'] = gmdate('c');
            if ($paypalOrderId !== '') {
                $paypal['paypal_order_id'] = $paypalOrderId;
            }
            $meta['paypal'] = $paypal;

            $session->update([
                'status' => PaymentCheckoutStatus::Canceled->value,
                'meta' => $meta,
            ]);

            PaypalLog::append(
                $this->ctx->manifest(),
                'cancel | session='.$session->token
                    .($paypalOrderId !== '' ? ' | order='.$paypalOrderId : '')
            );
        } elseif ($paypalOrderId !== '' || $sessionToken !== '') {
            PaypalLog::append(
                $this->ctx->manifest(),
                'cancel | no-session'
                    .($paypalOrderId !== '' ? ' | order='.$paypalOrderId : '')
            );
        }

        return $this->page(PaypalShopperPages::canceled());
    }

    protected function resolveSession(string $sessionToken, string $paypalOrderId): ?PaymentCheckout
    {
        if ($sessionToken !== '') {
            $session = PaymentCheckout::query()
                ->where('token', $sessionToken)
                ->where('driver', PaypalSettings::DRIVER)
                ->first();
            if ($session) {
                return $session;
            }
        }

        if ($paypalOrderId === '') {
            return null;
        }

        return PaymentCheckout::query()
            ->where('driver', PaypalSettings::DRIVER)
            ->where(function ($q) use ($paypalOrderId) {
                $q->where('provider_reference', $paypalOrderId)
                    ->orWhere('meta->paypal->paypal_order_id', $paypalOrderId);
            })
            ->orderByDesc('id')
            ->first();
    }
}
