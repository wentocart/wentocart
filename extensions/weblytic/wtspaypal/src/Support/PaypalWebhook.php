<?php

namespace Modules\Weblytic\Wtspaypal\Support;

/**
 * PayPal inbound webhook helpers (signature headers + event parsing).
 */
class PaypalWebhook
{
    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public static function headerValue(array $headers, string $name): string
    {
        $want = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $want) {
                continue;
            }

            return trim(is_array($value) ? (string) ($value[0] ?? '') : (string) $value);
        }

        return '';
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     * @return array{transmission_id: string, transmission_time: string, transmission_sig: string, cert_url: string, auth_algo: string}
     */
    public static function transmissionHeaders(array $headers): array
    {
        return [
            'transmission_id' => self::headerValue($headers, 'paypal-transmission-id'),
            'transmission_time' => self::headerValue($headers, 'paypal-transmission-time'),
            'transmission_sig' => self::headerValue($headers, 'paypal-transmission-sig'),
            'cert_url' => self::headerValue($headers, 'paypal-cert-url'),
            'auth_algo' => self::headerValue($headers, 'paypal-auth-algo'),
        ];
    }

    public static function certUrlAllowed(string $certUrl): bool
    {
        $certUrl = trim($certUrl);
        if ($certUrl === '' || ! str_starts_with(strtolower($certUrl), 'https://')) {
            return false;
        }

        $host = strtolower((string) (parse_url($certUrl, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return false;
        }

        $allowed = [
            'api.paypal.com',
            'api.sandbox.paypal.com',
            'api-m.paypal.com',
            'api-m.sandbox.paypal.com',
        ];

        return in_array($host, $allowed, true);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    public static function eventType(array $event): string
    {
        return trim((string) ($event['event_type'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public static function resource(array $event): array
    {
        return is_array($event['resource'] ?? null) ? $event['resource'] : [];
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    public static function paypalOrderId(array $resource): string
    {
        $fromRelated = trim((string) data_get($resource, 'supplementary_data.related_ids.order_id', ''));
        if ($fromRelated !== '') {
            return $fromRelated;
        }

        // Order resource (CHECKOUT.ORDER.*) has intent + purchase_units.
        if (isset($resource['intent']) && isset($resource['purchase_units'])) {
            return trim((string) ($resource['id'] ?? ''));
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    public static function captureId(array $resource): string
    {
        $fromRefund = self::captureIdFromRefund($resource);
        if ($fromRefund !== '') {
            return $fromRefund;
        }
        $id = trim((string) ($resource['id'] ?? ''));
        $status = strtoupper((string) ($resource['status'] ?? ''));
        // Capture resources expose amount + status COMPLETED/PENDING/REFUNDED.
        if ($id !== '' && isset($resource['amount']) && $status !== '') {
            return $id;
        }

        return trim((string) data_get($resource, 'purchase_units.0.payments.captures.0.id', ''));
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    public static function sessionToken(array $resource): string
    {
        $custom = trim((string) (
            $resource['custom_id']
            ?? data_get($resource, 'purchase_units.0.custom_id')
            ?? data_get($resource, 'purchase_units.0.reference_id')
            ?? ''
        ));

        return $custom;
    }

    /**
     * Capture id a refund resource belongs to (its "up" link: /v2/payments/captures/{id}).
     *
     * @param  array<string, mixed>  $resource
     */
    public static function captureIdFromRefund(array $resource): string
    {
        foreach (is_array($resource['links'] ?? null) ? $resource['links'] : [] as $link) {
            if (! is_array($link) || ($link['rel'] ?? '') !== 'up') {
                continue;
            }
            if (preg_match('#/v2/payments/captures/([A-Za-z0-9_-]+)#', (string) ($link['href'] ?? ''), $m) === 1) {
                return $m[1];
            }
        }

        return trim((string) data_get($resource, 'supplementary_data.related_ids.capture_id', ''));
    }

    /**
     * Capture ids named in a CUSTOMER.DISPUTE.* resource.
     *
     * @param  array<string, mixed>  $resource
     * @return list<string>
     */
    public static function disputedCaptureIds(array $resource): array
    {
        $ids = [];
        foreach (is_array($resource['disputed_transactions'] ?? null) ? $resource['disputed_transactions'] : [] as $tx) {
            if (is_array($tx)) {
                $id = trim((string) ($tx['seller_transaction_id'] ?? ''));
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * PayPal Billing Plans (hosted subscriptions) and other products this extension does not use.
     * Vault tokens and disputes are handled; shop subscriptions renew through vaulted payment tokens.
     */
    public static function isExcludedEvent(string $eventType): bool
    {
        $type = strtoupper($eventType);
        if (str_starts_with($type, 'CUSTOMER.DISPUTE.') || str_starts_with($type, 'VAULT.PAYMENT-TOKEN.')) {
            return false;
        }
        foreach ([
            'BILLING.',
            'PAYMENT.SALE.',
            'CATALOG.',
            'CUSTOMER.',
            'VAULT.',
            'PAYMENT.PAYOUTS-',
            'INVOICING.',
        ] as $prefix) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }

        return str_contains($type, 'SUBSCRIPTION') || str_contains($type, 'BILLING_AGREEMENT');
    }
}
