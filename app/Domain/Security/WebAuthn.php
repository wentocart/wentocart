<?php

namespace App\Domain\Security;

use App\Domain\Installer\Models\ShopUrl;
use App\Domain\Security\Models\WebAuthnCredential;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class WebAuthn
{
    private const FLAG_UP = 0x01;

    private const FLAG_UV = 0x04;

    private const FLAG_AT = 0x40;

    private const FLAG_ED = 0x80;

    private const ALG_ES256 = -7;

    private const ALG_RS256 = -257;

    /** Sent to the browser in the options; 'required' makes the UV flag mandatory. */
    protected string $userVerification = 'preferred';

    /**
     * @return array<string, mixed>
     */
    public function registerOptions(Model $user): array
    {
        $challenge = $this->challenge('webauthn.register');

        return [
            'rp' => [
                'name' => (string) config('wento.name', config('app.name')),
                'id' => $this->rpId(),
            ],
            'user' => [
                'id' => $this->b64u(pack('N', (int) $user->getKey())),
                'name' => (string) ($user->email ?? ('user-'.$user->getKey())),
                'displayName' => (string) ($user->name ?? $user->email ?? 'User'),
            ],
            'challenge' => $challenge,
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257],
            ],
            'timeout' => 60000,
            'attestation' => 'none',
            'authenticatorSelection' => [
                'residentKey' => 'preferred',
                'userVerification' => $this->userVerification,
            ],
            'excludeCredentials' => $user->webauthnCredentials()->get()->map(fn (WebAuthnCredential $row) => [
                'type' => 'public-key',
                'id' => $row->credential_id,
            ])->all(),
        ];
    }

    /**
     * Registers a passkey from the browser's attestation response.
     *
     * The credential id, public key and initial counter all come from the authenticator data
     * inside `attestation_object`; any `public_key` / `authenticator_data` the client also sends
     * is ignored. Attestation statements: the options ask for attestation "none", so we do not
     * check authenticator provenance. "none" is accepted; "packed" self-attestation (no x5c) has
     * its signature verified with the credential key; every other known format (packed with x5c,
     * fido-u2f, tpm, android-key, android-safetynet, apple) is treated like "none" and its
     * statement ignored. Unknown formats are refused.
     *
     * @param  array<string, mixed>  $payload
     */
    public function register(Model $user, array $payload): WebAuthnCredential
    {
        $client = $this->clientData($payload['client_data_json'] ?? '', 'webauthn.create');
        $this->assertChallenge($client, 'webauthn.register');
        $this->assertOrigin($client);
        $attestation = $this->attestation(is_string($payload['attestation_object'] ?? null) ? $payload['attestation_object'] : '');
        $authData = $attestation['authData'];
        $count = $this->checkAuthenticatorData($authData);
        $parsed = $this->attestedCredential($authData);

        $credentialId = $this->b64u($parsed['id']);
        $reported = is_string($payload['credential_id'] ?? null) ? $this->normalizeId($payload['credential_id']) : '';
        if ($reported === '' || ! hash_equals($credentialId, $reported)) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }
        $publicKey = $this->coseKeyToPem($parsed['key']);
        $this->checkAttestationStatement(
            $attestation['fmt'],
            $attestation['attStmt'],
            $authData.hash('sha256', $this->b64uDec((string) $payload['client_data_json']), true),
            $publicKey,
            (int) $parsed['key'][3],
        );

        if (WebAuthnCredential::query()->where('credential_id', $credentialId)->exists()) {
            throw ValidationException::withMessages(['passkey' => 'That passkey is already registered.']);
        }

        return $user->webauthnCredentials()->create([
            'credential_id' => $credentialId,
            'public_key' => $publicKey,
            'sign_count' => $count,
            'name' => (string) ($payload['name'] ?? 'Passkey'),
        ]);
    }

    /**
     * @return array{fmt: string, attStmt: array<int|string, mixed>, authData: string}
     */
    protected function attestation(string $encoded): array
    {
        $raw = $this->b64uDec($encoded);
        try {
            $object = $raw === '' ? null : Cbor::decodeAll($raw);
        } catch (InvalidArgumentException) {
            $object = null;
        }
        if (! is_array($object)
            || ! is_string($object['fmt'] ?? null)
            || ! is_array($object['attStmt'] ?? null)
            || ! (($object['authData'] ?? null) instanceof CborBytes)) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }

        return ['fmt' => $object['fmt'], 'attStmt' => $object['attStmt'], 'authData' => $object['authData']->value];
    }

    /**
     * Reads attestedCredentialData (aaguid, credential id, COSE key) from registration authData.
     *
     * @return array{aaguid: string, id: string, key: array<int|string, mixed>}
     */
    protected function attestedCredential(string $authData): array
    {
        $flags = ord($authData[32]);
        if (($flags & self::FLAG_AT) === 0 || strlen($authData) < 55) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }
        $aaguid = substr($authData, 37, 16);
        $idLength = unpack('n', substr($authData, 53, 2))[1];
        if ($idLength < 1 || $idLength > 1023 || strlen($authData) < 55 + $idLength + 1) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }
        $id = substr($authData, 55, $idLength);
        $offset = 55 + $idLength;
        try {
            $key = Cbor::decode($authData, $offset);
            if (($flags & self::FLAG_ED) !== 0) {
                // Extension outputs follow the key and must be one CBOR map ending the buffer.
                $extensions = Cbor::decode($authData, $offset);
                if (! is_array($extensions)) {
                    throw new InvalidArgumentException('extensions');
                }
            }
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }
        if ($offset !== strlen($authData) || ! is_array($key)) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }

        return ['aaguid' => $aaguid, 'id' => $id, 'key' => $key];
    }

    /**
     * Converts a COSE_Key to the PEM SubjectPublicKeyInfo that assert() verifies with.
     * ES256 (EC2 / P-256) and RS256 (RSA, at least 2048 bits) only.
     *
     * @param  array<int|string, mixed>  $cose
     */
    protected function coseKeyToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        if ($kty === 2 && $alg === self::ALG_ES256) {
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (($cose[-1] ?? null) !== 1 || ! $x instanceof CborBytes || ! $y instanceof CborBytes
                || strlen($x->value) !== 32 || strlen($y->value) !== 32) {
                throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
            }
            // SubjectPublicKeyInfo for id-ecPublicKey / prime256v1 with an uncompressed point.
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$x->value.$y->value;
        } elseif ($kty === 3 && $alg === self::ALG_RS256) {
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (! $n instanceof CborBytes || ! $e instanceof CborBytes
                || ltrim($n->value, "\0") === '' || ltrim($e->value, "\0") === '') {
                throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
            }
            $rsaKey = $this->derSequence($this->derInteger($n->value).$this->derInteger($e->value));
            $der = $this->derSequence(
                $this->derSequence(hex2bin('06092a864886f70d0101010500'))
                .$this->derTlv(0x03, "\0".$rsaKey)
            );
        } else {
            throw ValidationException::withMessages([
                'passkey' => 'This passkey uses an unsupported algorithm. Use a passkey that supports ES256 or RS256.',
            ]);
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n".trim(chunk_split(base64_encode($der), 64, "\n"))."\n-----END PUBLIC KEY-----\n";
        // OpenSSL rejects EC points that are not on the curve.
        $parsed = openssl_pkey_get_public($pem);
        $details = $parsed ? openssl_pkey_get_details($parsed) : false;
        if (! $details || ($kty === 3 && ($details['bits'] ?? 0) < 2048)) {
            throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
        }

        return $pem;
    }

    /**
     * @param  array<int|string, mixed>  $statement
     */
    protected function checkAttestationStatement(string $fmt, array $statement, string $signed, string $publicKey, int $alg): void
    {
        $ignored = ['fido-u2f', 'tpm', 'android-key', 'android-safetynet', 'apple'];
        if ($fmt === 'none') {
            if ($statement !== []) {
                throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
            }

            return;
        }
        if ($fmt === 'packed' && ! array_key_exists('x5c', $statement)) {
            // Self attestation: signed with the credential key itself.
            $sig = $statement['sig'] ?? null;
            if (($statement['alg'] ?? null) !== $alg || ! $sig instanceof CborBytes
                || openssl_verify($signed, $sig->value, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
                throw ValidationException::withMessages(['passkey' => 'Passkey attestation was rejected.']);
            }

            return;
        }
        if ($fmt === 'packed' || in_array($fmt, $ignored, true)) {
            // Certificate-based attestation: we asked for "none" and keep no trust anchors,
            // so the statement is ignored exactly as if the browser had stripped it.
            return;
        }

        throw ValidationException::withMessages(['passkey' => 'That passkey could not be read.']);
    }

    private function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if (ord($bytes[0]) & 0x80) {
            $bytes = "\0".$bytes;
        }

        return $this->derTlv(0x02, $bytes);
    }

    private function derSequence(string $content): string
    {
        return $this->derTlv(0x30, $content);
    }

    private function derTlv(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag).chr($length).$content;
        }
        $lenBytes = ltrim(pack('N', $length), "\0");

        return chr($tag).chr(0x80 | strlen($lenBytes)).$lenBytes.$content;
    }

    /**
     * @return array<string, mixed>
     */
    public function assertionOptions(?Model $user = null): array
    {
        $allow = [];
        if ($user) {
            $allow = $user->webauthnCredentials()->get()->map(fn (WebAuthnCredential $row) => [
                'type' => 'public-key',
                'id' => $row->credential_id,
            ])->all();
        }

        return [
            'challenge' => $this->challenge('webauthn.assert'),
            'timeout' => 60000,
            'rpId' => $this->rpId(),
            'userVerification' => $this->userVerification,
            'allowCredentials' => $allow,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function assert(Model $user, array $payload): WebAuthnCredential
    {
        $client = $this->clientData($payload['client_data_json'] ?? '', 'webauthn.get');
        $this->assertChallenge($client, 'webauthn.assert');
        $this->assertOrigin($client);
        $credentialId = $this->normalizeId((string) ($payload['credential_id'] ?? ''));
        $credential = $user->webauthnCredentials()->where('credential_id', $credentialId)->first();
        if (! $credential) {
            throw ValidationException::withMessages(['passkey' => 'Unknown passkey.']);
        }
        $authData = $this->b64uDec((string) ($payload['authenticator_data'] ?? ''));
        $signature = $this->b64uDec((string) ($payload['signature'] ?? ''));
        $clientJson = $this->b64uDec((string) ($payload['client_data_json'] ?? ''));
        if ($authData === '' || $signature === '' || $clientJson === '') {
            throw ValidationException::withMessages(['passkey' => 'Incomplete passkey assertion.']);
        }
        $count = $this->checkAuthenticatorData($authData);
        $payloadHash = $authData.hash('sha256', $clientJson, true);
        $ok = openssl_verify($payloadHash, $signature, $credential->public_key, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw ValidationException::withMessages(['passkey' => 'Passkey signature was rejected.']);
        }
        // Authenticators that keep a counter must move it forward on every use; a
        // repeated or lower value points at a cloned key or a replayed assertion.
        $stored = (int) $credential->sign_count;
        if (($count !== 0 || $stored !== 0) && $count <= $stored) {
            throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
        }
        if ($count !== 0) {
            // Conditional write so two parallel requests cannot both use one counter value.
            $moved = WebAuthnCredential::query()
                ->whereKey($credential->getKey())
                ->where('sign_count', '<', $count)
                ->update(['sign_count' => $count]);
            if ($moved !== 1) {
                throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
            }
        }

        return $credential->fresh();
    }

    public function challenge(string $bag): string
    {
        $bytes = random_bytes(32);
        $encoded = $this->b64u($bytes);
        session()->put($bag, $encoded);

        return $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    protected function clientData(mixed $encoded, string $type): array
    {
        $json = is_string($encoded) ? $this->b64uDec($encoded) : '';
        $data = json_decode($json, true);
        if (! is_array($data) || ($data['type'] ?? '') !== $type) {
            throw ValidationException::withMessages(['passkey' => 'Passkey client data was invalid.']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $client
     */
    protected function assertChallenge(array $client, string $bag): void
    {
        $expected = (string) session()->pull($bag);
        $got = $this->normalizeId((string) ($client['challenge'] ?? ''));
        if ($expected === '' || ! hash_equals($expected, $got)) {
            throw ValidationException::withMessages(['passkey' => 'Passkey challenge did not match.']);
        }
    }

    /**
     * The page origin in clientDataJSON must be one of this shop's own origins.
     *
     * @param  array<string, mixed>  $client
     */
    protected function assertOrigin(array $client): void
    {
        $origin = strtolower(rtrim((string) ($client['origin'] ?? ''), '/'));
        if ($origin === '' || ($client['crossOrigin'] ?? false) === true
            || ! in_array($origin, $this->allowedOrigins(), true)) {
            throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
        }
    }

    /**
     * Origins of APP_URL and the shop URLs that sit on the RP ID (or a subdomain of it).
     *
     * @return list<string>
     */
    public function allowedOrigins(): array
    {
        $rpId = strtolower($this->rpId());
        $urls = [(string) config('app.url')];
        try {
            foreach (ShopUrl::query()->get() as $row) {
                $urls[] = $row->installRoot();
            }
        } catch (Throwable) {
            // shop_urls may not exist yet (installer, old database).
        }

        $origins = [];
        foreach ($urls as $url) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
                continue;
            }
            if ($host !== $rpId && ! str_ends_with($host, '.'.$rpId)) {
                continue;
            }
            $port = isset($parts['port']) ? (int) $parts['port'] : null;
            $default = $port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
            $origins[] = $scheme.'://'.$host.($default ? '' : ':'.$port);
        }

        return array_values(array_unique($origins));
    }

    /**
     * Checks rpIdHash and the UP/UV flags; returns the signature counter.
     */
    protected function checkAuthenticatorData(string $authData): int
    {
        if (strlen($authData) < 37) {
            throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
        }
        if (! hash_equals(hash('sha256', $this->rpId(), true), substr($authData, 0, 32))) {
            throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
        }
        $flags = ord($authData[32]);
        if (($flags & self::FLAG_UP) === 0) {
            throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
        }
        if ($this->userVerification === 'required' && ($flags & self::FLAG_UV) === 0) {
            throw ValidationException::withMessages(['passkey' => 'Passkey was rejected.']);
        }

        return (int) (unpack('N', substr($authData, 33, 4))[1] ?? 0);
    }

    protected function rpId(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : request()->getHost();
    }

    protected function normalizeId(string $value): string
    {
        return rtrim(strtr($value, '+/', '-_'), '=');
    }

    public function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public function b64uDec(string $data): string
    {
        $data = strtr($data, '-_', '+/');
        $pad = strlen($data) % 4;

        return (string) base64_decode($data.($pad ? str_repeat('=', 4 - $pad) : ''), true);
    }
}
