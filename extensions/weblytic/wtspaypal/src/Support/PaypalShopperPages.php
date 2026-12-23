<?php

namespace Modules\Weblytic\Wtspaypal\Support;

/**
 * Shopper-facing module page documents for cancel / failure / success.
 */
class PaypalShopperPages
{
    public static function checkoutPath(): string
    {
        $path = PaypalSettings::DEFAULT_CANCEL_PATH;
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    public static function redirect(string $path, string $title = 'Redirecting'): array
    {
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return [
            'title' => $title,
            'redirect' => $path,
            'blocks' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function canceled(): array
    {
        $checkout = self::checkoutPath();

        return [
            'title' => 'Payment canceled',
            'blocks' => [
                [
                    'type' => 'section',
                    'title' => 'PayPal payment was canceled',
                    'text' => 'You canceled the PayPal payment. Your cart is unchanged — you can try again whenever you are ready.',
                ],
                [
                    'type' => 'link',
                    'label' => 'Return to checkout',
                    'href' => $checkout,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function failed(string $message): array
    {
        $checkout = self::checkoutPath();
        $message = self::sanitizeMessage($message);

        return [
            'title' => 'Payment incomplete',
            'blocks' => [
                [
                    'type' => 'section',
                    'title' => 'Payment could not be completed',
                    'text' => $message,
                ],
                [
                    'type' => 'link',
                    'label' => 'Return to checkout',
                    'href' => $checkout,
                ],
            ],
        ];
    }

    public static function sanitizeMessage(string $message): string
    {
        $message = trim($message);
        if ($message === '') {
            return 'Payment was not completed.';
        }

        // Never surface secrets / tokens if a transport layer leaked them.
        $message = PaypalLog::sanitize($message);

        $lower = strtolower($message);
        foreach ([
            'instrument_declined',
            'payer_cannot_pay',
            'transaction_refused',
            'card declined',
            'declined',
        ] as $needle) {
            if (str_contains($lower, $needle)) {
                return 'Payment was not completed. Please try another payment method or contact PayPal.';
            }
        }

        if (strlen($message) > 280) {
            return 'Payment was not completed.';
        }

        return $message;
    }

    /**
     * Map PayPal order status to a shopper-safe message.
     */
    public static function messageForOrderStatus(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'VOIDED' => 'This PayPal payment was voided. Please return to checkout and try again.',
            'EXPIRED' => 'This PayPal payment session expired. Please return to checkout and try again.',
            'CREATED', 'PAYER_ACTION_REQUIRED' => 'Additional customer action is required.',
            'APPROVED' => 'Payment was approved but not finished. Please return to checkout and try again.',
            default => 'Payment was not completed.',
        };
    }
}
