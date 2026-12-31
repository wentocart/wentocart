<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Security\SafeUrl;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Capability-gated HTTP client for certified extensions (http.outbound).
 */
class PluginHttp
{
    public function __construct(protected PluginManifest $manifest) {}

    /**
     * Give at most one body: json, form, body (raw text such as XML, with content_type) or files (with form for the text
     * fields next to them).
     *
     * @param  array<string, mixed>  $options  headers, query, json, form, body, content_type, basic_auth [user, pass], timeout,
     *                                         files: list<array{name: string, contents: string, filename?: string, type?: string}>
     * @return array{status: int, body: string, json: mixed, headers: array<string, string>} header names in lower case
     *                                                                                       (several values joined by ", ", set-cookie by a line break)
     */
    public function request(string $method, string $url, array $options = []): array
    {
        if (
            ! $this->manifest->can(Capabilities::HTTP_OUTBOUND)
            && ! $this->manifest->can(Capabilities::PAYMENT_DRIVER)
            && ! $this->manifest->can(Capabilities::SHIPPING_DRIVER)
        ) {
            throw ValidationException::withMessages(['http' => 'This extension cannot make outbound HTTP calls.']);
        }

        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        $allowed = array_map('strtolower', $this->manifest->outboundHosts);
        if ($allowed !== [] && $host !== '' && ! in_array($host, $allowed, true)) {
            throw ValidationException::withMessages(['http' => 'Host '.$host.' is not in outbound_hosts.']);
        }
        if (! str_starts_with($url, 'https://')) {
            throw ValidationException::withMessages(['http' => 'Only https outbound URLs are allowed.']);
        }
        try {
            SafeUrl::assertPublicHttp($url);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['http' => $e->getMessage()]);
        }

        $pending = Http::timeout((int) ($options['timeout'] ?? 30))
            ->withOptions(['allow_redirects' => false])
            ->withHeaders($options['headers'] ?? []);
        if (! empty($options['basic_auth']) && is_array($options['basic_auth'])) {
            $pending = $pending->withBasicAuth((string) $options['basic_auth'][0], (string) ($options['basic_auth'][1] ?? ''));
        }

        $method = strtoupper($method);
        if (! in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new RuntimeException('Unsupported HTTP method.');
        }
        $response = $pending->send($method, $this->withQuery($url, $options['query'] ?? []), $this->payload($pending, $method, $options));

        $body = $response->body();
        $json = null;
        try {
            $json = $response->json();
        } catch (\Throwable) {
            $json = null;
        }

        return [
            'status' => $response->status(),
            'body' => $body,
            'json' => $json,
            'headers' => $this->headers($response->headers()),
        ];
    }

    /**
     * Put the body on the request and return the options that send() needs for it.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function payload(PendingRequest $pending, string $method, array $options): array
    {
        $files = is_array($options['files'] ?? null) ? $options['files'] : [];
        if ((int) isset($options['json']) + (int) isset($options['body']) + (int) ($files !== [] || isset($options['form'])) > 1) {
            throw new InvalidArgumentException('Give the request one body: json, form, body or files.');
        }
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return [];
        }
        if (isset($options['json'])) {
            $pending->asJson();

            return ['json' => $options['json']];
        }
        if (isset($options['body'])) {
            if (! is_string($options['body'])) {
                throw new InvalidArgumentException('body must be a text; use json or form for arrays.');
            }
            $pending->withBody($options['body'], (string) ($options['content_type'] ?? 'text/plain'));

            return [];
        }
        $form = is_array($options['form'] ?? null) ? $options['form'] : [];
        if ($files !== []) {
            foreach ($files as $file) {
                // Only contents: an extension never names a path on the server here.
                if (! is_array($file) || ! is_string($file['name'] ?? null) || $file['name'] === '' || ! is_string($file['contents'] ?? null)) {
                    throw new InvalidArgumentException('Each file needs a name and its contents.');
                }
                $type = trim((string) ($file['type'] ?? ''));
                $pending->attach($file['name'], $file['contents'], basename((string) ($file['filename'] ?? $file['name'])), $type !== '' ? ['Content-Type' => $type] : []);
            }
            $fields = [];
            foreach ($form as $name => $value) {
                if ($value !== null && ! is_scalar($value)) {
                    throw new InvalidArgumentException('Text fields next to files must be plain values.');
                }
                $fields[] = ['name' => (string) $name, 'contents' => is_bool($value) ? ($value ? '1' : '0') : (string) $value];
            }

            return ['multipart' => $fields];
        }
        if ($method === 'DELETE' && $form === []) {
            return [];
        }
        $pending->asForm();

        return ['form_params' => $form];
    }

    /** Add query values to an address without losing the ones it has already (next-page links). */
    private function withQuery(string $url, mixed $query): string
    {
        $extra = is_array($query) ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ltrim((string) $query, '?&');
        if ($extra === '') {
            return $url;
        }
        [$address, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        $address .= (str_contains($address, '?') ? (preg_match('/[?&]$/', $address) === 1 ? '' : '&') : '?').$extra;

        return $address.($fragment !== null ? '#'.$fragment : '');
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     * @return array<string, string>
     */
    private function headers(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $values) {
            $name = strtolower((string) $name);
            $flat[$name] = implode($name === 'set-cookie' ? "\n" : ', ', (array) $values);
        }

        return $flat;
    }
}
