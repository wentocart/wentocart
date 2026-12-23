<?php

namespace App\Domain\Auth;

use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Support\ModuleBuses;
use Throwable;

/**
 * Password hashes imported from another shop (customers.legacy_password, "scheme:hash").
 *
 * A migrated customer signs in with their old password: the first successful check
 * stores it as a normal WentoCart password and deletes the imported hash, so each
 * legacy hash is used at most once per customer. Setting a new password (reset,
 * account page, admin) also deletes it.
 *
 * Built-in schemes cover the common sources; an extension with the certified
 * capability auth.password.legacy can register more (ModuleAuth::passwordScheme).
 */
final class LegacyPasswords
{
    /** @var array<string, string> scheme => what the hash value must look like */
    public const SCHEMES = [
        'bcrypt' => 'A $2y$/$2a$/$2b$ hash (PrestaShop 1.7+, Bagisto, Laravel, Magento 1 with bcrypt).',
        'argon2' => 'A $argon2i$ or $argon2id$ hash from PHP password_hash().',
        'phpass' => 'A $P$ or $H$ hash (WordPress / WooCommerce before 6.8, Drupal 7 style).',
        'wordpress' => 'A $wp$2y$ hash (WordPress / WooCommerce 6.8+).',
        'prestashop_md5' => 'COOKIE_KEY:md5 — PrestaShop 1.5/1.6: md5(_COOKIE_KEY_ . password).',
        'magento2' => 'hash:salt:version — Magento 2 (version 0 md5, 1 sha256, 2 or 3 argon2id13).',
        'odoo_pbkdf2' => 'A $pbkdf2-sha512$rounds$salt$hash (Odoo / passlib).',
    ];

    /** @return list<string> */
    public static function schemes(): array
    {
        return array_values(array_unique([...array_keys(self::SCHEMES), ...ModuleBuses::passwordSchemes()]));
    }

    public static function supports(string $scheme): bool
    {
        return in_array($scheme, self::schemes(), true);
    }

    public static function encode(string $scheme, string $hash): string
    {
        return $scheme.':'.$hash;
    }

    /**
     * Check $password against the customer's imported hash. On success the password
     * becomes the customer's WentoCart password and the imported hash is removed.
     */
    public static function upgrade(Customer $customer, string $password): bool
    {
        $stored = (string) ($customer->legacy_password ?? '');
        if ($stored === '' || $password === '' || ! str_contains($stored, ':')) {
            return false;
        }
        [$scheme, $hash] = explode(':', $stored, 2);
        if (! self::verify($scheme, $hash, $password)) {
            return false;
        }
        $customer->forceFill(['password' => $password, 'legacy_password' => null])->save();

        return true;
    }

    public static function verify(string $scheme, string $hash, string $password): bool
    {
        try {
            return match ($scheme) {
                'bcrypt', 'argon2' => password_verify($password, $hash),
                'phpass' => self::phpass($password, $hash),
                'wordpress' => str_starts_with($hash, '$wp')
                    && password_verify(base64_encode(hash_hmac('sha384', $password, 'wp-sha384', true)), substr($hash, 3)),
                'prestashop_md5' => self::prestashopMd5($password, $hash),
                'magento2' => self::magento2($password, $hash),
                'odoo_pbkdf2' => self::pbkdf2Sha512($password, $hash),
                default => ModuleBuses::verifyPasswordScheme($scheme, $hash, $password),
            };
        } catch (Throwable) {
            return false;
        }
    }

    private static function prestashopMd5(string $password, string $value): bool
    {
        $pos = strrpos($value, ':');
        if ($pos === false) {
            return false;
        }

        return hash_equals(strtolower(substr($value, $pos + 1)), md5(substr($value, 0, $pos).$password));
    }

    private static function magento2(string $password, string $value): bool
    {
        $parts = explode(':', $value);
        if (count($parts) < 3) {
            return false;
        }
        [$hash, $salt, $version] = [$parts[0], $parts[1], (int) $parts[2]];
        $computed = match ($version) {
            0 => md5($salt.$password),
            1 => hash('sha256', $salt.$password),
            2, 3 => function_exists('sodium_crypto_pwhash') ? bin2hex(sodium_crypto_pwhash(
                SODIUM_CRYPTO_SIGN_SEEDBYTES,
                $password,
                substr($salt, 0, SODIUM_CRYPTO_PWHASH_SALTBYTES),
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            )) : null,
            default => null,
        };

        return $computed !== null && hash_equals(strtolower($hash), $computed);
    }

    /** passlib pbkdf2_sha512: $pbkdf2-sha512$rounds$salt$checksum, "adapted" base64. */
    private static function pbkdf2Sha512(string $password, string $value): bool
    {
        if (! preg_match('/^\$pbkdf2-sha512\$(\d+)\$([A-Za-z0-9.\/]+)\$([A-Za-z0-9.\/]+)$/', $value, $m)) {
            return false;
        }
        $decode = fn (string $s) => base64_decode(strtr($s, '.', '+').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        $salt = $decode($m[2]);
        $expected = $decode($m[3]);
        if ($salt === false || $expected === false || (int) $m[1] < 1 || (int) $m[1] > 5000000) {
            return false;
        }

        return hash_equals($expected, hash_pbkdf2('sha512', $password, $salt, (int) $m[1], strlen($expected), true));
    }

    /** Portable phpass ($P$ / $H$), as used by WordPress before 6.8. */
    private static function phpass(string $password, string $hash): bool
    {
        if (strlen($hash) !== 34 || ! in_array(substr($hash, 0, 3), ['$P$', '$H$'], true)) {
            return false;
        }
        $itoa = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $log2 = strpos($itoa, $hash[3]);
        if ($log2 === false || $log2 < 7 || $log2 > 30) {
            return false;
        }
        $count = 1 << $log2;
        $salt = substr($hash, 4, 8);
        $digest = md5($salt.$password, true);
        do {
            $digest = md5($digest.$password, true);
        } while (--$count);

        $out = '';
        $i = 0;
        do {
            $value = ord($digest[$i++]);
            $out .= $itoa[$value & 0x3F];
            if ($i < 16) {
                $value |= ord($digest[$i]) << 8;
            }
            $out .= $itoa[($value >> 6) & 0x3F];
            if ($i++ >= 16) {
                break;
            }
            if ($i < 16) {
                $value |= ord($digest[$i]) << 16;
            }
            $out .= $itoa[($value >> 12) & 0x3F];
            if ($i++ >= 16) {
                break;
            }
            $out .= $itoa[($value >> 18) & 0x3F];
        } while ($i < 16);

        return hash_equals($hash, substr($hash, 0, 12).$out);
    }
}
