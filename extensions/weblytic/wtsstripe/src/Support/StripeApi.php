<?php

namespace Modules\Weblytic\Wtsstripe\Support;

use App\Domain\Plugin\Support\PluginHttp;

class StripeApi
{
    public const TRANSPORT_STATUS = 503;
    public function __construct(
        protected PluginHttp $http,
        protected string $secretKey,
    ) {}

    /**
     * @param  array<string, mixed>  $form
     * @return array{status: int, json: mixed}
     */
    public function post(string $path, array $form, array $headers = []): array
    {
        $options = [
            'basic_auth' => [$this->secretKey, ''],
            'form' => $form,
        ];
        if ($headers !== []) {
            $options['headers'] = $headers;
        }

        return $this->request('POST', 'https://api.stripe.com/v1/'.$path, $options);
    }

    /**
     * POST with a Stripe idempotency key: a retried call returns the first result instead of acting twice.
     *
     * @param  array<string, mixed>  $form
     * @return array{status: int, json: mixed}
     */
    public function postIdempotent(string $path, array $form, string $key): array
    {
        $key = trim($key);

        return $this->post($path, $form, $key !== '' ? ['Idempotency-Key' => substr($key, 0, 255)] : []);
    }

    /**
     * @return array{status: int, json: mixed}
     */
    public function delete(string $path): array
    {
        return $this->request('DELETE', 'https://api.stripe.com/v1/'.$path, [
            'basic_auth' => [$this->secretKey, ''],
        ]);
    }

    /** True for a 2xx answer from Stripe. */
    public static function ok(array $response): bool
    {
        $status = (int) ($response['status'] ?? 0);

        return $status >= 200 && $status < 300;
    }

    /** @return array<string, mixed> */
    public static function json(array $response): array
    {
        return is_array($response['json'] ?? null) ? $response['json'] : [];
    }

    /**
     * @return array{status: int, json: mixed}
     */
    public function get(string $path, array $query = []): array
    {
        $url = 'https://api.stripe.com/v1/'.$path;
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        return $this->request('GET', $url, [
            'basic_auth' => [$this->secretKey, ''],
            'query' => $query,
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{status: int, body: string, json: mixed}
     */
    protected function request(string $method, string $url, array $options = []): array
    {
        try {
            return $this->http->request($method, $url, $options);
        } catch (\Throwable $e) {
            if (! str_ends_with($e::class, 'ConnectionException')) {
                throw $e;
            }

            return [
                'status' => self::TRANSPORT_STATUS,
                'body' => '',
                'json' => ['error' => ['type' => 'connection_error', 'message' => 'Unable to reach Stripe.']],
            ];
        }
    }

    public function errorMessage(array $response, string $fallback): string
    {
        return self::parseError($response, $fallback);
    }

    public static function parseError(array $response, string $fallback): string
    {
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];

        return is_array($json['error'] ?? null)
            ? (string) ($json['error']['message'] ?? $fallback)
            : $fallback;
    }
}
