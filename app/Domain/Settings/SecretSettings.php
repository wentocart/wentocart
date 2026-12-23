<?php

namespace App\Domain\Settings;

use App\Casts\EncryptedSecret;
use App\Casts\EncryptedSecretsJson;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security: secret settings (gateway keys, SMTP/SMS/storage/search credentials, extension API
 * keys) are stored encrypted with APP_KEY in `settings` and `plugin_settings`, so a database dump,
 * a backup or a SELECT on those tables no longer hands out working credentials.
 *
 * Encryption happens centrally: Setting::setValue / Setting::getValue for shop settings, and the
 * PluginSetting model for extension settings. Callers keep reading and writing plain values.
 *
 * - Reads are decrypt-or-plain, so rows written before this change keep working.
 * - Writes never double-encrypt: a value that already decrypts (for example `mail.password` and
 *   the social-login secrets, which their writers encrypt themselves) is stored as given. Their
 *   readers still try Crypt::decryptString and fall back to the plain value they now receive.
 * - Public values that merely contain "key" (publishable keys, client keys, site keys, app ids,
 *   access key ids) are not secrets and stay plain.
 */
final class SecretSettings
{
    /** Shop setting keys (without the `shop.N.` / `group.N.` prefix) that hold a secret. */
    public const KEYS = [
        'payments.stripe_secret_key',
        'payments.paypal.secret',
        'payments.razorpay.key_secret',
        'auth.sms_twilio_token',
        'storage.secret',
        'search.algolia_api_key',
        'search.meilisearch_key',
        'search.elasticsearch_pass',
        'mail.password',
        'ai.api_key',
    ];

    /**
     * Last dotted segment of a shop setting key that marks a secret (e.g.
     * `customers.social.google.secret`). Deliberately narrow: flags such as
     * `auth.login_email_password` or `api.integration.one_token_per_admin` are not secrets.
     */
    private const SHOP_SEGMENT = '/^(?:secret|password|passphrase|client_secret|api_secret|secret_key|key_secret|api_key|apikey|private_key|access_token|auth_token|refresh_token|api_token|webhook_secret|signing_secret|signing_key)$/';

    /**
     * Extension setting keys that hold a secret (substring match, case-insensitive): e.g.
     * api_key, live_secret_key, client_secret, access_token, api_password, salt_key,
     * transaction_key, account_pin. Not matched: publishable_key, client_key, public_key,
     * client_id, salt_index.
     */
    private const PLUGIN_PATTERN = '/secret|password|passphrase|private_key|api_?key|_token$|^token$|access_token|auth_token|refresh_token|signing_key|salt_key|transaction_key|account_pin|license_key/i';

    public static function isSecretKey(string $key): bool
    {
        $name = (string) preg_replace('/^(?:shop|group)\.\d+\./', '', $key);
        if (in_array($name, self::KEYS, true)) {
            return true;
        }
        $pos = strrpos($name, '.');
        if ($pos === false) {
            // Undotted shop settings are legacy shop identity keys (shop_name, …), never secrets.
            return false;
        }

        return preg_match(self::SHOP_SEGMENT, substr($name, $pos + 1)) === 1;
    }

    public static function isSecretPluginKey(string $key): bool
    {
        return $key !== '' && preg_match(self::PLUGIN_PATTERN, $key) === 1;
    }

    /** Encrypt a plain string for storage; empty and already-encrypted values pass through. */
    public static function seal(string $value): string
    {
        if ($value === '' || EncryptedSecretsJson::isCiphertext($value)) {
            return $value;
        }

        return Crypt::encryptString($value);
    }

    public static function reveal(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return EncryptedSecret::decryptOrPlain($value);
    }

    /**
     * plugin_settings.value is JSON. A secret string is stored as a JSON string holding the
     * ciphertext, so the column stays valid JSON for raw readers.
     */
    public static function sealPluginValue(string $key, mixed $raw): mixed
    {
        if (! is_string($raw) || ! self::isSecretPluginKey($key)) {
            return $raw;
        }
        $decoded = json_decode($raw, true);
        if (! is_string($decoded) || $decoded === '' || EncryptedSecretsJson::isCiphertext($decoded)) {
            return $raw;
        }

        return json_encode(Crypt::encryptString($decoded));
    }

    public static function revealPluginValue(string $key, mixed $raw): mixed
    {
        if (! is_string($raw) || ! self::isSecretPluginKey($key)) {
            return $raw;
        }
        $decoded = json_decode($raw, true);
        if (! is_string($decoded) || $decoded === '') {
            return $raw;
        }
        $plain = EncryptedSecret::decryptOrPlain($decoded);

        return $plain === $decoded ? $raw : json_encode($plain, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Encrypt existing plaintext secret rows in `settings` and `plugin_settings`. Idempotent and
     * chunked; used by the upgrade patch and the dev migration. Returns the number of rows changed.
     */
    public static function encryptExistingRows(): int
    {
        $changed = 0;

        if (Schema::hasTable('settings')) {
            DB::table('settings')->select(['id', 'key', 'value'])->orderBy('id')
                ->chunkById(200, function ($rows) use (&$changed) {
                    foreach ($rows as $row) {
                        if (! is_string($row->value) || $row->value === '' || ! self::isSecretKey((string) $row->key)) {
                            continue;
                        }
                        $sealed = self::seal($row->value);
                        if ($sealed !== $row->value) {
                            DB::table('settings')->where('id', $row->id)->update(['value' => $sealed]);
                            $changed++;
                        }
                    }
                });
            try {
                Cache::forget('wento.settings');
            } catch (\Throwable) {
                // Cache is optional.
            }
        }

        if (Schema::hasTable('plugin_settings')) {
            DB::table('plugin_settings')->select(['id', 'key', 'value'])->orderBy('id')
                ->chunkById(200, function ($rows) use (&$changed) {
                    foreach ($rows as $row) {
                        $sealed = self::sealPluginValue((string) $row->key, $row->value);
                        if ($sealed !== $row->value) {
                            DB::table('plugin_settings')->where('id', $row->id)->update(['value' => $sealed]);
                            $changed++;
                        }
                    }
                });
        }

        return $changed;
    }
}
