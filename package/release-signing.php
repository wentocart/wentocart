<?php

/**
 * Ed25519 signing for WentoCart release ZIPs (standalone, needs only PHP with sodium).
 *
 *   php package/release-signing.php keygen <secret-key-file>
 *       Writes a new base64 secret key to <secret-key-file> (mode 0600, must not exist yet)
 *       and prints the base64 public key for WENTO_UPGRADE_PUBLIC_KEYS.
 *   php package/release-signing.php sign <secret-key-file> <zip> [<sig-out>]
 *       Writes the base64 detached signature to <sig-out> (default <zip>.sig).
 *   php package/release-signing.php verify <public-key-base64> <zip> [<sig-file>]
 *       Exit 0 when the signature verifies.
 *
 * Signed message = "wentocart-release-v1\n" . lowercase hex SHA-256 of the ZIP. Keep this in
 * step with App\Domain\Platform\Upgrade\UpgradeSignatureVerifier::message().
 */
const PREFIX = "wentocart-release-v1\n";

function fail(string $msg): never
{
    fwrite(STDERR, $msg.PHP_EOL);
    exit(1);
}

function message_for(string $zip): string
{
    if (! is_file($zip)) {
        fail("ZIP not found: {$zip}");
    }

    return PREFIX.strtolower((string) hash_file('sha256', $zip));
}

function read_secret_key(string $path): string
{
    if (! is_file($path)) {
        fail("Secret key file not found: {$path}");
    }
    $raw = base64_decode(trim((string) file_get_contents($path)), true);
    if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fail('Secret key file must hold the base64 of a 64-byte Ed25519 secret key (from keygen).');
    }

    return $raw;
}

if (! function_exists('sodium_crypto_sign_detached')) {
    fail('PHP sodium extension is required.');
}

$cmd = $argv[1] ?? '';
switch ($cmd) {
    case 'keygen':
        $out = $argv[2] ?? fail('Usage: keygen <secret-key-file>');
        if (file_exists($out)) {
            fail("Refusing to overwrite existing file: {$out}");
        }
        $pair = sodium_crypto_sign_keypair();
        $old = umask(0077);
        $ok = file_put_contents($out, base64_encode(sodium_crypto_sign_secretkey($pair)).PHP_EOL);
        umask($old);
        if ($ok === false) {
            fail("Could not write {$out}");
        }
        chmod($out, 0600);
        echo 'Secret key written to '.$out.' (mode 0600). Keep it out of the repository and off shop servers.'.PHP_EOL;
        echo 'Public key (add to WENTO_UPGRADE_PUBLIC_KEYS):'.PHP_EOL;
        echo base64_encode(sodium_crypto_sign_publickey($pair)).PHP_EOL;
        exit(0);

    case 'sign':
        $keyFile = $argv[2] ?? fail('Usage: sign <secret-key-file> <zip> [<sig-out>]');
        $zip = $argv[3] ?? fail('Usage: sign <secret-key-file> <zip> [<sig-out>]');
        $sigOut = $argv[4] ?? $zip.'.sig';
        $sig = sodium_crypto_sign_detached(message_for($zip), read_secret_key($keyFile));
        if (file_put_contents($sigOut, base64_encode($sig).PHP_EOL) === false) {
            fail("Could not write {$sigOut}");
        }
        echo 'Signature written to '.$sigOut.PHP_EOL;
        exit(0);

    case 'verify':
        $pub = base64_decode(trim($argv[2] ?? ''), true);
        $zip = $argv[3] ?? fail('Usage: verify <public-key-base64> <zip> [<sig-file>]');
        $sigFile = $argv[4] ?? $zip.'.sig';
        if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            fail('Public key must be base64 of 32 bytes.');
        }
        $sig = base64_decode(trim((string) @file_get_contents($sigFile)), true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            fail("Missing or malformed signature file: {$sigFile}");
        }
        if (! sodium_crypto_sign_verify_detached($sig, message_for($zip), $pub)) {
            fail('Signature does NOT verify.');
        }
        echo 'Signature OK.'.PHP_EOL;
        exit(0);

    default:
        fail("Usage: php package/release-signing.php keygen|sign|verify ...");
}
