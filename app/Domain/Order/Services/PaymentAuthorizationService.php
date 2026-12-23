<?php

namespace App\Domain\Order\Services;

use App\Domain\Order\Models\Order;
use App\Domain\Payment\PaymentGatewayRegistry;
use Illuminate\Support\Facades\Cache;

/**
 * Admin view of what the gateway told us about an order's payment (fee, net, dispute,
 * refunds, authorization), plus "Capture payment" / "Void" for card authorizations that
 * were not captured at checkout.
 *
 * Gateways opt in by implementing captureAuthorizedPayment(Order) and/or
 * voidAuthorization(Order) (duck-typed, so older extensions keep working) and by writing
 * payment_details.gateway.{fee, net, dispute, refunded_amount, authorization_status, captured}.
 * The gateway stays responsible for marking the order paid after a capture: only a
 * confirmed capture counts as money received.
 */
class PaymentAuthorizationService
{
    /** Gateway authorization states that still hold funds and can be captured or voided. */
    public const OPEN_STATES = ['authorized', 'requires_capture', 'authorised', 'pending_capture'];

    public function __construct(
        protected PaymentGatewayRegistry $gateways,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function insights(Order $order): array
    {
        $gw = $this->gatewayDetails($order);
        $dispute = $gw['dispute'] ?? null;
        $authStatus = isset($gw['authorization_status']) ? strtolower((string) $gw['authorization_status']) : null;
        $captured = array_key_exists('captured', $gw) ? (bool) $gw['captured'] : null;
        $open = $this->isOpenAuthorization($order);

        return [
            'fee' => $this->num($gw['fee'] ?? null),
            'net' => $this->num($gw['net'] ?? null),
            'currency' => isset($gw['currency']) ? strtoupper((string) $gw['currency']) : null,
            'refunded_amount' => $this->num($gw['refunded_amount'] ?? null),
            'dispute' => $this->presentDispute($dispute),
            'authorization_status' => $authStatus,
            'captured' => $captured,
            'authorized_open' => $open,
            'can_capture' => $open && $this->gatewayHas($order, 'captureAuthorizedPayment'),
            'can_void' => $open && $this->gatewayHas($order, 'voidAuthorization'),
        ];
    }

    public function isOpenAuthorization(Order $order): bool
    {
        if (in_array((string) $order->payment_status, ['paid', 'refunded', 'partially_refunded', 'failed'], true)) {
            return false;
        }
        $gw = $this->gatewayDetails($order);
        if (! empty($gw['captured'])) {
            return false;
        }

        return in_array(strtolower((string) ($gw['authorization_status'] ?? '')), self::OPEN_STATES, true);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function capture(Order $order): array
    {
        return $this->run($order, 'captureAuthorizedPayment', 'captured', 'Payment captured by admin');
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function void(Order $order): array
    {
        return $this->run($order, 'voidAuthorization', 'voided', 'Payment authorization voided by admin');
    }

    /**
     * @return array{ok: bool, message: string}
     */
    protected function run(Order $order, string $method, string $newState, string $note): array
    {
        $lock = Cache::lock('order-authorization:'.$order->id, 60);
        if (! $lock->get()) {
            return ['ok' => false, 'message' => 'Another capture or void is already running for this order.'];
        }

        try {
            $order = $order->fresh(['paymentMethod']) ?? $order;
            if (! $this->isOpenAuthorization($order)) {
                return ['ok' => false, 'message' => 'This payment is not an open authorization.'];
            }
            $gateway = $this->gatewayFor($order);
            if (! $gateway || ! method_exists($gateway, $method)) {
                return ['ok' => false, 'message' => 'This payment provider cannot do that from the admin.'];
            }

            try {
                $result = $gateway->{$method}($order);
            } catch (\Throwable $e) {
                report($e);

                return ['ok' => false, 'message' => 'The payment provider could not be reached. Nothing was changed.'];
            }

            [$ok, $message] = $this->interpret($result);
            $order->refresh();
            if (! $ok) {
                $order->statusHistories()->create([
                    'status' => $order->status,
                    'comment' => $note.' failed'.($message ? ': '.$message : '.'),
                ]);

                return ['ok' => false, 'message' => $message ?: 'The payment provider declined the request.'];
            }

            // The gateway normally records the new state itself; fill it in if it did not,
            // so the buttons do not come back. Payment status is left to the gateway.
            $details = is_array($order->payment_details) ? $order->payment_details : [];
            $gw = is_array($details['gateway'] ?? null) ? $details['gateway'] : [];
            if (in_array(strtolower((string) ($gw['authorization_status'] ?? '')), self::OPEN_STATES, true) && empty($gw['captured'])) {
                $gw['authorization_status'] = $newState;
                if ($newState === 'captured') {
                    $gw['captured'] = true;
                }
                $details['gateway'] = $gw;
                $order->updateTrusted(['payment_details' => $details]);
            }

            $admin = auth('admin')->user();
            $order->statusHistories()->create([
                'status' => $order->status,
                'comment' => $note.($admin?->email ? ' ('.$admin->email.')' : '').'.',
            ]);

            return ['ok' => true, 'message' => $newState === 'captured' ? 'Payment captured.' : 'Authorization voided.'];
        } finally {
            $lock->release();
        }
    }

    /**
     * Accepts what gateways return: a result object with ->status / ->message, an array,
     * a bool, or nothing (success).
     *
     * @return array{0: bool, 1: ?string}
     */
    protected function interpret(mixed $result): array
    {
        if ($result === null || $result === true) {
            return [true, null];
        }
        if ($result === false) {
            return [false, null];
        }
        if (is_object($result)) {
            $status = strtolower((string) ($result->status ?? 'ok'));
            $message = isset($result->message) ? (string) $result->message : null;

            return [! in_array($status, ['failed', 'error', 'declined'], true), $message];
        }
        if (is_array($result)) {
            $status = strtolower((string) ($result['status'] ?? 'ok'));
            $failed = in_array($status, ['failed', 'error', 'declined'], true) || (array_key_exists('ok', $result) && ! $result['ok']);

            return [! $failed, isset($result['message']) ? (string) $result['message'] : null];
        }

        return [true, null];
    }

    protected function gatewayFor(Order $order): ?object
    {
        $order->loadMissing('paymentMethod');
        $driver = strtolower(trim((string) ($order->paymentMethod?->driver ?: '')));
        if ($driver === '' || ! $this->gateways->has($driver)) {
            return null;
        }

        return $this->gateways->get($driver);
    }

    protected function gatewayHas(Order $order, string $method): bool
    {
        $gateway = $this->gatewayFor($order);

        return $gateway !== null && method_exists($gateway, $method);
    }

    /**
     * @return array<string, mixed>
     */
    protected function gatewayDetails(Order $order): array
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];

        return is_array($details['gateway'] ?? null) ? $details['gateway'] : [];
    }

    protected function num(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    /**
     * @return array{status: string|null, reason: string|null, amount: float|null}|null
     */
    protected function presentDispute(mixed $dispute): ?array
    {
        if ($dispute === null || $dispute === false || $dispute === '' || $dispute === []) {
            return null;
        }
        if (is_array($dispute)) {
            return [
                'status' => isset($dispute['status']) ? (string) $dispute['status'] : null,
                'reason' => isset($dispute['reason']) ? (string) $dispute['reason'] : null,
                'amount' => $this->num($dispute['amount'] ?? null),
            ];
        }

        return ['status' => is_string($dispute) ? $dispute : null, 'reason' => null, 'amount' => null];
    }
}
