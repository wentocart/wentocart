<?php

namespace App\Domain\Platform\Upgrade;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Security: verify an Ed25519 detached signature on a platform upgrade ZIP before any of it is
 * extracted. Installing a ZIP replaces app/, config/, routes/ ..., so a tampered package is code
 * execution on the shop.
 *
 * Signed message: the ZIP's lowercase hex SHA-256 prefixed with self::MESSAGE_PREFIX (see
 * message()). The signature is base64 of the 64-byte detached signature, shipped as a sidecar
 * `<zip>.sig` (or the release feed's `signature` field). package/release-signing.php produces it.
 *
 * Trusted public keys: config('wento.upgrade.public_keys') (env WENTO_UPGRADE_PUBLIC_KEYS,
 * comma-separated base64). Several keys may be listed so a key can be rotated.
 *
 * Policy:
 *  - a signature that is present but does not verify against any trusted key is always refused;
 *  - no signature (or no trusted keys) is refused when config('wento.upgrade.require_signature')
 *    is true, otherwise allowed with a logged warning and reported as "unsigned".
 */
class UpgradeSignatureVerifier
{
    public const MESSAGE_PREFIX = "wentocart-release-v1\n";

    /**
     * @return array{status: 'verified'|'unsigned', key_index: int|null, sha256: string}
     */
    public function verify(string $zipPath, ?string $signature): array
    {
        if (! is_file($zipPath)) {
            throw new RuntimeException('Release ZIP not found.');
        }
        $sha = strtolower((string) hash_file('sha256', $zipPath));
        $signature = $signature === null ? '' : trim($signature);
        $keys = self::publicKeys();
        $required = (bool) config('wento.upgrade.require_signature', false);

        if ($signature === '') {
            if ($required) {
                Log::error('Platform upgrade refused: release ZIP is not signed.', ['sha256' => $sha]);
                throw new RuntimeException('This shop only installs signed release packages, and this ZIP has no signature (.sig).');
            }
            Log::warning('Platform upgrade: installing an UNSIGNED release ZIP (WENTO_UPGRADE_REQUIRE_SIGNATURE is off).', ['sha256' => $sha]);

            return ['status' => 'unsigned', 'key_index' => null, 'sha256' => $sha];
        }

        $raw = base64_decode($signature, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
            Log::error('Platform upgrade refused: malformed release signature.', ['sha256' => $sha]);
            throw new RuntimeException('The release signature is malformed. Upgrade aborted.');
        }

        if ($keys === []) {
            if ($required) {
                Log::error('Platform upgrade refused: no WENTO_UPGRADE_PUBLIC_KEYS configured to verify the signature.', ['sha256' => $sha]);
                throw new RuntimeException('No release public key is configured (WENTO_UPGRADE_PUBLIC_KEYS), so the signature cannot be verified. Upgrade aborted.');
            }
            Log::warning('Platform upgrade: release ZIP carries a signature but no WENTO_UPGRADE_PUBLIC_KEYS are configured; treating it as unsigned.', ['sha256' => $sha]);

            return ['status' => 'unsigned', 'key_index' => null, 'sha256' => $sha];
        }

        $message = self::message($sha);
        foreach ($keys as $i => $key) {
            if (sodium_crypto_sign_verify_detached($raw, $message, $key)) {
                Log::info('Platform upgrade: release ZIP signature verified.', ['sha256' => $sha, 'key_index' => $i]);

                return ['status' => 'verified', 'key_index' => $i, 'sha256' => $sha];
            }
        }

        Log::error('Platform upgrade refused: release signature does not match any trusted key (tampered ZIP or wrong key).', ['sha256' => $sha]);
        throw new RuntimeException('The release signature is not valid for this ZIP (tampered file or untrusted key). Upgrade aborted.');
    }

    public static function message(string $sha256Hex): string
    {
        return self::MESSAGE_PREFIX.strtolower($sha256Hex);
    }

    /**
     * Raw 32-byte Ed25519 public keys from config. Malformed entries are skipped (and logged).
     *
     * @return list<string>
     */
    public static function publicKeys(): array
    {
        $configured = config('wento.upgrade.public_keys', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        $keys = [];
        foreach ((array) $configured as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            $raw = base64_decode($entry, true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                Log::warning('Ignoring malformed entry in WENTO_UPGRADE_PUBLIC_KEYS (expected base64 of a 32-byte Ed25519 public key).');

                continue;
            }
            $keys[] = $raw;
        }

        return $keys;
    }
}
