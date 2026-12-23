<?php

namespace Modules\Weblytic\Wtspaypal\Support;

use App\Domain\Plugin\Support\PluginHttp;

/**
 * Thin PayPal REST client over PluginHttp (no Composer SDK / cURL).
 * OAuth, Orders v2 (create/get/capture/authorize), Payments v2 (authorization capture/void, refunds),
 * Vault v3 payment tokens and the Webhooks API.
 */
class PaypalApi
{
    public const TRANSPORT_STATUS = 503;

    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        protected PluginHttp $http,
        protected array $values,
    ) {}

    /**
     * Validate credentials the same way Checkout will: request an access token.
     *
     * @return array{ok: bool, message?: string, status?: int, json?: mixed}
     */
    public function authenticateTest(): array
    {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return ['ok' => false, 'message' => 'Client ID and Secret are required for the selected mode.'];
        }

        $response = $this->requestAccessToken();
        $status = (int) ($response['status'] ?? 0);
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];

        if ($status === self::TRANSPORT_STATUS) {
            return [
                'ok' => false,
                'message' => 'Could not reach PayPal. Check outbound network access.',
                'status' => $status,
                'json' => $json,
            ];
        }

        if ($status === 401 || $status === 403) {
            return [
                'ok' => false,
                'message' => 'PayPal rejected these credentials.',
                'status' => $status,
                'json' => $json,
            ];
        }

        $token = trim((string) ($json['access_token'] ?? ''));
        if ($status >= 200 && $status < 300 && $token !== '') {
            return ['ok' => true, 'status' => $status, 'json' => $json];
        }

        return [
            'ok' => false,
            'message' => self::errorMessage($response, 'PayPal credentials could not be verified.'),
            'status' => $status,
            'json' => $json,
        ];
    }

    /**
     * @return array{ok: bool, access_token?: string, message?: string, status?: int, json?: mixed}
     */
    public function getAccessToken(): array
    {
        if (! PaypalSettings::credentialsReady($this->values)) {
            return ['ok' => false, 'message' => 'PayPal is not configured.'];
        }

        $response = $this->requestAccessToken();
        $status = (int) ($response['status'] ?? 0);
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];

        if ($status === self::TRANSPORT_STATUS) {
            return [
                'ok' => false,
                'message' => 'Could not reach PayPal. Check outbound network access.',
                'status' => $status,
                'json' => $json,
            ];
        }

        $token = trim((string) ($json['access_token'] ?? ''));
        if ($status >= 200 && $status < 300 && $token !== '') {
            return [
                'ok' => true,
                'access_token' => $token,
                'status' => $status,
                'json' => $json,
            ];
        }

        if ($status === 401 || $status === 403) {
            return [
                'ok' => false,
                'message' => 'PayPal rejected these credentials.',
                'status' => $status,
                'json' => $json,
            ];
        }

        return [
            'ok' => false,
            'message' => self::errorMessage($response, 'Could not obtain a PayPal access token.'),
            'status' => $status,
            'json' => $json,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: string, json: mixed}
     */
    public function createOrder(array $body, ?string $requestId = null): array
    {
        $headers = ['Prefer' => 'return=representation'];
        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = self::requestId($requestId);
        }

        return $this->authorizedJson('POST', '/v2/checkout/orders', $body, $headers);
    }

    /**
     * Authorize an approved AUTHORIZE-intent order (funds held, captured later).
     *
     * @return array{status: int, body: string, json: mixed}
     */
    public function authorizeOrder(string $orderId, ?string $requestId = null): array
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return self::missing('Order id is required.');
        }
        $headers = ['Prefer' => 'return=representation'];
        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = self::requestId($requestId);
        }

        return $this->authorizedJson('POST', '/v2/checkout/orders/'.rawurlencode($orderId).'/authorize', new \stdClass(), $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: string, json: mixed}
     */
    public function captureAuthorization(string $authorizationId, array $body, ?string $requestId = null): array
    {
        $authorizationId = trim($authorizationId);
        if ($authorizationId === '') {
            return self::missing('Authorization id is required.');
        }
        $headers = ['Prefer' => 'return=representation'];
        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = self::requestId($requestId);
        }

        return $this->authorizedJson(
            'POST',
            '/v2/payments/authorizations/'.rawurlencode($authorizationId).'/capture',
            $body === [] ? new \stdClass() : $body,
            $headers,
        );
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    public function voidAuthorization(string $authorizationId, ?string $requestId = null): array
    {
        $authorizationId = trim($authorizationId);
        if ($authorizationId === '') {
            return self::missing('Authorization id is required.');
        }
        $headers = [];
        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = self::requestId($requestId);
        }

        return $this->authorizedJson(
            'POST',
            '/v2/payments/authorizations/'.rawurlencode($authorizationId).'/void',
            new \stdClass(),
            $headers,
        );
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    public function getCapture(string $captureId): array
    {
        $captureId = trim($captureId);
        if ($captureId === '') {
            return self::missing('Capture id is required.');
        }

        return $this->authorizedJson('GET', '/v2/payments/captures/'.rawurlencode($captureId));
    }

    /**
     * Vault v3: read a saved payment token (404 once it was deleted).
     *
     * @return array{status: int, body: string, json: mixed}
     */
    public function getPaymentToken(string $tokenId): array
    {
        $tokenId = trim($tokenId);
        if ($tokenId === '') {
            return self::missing('Payment token id is required.');
        }

        return $this->authorizedJson('GET', '/v3/vault/payment-tokens/'.rawurlencode($tokenId));
    }

    /**
     * @param  list<string>  $eventTypes
     * @return array{status: int, body: string, json: mixed}
     */
    public function createWebhook(string $url, array $eventTypes): array
    {
        return $this->authorizedJson('POST', '/v1/notifications/webhooks', [
            'url' => $url,
            'event_types' => array_map(static fn (string $name) => ['name' => $name], array_values($eventTypes)),
        ]);
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    public function listWebhooks(): array
    {
        return $this->authorizedJson('GET', '/v1/notifications/webhooks');
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    public function deleteWebhook(string $webhookId): array
    {
        $webhookId = trim($webhookId);
        if ($webhookId === '') {
            return self::missing('Webhook id is required.');
        }

        return $this->authorizedJson('DELETE', '/v1/notifications/webhooks/'.rawurlencode($webhookId));
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    public function getOrder(string $orderId): array
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return [
                'status' => 400,
                'body' => 'Order id is required.',
                'json' => ['message' => 'Order id is required.'],
            ];
        }

        return $this->authorizedJson('GET', '/v2/checkout/orders/'.rawurlencode($orderId));
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    public function captureOrder(string $orderId, ?string $requestId = null): array
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return [
                'status' => 400,
                'body' => 'Order id is required.',
                'json' => ['message' => 'Order id is required.'],
            ];
        }

        $headers = [
            'Prefer' => 'return=representation',
        ];
        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = self::requestId($requestId);
        }

        // Send an empty JSON object so PluginHttp does not turn this into a form POST.
        return $this->authorizedJson(
            'POST',
            '/v2/checkout/orders/'.rawurlencode($orderId).'/capture',
            new \stdClass(),
            $headers,
        );
    }

    /**
     * @param  array<string, mixed>  $body  verify-webhook-signature payload
     * @return array{status: int, body: string, json: mixed}
     */
    public function verifyWebhookSignature(array $body): array
    {
        return $this->authorizedJson('POST', '/v1/notifications/verify-webhook-signature', $body);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: string, json: mixed}
     */
    public function refundCapture(string $captureId, array $body = [], ?string $requestId = null): array
    {
        $captureId = trim($captureId);
        if ($captureId === '') {
            return [
                'status' => 400,
                'body' => 'Capture id is required.',
                'json' => ['message' => 'Capture id is required.'],
            ];
        }

        $headers = ['Prefer' => 'return=representation'];
        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = self::requestId($requestId);
        }

        return $this->authorizedJson(
            'POST',
            '/v2/payments/captures/'.rawurlencode($captureId).'/refund',
            $body,
            $headers,
        );
    }

    /**
     * @param  array<string, mixed>|\stdClass|null  $body
     * @param  array<string, string>  $extraHeaders
     * @return array{status: int, body: string, json: mixed}
     */
    protected function authorizedJson(
        string $method,
        string $path,
        array|\stdClass|null $body = null,
        array $extraHeaders = [],
    ): array {
        $token = $this->getAccessToken();
        if (! ($token['ok'] ?? false)) {
            return [
                'status' => (int) ($token['status'] ?? self::TRANSPORT_STATUS),
                'body' => (string) ($token['message'] ?? 'PayPal authentication failed.'),
                'json' => [
                    'message' => (string) ($token['message'] ?? 'PayPal authentication failed.'),
                ],
            ];
        }

        $url = PaypalSettings::apiHost($this->values).$path;
        $options = [
            'headers' => array_merge([
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token['access_token'],
            ], $extraHeaders),
            'timeout' => 30,
        ];
        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            return $this->http->request($method, $url, $options);
        } catch (\Throwable $e) {
            if (str_ends_with($e::class, 'ValidationException')) {
                return [
                    'status' => self::TRANSPORT_STATUS,
                    'body' => $e->getMessage(),
                    'json' => ['message' => $e->getMessage()],
                ];
            }

            return [
                'status' => self::TRANSPORT_STATUS,
                'body' => $e->getMessage(),
                'json' => ['message' => 'Could not reach PayPal.'],
            ];
        }
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    protected function requestAccessToken(): array
    {
        $url = PaypalSettings::apiHost($this->values).'/v1/oauth2/token';

        try {
            return $this->http->request('POST', $url, [
                'basic_auth' => [
                    PaypalSettings::clientId($this->values),
                    PaypalSettings::secret($this->values),
                ],
                'form' => ['grant_type' => 'client_credentials'],
                'headers' => [
                    'Accept' => 'application/json',
                    'Accept-Language' => 'en_US',
                ],
                'timeout' => 20,
            ]);
        } catch (\Throwable $e) {
            if (str_ends_with($e::class, 'ValidationException')) {
                return [
                    'status' => self::TRANSPORT_STATUS,
                    'body' => $e->getMessage(),
                    'json' => ['message' => $e->getMessage()],
                ];
            }

            return [
                'status' => self::TRANSPORT_STATUS,
                'body' => $e->getMessage(),
                'json' => ['message' => 'Could not reach PayPal.'],
            ];
        }
    }

    public static function requestId(string $requestId): string
    {
        return mb_substr(trim($requestId), 0, 100);
    }

    /**
     * @return array{status: int, body: string, json: mixed}
     */
    protected static function missing(string $message): array
    {
        return ['status' => 400, 'body' => $message, 'json' => ['message' => $message]];
    }

    /**
     * Upper-case error name plus every detail issue, for matching specific PayPal errors.
     *
     * @param  array{status?: int, json?: mixed}  $response
     * @return list<string>
     */
    public static function errorIssues(array $response): array
    {
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        $out = [];
        foreach (['name', 'error'] as $key) {
            if (is_string($json[$key] ?? null) && $json[$key] !== '') {
                $out[] = strtoupper($json[$key]);
            }
        }
        foreach (is_array($json['details'] ?? null) ? $json['details'] : [] as $detail) {
            if (is_array($detail) && is_string($detail['issue'] ?? null) && $detail['issue'] !== '') {
                $out[] = strtoupper($detail['issue']);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * PayPal refused vaulting for this merchant account (feature not enabled / not permitted).
     *
     * @param  array{status?: int, json?: mixed, body?: string}  $response
     */
    public static function isVaultPermissionError(array $response): bool
    {
        $status = (int) ($response['status'] ?? 0);
        if ($status < 400 || $status === self::TRANSPORT_STATUS) {
            return false;
        }
        foreach (self::errorIssues($response) as $issue) {
            if (in_array($issue, ['NOT_AUTHORIZED', 'PERMISSION_DENIED', 'PAYEE_NOT_ENABLED_FOR_VAULT', 'VAULTING_NOT_ENABLED', 'FEATURE_NOT_ENABLED', 'MERCHANT_NOT_ENABLED_FOR_VAULT'], true)
                || str_contains($issue, 'VAULT')) {
                return true;
            }
        }
        $text = strtolower((string) ($response['body'] ?? ''));

        return $status === 403 || str_contains($text, 'vault');
    }

    /**
     * @param  array{status?: int, body?: string, json?: mixed}  $response
     */
    public static function errorMessage(array $response, string $fallback): string
    {
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];

        $details = $json['details'] ?? null;
        if (is_array($details) && $details !== []) {
            $first = $details[0] ?? null;
            if (is_array($first)) {
                $detail = trim((string) ($first['description'] ?? $first['issue'] ?? ''));
                if ($detail !== '') {
                    return $detail;
                }
            }
        }

        foreach (['error_description', 'message', 'error', 'name'] as $key) {
            $value = trim((string) ($json[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        $body = trim((string) ($response['body'] ?? ''));
        if ($body !== '' && strlen($body) < 200) {
            return $body;
        }

        return $fallback;
    }

    /**
     * @param  array<string, mixed>  $orderJson
     */
    public static function approveUrl(array $orderJson): string
    {
        $links = is_array($orderJson['links'] ?? null) ? $orderJson['links'] : [];
        foreach ($links as $link) {
            if (! is_array($link)) {
                continue;
            }
            // 'payer-action' is the approve link when the order carries a payment_source.
            if (in_array($link['rel'] ?? '', ['approve', 'payer-action'], true) && ! empty($link['href'])) {
                return (string) $link['href'];
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $orderJson
     * @return array<string, mixed>|null
     */
    public static function primaryAuthorization(array $orderJson): ?array
    {
        $unit = is_array($orderJson['purchase_units'][0] ?? null) ? $orderJson['purchase_units'][0] : [];
        $authorizations = $unit['payments']['authorizations'] ?? null;
        if (! is_array($authorizations) || $authorizations === []) {
            return null;
        }
        $authorization = $authorizations[0] ?? null;

        return is_array($authorization) ? $authorization : null;
    }

    /**
     * PayPal fee and net amount from a capture's seller_receivable_breakdown.
     *
     * @param  array<string, mixed>  $capture
     * @return array<string, mixed>
     */
    public static function feeBreakdown(array $capture): array
    {
        $breakdown = is_array($capture['seller_receivable_breakdown'] ?? null) ? $capture['seller_receivable_breakdown'] : [];
        $fee = $breakdown['paypal_fee']['value'] ?? null;
        $net = $breakdown['net_amount']['value'] ?? null;
        $out = [];
        if (is_numeric($fee)) {
            $out['paypal_fee'] = round((float) $fee, 2);
            $out['paypal_fee_currency'] = strtoupper((string) ($breakdown['paypal_fee']['currency_code'] ?? ''));
        }
        if (is_numeric($net)) {
            $out['net_amount'] = round((float) $net, 2);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $orderJson
     * @return array<string, mixed>|null
     */
    public static function primaryCapture(array $orderJson): ?array
    {
        $unit = is_array($orderJson['purchase_units'][0] ?? null) ? $orderJson['purchase_units'][0] : [];
        $captures = $unit['payments']['captures'] ?? null;
        if (! is_array($captures) || $captures === []) {
            return null;
        }
        $capture = $captures[0] ?? null;

        return is_array($capture) ? $capture : null;
    }

    /**
     * @param  array{status?: int, json?: mixed}  $response
     */
    public static function isAlreadyCaptured(array $response): bool
    {
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        $name = strtoupper((string) ($json['name'] ?? $json['error'] ?? ''));
        if (in_array($name, ['ORDER_ALREADY_CAPTURED', 'ORDER_ALREADY_AUTHORIZED', 'DUPLICATE_INVOICE_ID'], true)) {
            return true;
        }
        $details = is_array($json['details'] ?? null) ? $json['details'] : [];
        foreach ($details as $detail) {
            if (! is_array($detail)) {
                continue;
            }
            $issue = strtoupper((string) ($detail['issue'] ?? ''));
            if (in_array($issue, ['ORDER_ALREADY_CAPTURED', 'ORDER_ALREADY_AUTHORIZED', 'CAPTURE_ALREADY_EXISTS'], true)) {
                return true;
            }
        }

        return false;
    }
}
