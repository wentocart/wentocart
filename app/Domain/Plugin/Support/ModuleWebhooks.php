<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use InvalidArgumentException;

/**
 * Inbound webhooks for extensions (tracking updates, messaging, CRM callbacks), at
 * `/api/v1/extensions/{vendor}/{name}/webhooks/{key}`. Needs `webhooks.receive`.
 *
 * The handler gets ['method', 'body' (raw string), 'json' (decoded or null), 'headers' (lower-case names, no
 * cookies), 'query', 'ip'] and returns null (200, empty), an array (JSON) or ['status' => 2xx|4xx, 'body' =>
 * array|string]. Verify the sender yourself, for example with verifyHmac(); the endpoint is public.
 */
class ModuleWebhooks
{
    public function __construct(protected PluginManifest $manifest) {}

    public function receive(string $key, callable $handler): void
    {
        if (! $this->manifest->can(Capabilities::WEBHOOKS_RECEIVE)) {
            throw new InvalidArgumentException('This app did not declare webhooks.receive.');
        }
        ModuleBuses::registerWebhook($this->manifest, self::normalizeKey($key), $handler);
    }

    /** The public address to give the sender. */
    public function url(string $key): string
    {
        return url('/api/v1/extensions/'.$this->manifest->vendor.'/'.$this->manifest->name.'/webhooks/'.self::normalizeKey($key));
    }

    /**
     * Constant-time HMAC check. $signature may carry a "sha256=" style prefix.
     */
    public static function verifyHmac(string $secret, string $body, string $signature, string $algo = 'sha256', bool $base64 = false): bool
    {
        if ($secret === '' || $signature === '' || ! in_array($algo, hash_hmac_algos(), true)) {
            return false;
        }
        $signature = preg_replace('/^[a-z0-9]+=/i', '', trim($signature)) ?? '';
        $raw = hash_hmac($algo, $body, $secret, true);
        $expected = $base64 ? base64_encode($raw) : bin2hex($raw);

        return hash_equals($expected, $base64 ? $signature : strtolower($signature));
    }

    public static function normalizeKey(string $key): string
    {
        $key = strtolower(trim($key));
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,47}$/', $key)) {
            throw new InvalidArgumentException('A webhook key is 1-48 characters: a-z, 0-9, - and _.');
        }

        return $key;
    }
}
