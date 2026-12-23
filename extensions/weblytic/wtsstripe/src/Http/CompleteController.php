<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Order\Models\Order;
use App\Domain\Payment\Services\PaymentCheckoutService;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripePaymentSync;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;
use Symfony\Component\HttpFoundation\JsonResponse;

class CompleteController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        return $this->store($request);
    }

    public function store(ModuleRequest $request): array
    {
        return [
            'title' => 'Payment failed',
            'blocks' => [['type' => 'text', 'text' => 'Use POST to confirm payment.']],
        ];
    }

    public function storeResponse(ModuleRequest $request): JsonResponse
    {
        $payload = $request->all();
        $sessionToken = trim((string) ($payload['session_token'] ?? ''));
        $intentId = trim((string) ($payload['payment_intent'] ?? $payload['payment_intent_id'] ?? ''));

        if ($sessionToken !== '') {
            return $this->finalizeCheckoutSession($sessionToken, $intentId, $payload);
        }

        return $this->legacyCompleteForOrder($payload, $intentId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function finalizeCheckoutSession(string $sessionToken, string $intentId, array $payload): JsonResponse
    {
        $proof = array_filter([
            'payment_intent_id' => $intentId,
            'payment_intent' => $intentId,
            'checkout_session_id' => trim((string) ($payload['checkout_session_id'] ?? '')),
        ]);

        try {
            $result = app(PaymentCheckoutService::class)->finalize($sessionToken, $proof);
            $order = $result['order'] ?? null;

            return response()->json([
                'ok' => true,
                'order_number' => $order?->number,
                'redirect' => $order ? '/order/'.$order->number : '/checkout',
            ]);
        } catch (\Throwable $e) {
            $httpStatus = str_ends_with($e::class, 'ValidationException') ? 422 : 402;

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage() ?: 'Payment confirmation failed.',
            ], $httpStatus);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function legacyCompleteForOrder(array $payload, string $intentId): JsonResponse
    {
        $number = trim((string) ($payload['order'] ?? $payload['order_number'] ?? ''));

        if ($number === '') {
            return response()->json(['ok' => false, 'message' => 'Checkout session or order is required.'], 422);
        }

        $order = Order::query()->withoutGlobalScope('shop')->where('number', $number)->first();
        if (! $order) {
            return response()->json(['ok' => false, 'message' => 'Order not found.'], 404);
        }

        if (data_get($order->payment_details, 'gateway.driver') !== 'stripe') {
            return response()->json(['ok' => false, 'message' => 'This order is not a Stripe payment.'], 403);
        }

        if ($order->payment_status === 'paid') {
            return response()->json([
                'ok' => true,
                'order_number' => $order->number,
                'redirect' => '/order/'.$order->number,
            ]);
        }

        if (! in_array($order->payment_status, ['pending', 'partial'], true)) {
            return response()->json(['ok' => false, 'message' => 'This order cannot be completed.'], 409);
        }

        $secret = $this->secretKey();
        if ($secret === '') {
            return response()->json(['ok' => false, 'message' => 'Stripe is not configured.'], 503);
        }

        $storedIntent = (string) data_get($order->payment_details, 'gateway.payment_intent', '');
        if ($intentId === '') {
            $intentId = $storedIntent;
        }
        if ($intentId === '' || ($storedIntent !== '' && $storedIntent !== $intentId)) {
            return response()->json(['ok' => false, 'message' => 'Invalid payment reference.'], 403);
        }

        $api = new StripeApi($this->http(), $secret);
        $successStatus = StripeSettings::normalizeOrderStatus(
            (string) $this->settings()->get('success_status', 'processing')
        );

        $result = StripePaymentSync::completePaymentIntent(
            $order,
            $intentId,
            $api,
            $this->manifest(),
            $successStatus,
        );

        if (! ($result['ok'] ?? false)) {
            $httpStatus = ($result['transport'] ?? false) ? 503 : 402;

            return response()->json([
                'ok' => false,
                'message' => (string) ($result['message'] ?? 'Payment was not completed.'),
            ], $httpStatus);
        }

        return response()->json([
            'ok' => true,
            'order_number' => $order->fresh()->number,
            'redirect' => '/order/'.$order->number,
        ]);
    }

    protected function secretKey(): string
    {
        return StripeSettings::secretKey([
            'stripe_mode' => $this->settings()->get('stripe_mode', StripeSettings::MODE_SANDBOX),
            'test_secret_key' => $this->settings()->get('test_secret_key', ''),
            'live_secret_key' => $this->settings()->get('live_secret_key', ''),
        ]);
    }
}
