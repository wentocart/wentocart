<?php

namespace Tests\Feature;

use App\Domain\Customer\Models\Customer;
use App\Domain\Security\Cbor;
use App\Domain\Security\CborBytes;
use App\Domain\Security\WebAuthn;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Security: passkey registration takes the credential id, public key and counter from the
 * CBOR attestation object, never from a client-supplied public key.
 */
class PasskeyRegistrationHardeningTest extends TestCase
{
    use RefreshDatabase;

    // ---- tiny CBOR encoder (test side) ---------------------------------------

    private function cborHead(int $major, int $len): string
    {
        if ($len < 24) {
            return chr(($major << 5) | $len);
        }
        if ($len < 0x100) {
            return chr(($major << 5) | 24).chr($len);
        }
        if ($len < 0x10000) {
            return chr(($major << 5) | 25).pack('n', $len);
        }

        return chr(($major << 5) | 26).pack('N', $len);
    }

    private function cborInt(int $v): string
    {
        return $v >= 0 ? $this->cborHead(0, $v) : $this->cborHead(1, -1 - $v);
    }

    private function cborBytes(string $v): string
    {
        return $this->cborHead(2, strlen($v)).$v;
    }

    private function cborText(string $v): string
    {
        return $this->cborHead(3, strlen($v)).$v;
    }

    /** @param  list<array{0: string, 1: string}>  $pairs  encoded key/value pairs */
    private function cborMap(array $pairs): string
    {
        return $this->cborHead(5, count($pairs)).implode('', array_map(fn ($p) => $p[0].$p[1], $pairs));
    }

    // ---- keys and ceremonies ------------------------------------------------

    private function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** @return array{0: \OpenSSLAsymmetricKey, 1: string} */
    private function p256(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);

        return [$key, (string) openssl_pkey_get_details($key)['key']];
    }

    private function coseEs256(\OpenSSLAsymmetricKey $key, int $alg = -7): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return $this->cborMap([
            [$this->cborInt(1), $this->cborInt(2)],
            [$this->cborInt(3), $this->cborInt($alg)],
            [$this->cborInt(-1), $this->cborInt(1)],
            [$this->cborInt(-2), $this->cborBytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))],
            [$this->cborInt(-3), $this->cborBytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))],
        ]);
    }

    private function authData(string $credId, string $cose, int $flags = 0x45, int $count = 0): string
    {
        return hash('sha256', 'localhost', true).chr($flags).pack('N', $count)
            .str_repeat("\0", 16).pack('n', strlen($credId)).$credId.$cose;
    }

    /**
     * @param  array<string, mixed>  $opt
     * @return array<string, string>
     */
    private function registration(string $challenge, \OpenSSLAsymmetricKey $key, string $credId, array $opt = []): array
    {
        $clientJson = (string) json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);
        $authData = $opt['authData'] ?? $this->authData($credId, $opt['cose'] ?? $this->coseEs256($key), $opt['flags'] ?? 0x45, $opt['count'] ?? 0);
        $fmt = $opt['fmt'] ?? 'none';
        $attStmt = $this->cborMap([]);
        if ($fmt === 'packed') {
            openssl_sign($authData.hash('sha256', $clientJson, true), $sig, $opt['signer'] ?? $key, OPENSSL_ALGO_SHA256);
            $attStmt = $this->cborMap([
                [$this->cborText('alg'), $this->cborInt(-7)],
                [$this->cborText('sig'), $this->cborBytes((string) $sig)],
            ]);
        }
        $object = $opt['attestationObject'] ?? $this->cborMap([
            [$this->cborText('fmt'), $this->cborText($fmt)],
            [$this->cborText('attStmt'), $attStmt],
            [$this->cborText('authData'), $this->cborBytes($authData)],
        ]);

        // The old front-end also sent getPublicKey() and getAuthenticatorData(); keep sending
        // them so refusals here are due to the attestation checks, not to missing legacy fields.
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', (string) openssl_pkey_get_details($key)['key']));

        return array_merge([
            'credential_id' => $this->b64u($opt['reportedId'] ?? $credId),
            'client_data_json' => $this->b64u($clientJson),
            'attestation_object' => $this->b64u($object),
            'public_key' => $this->b64u($der),
            'authenticator_data' => $this->b64u(hash('sha256', 'localhost', true).chr(0x45).pack('N', 0)),
            'name' => 'Test key',
        ], $opt['extra'] ?? []);
    }

    /** @param  array<string, mixed>  $opt */
    private function adminRegister(Admin $admin, \OpenSSLAsymmetricKey $key, string $credId, array $opt = []): int
    {
        $this->actingAs($admin, 'admin');
        $challenge = (string) $this->getJson('/admin/mfa/passkey/register-options')->assertOk()->json('challenge');

        return $this->postJson('/admin/mfa/passkey/register', $this->registration($challenge, $key, $credId, $opt))->status();
    }

    private function admin(): Admin
    {
        $this->seed();

        return Admin::query()->firstOrFail();
    }

    private function samePem(string $a, string $b): bool
    {
        $norm = fn (string $pem) => preg_replace('/\s+/', '', $pem);

        return $norm($a) === $norm($b);
    }

    // ---- tests --------------------------------------------------------------

    #[Test]
    public function es256_registration_stores_the_key_from_the_attestation_and_it_verifies_later(): void
    {
        $admin = $this->admin();
        [$key, $pem] = $this->p256();
        $credId = random_bytes(16);

        $this->assertSame(302, $this->adminRegister($admin, $key, $credId, ['count' => 3]));
        $row = $admin->webauthnCredentials()->firstOrFail();
        $this->assertSame($this->b64u($credId), $row->credential_id);
        $this->assertTrue($this->samePem($pem, $row->public_key));
        $this->assertSame(3, (int) $row->sign_count);

        // A later assertion signed with the same private key passes.
        $webauthn = app(WebAuthn::class);
        $challenge = (string) $webauthn->assertionOptions($admin)['challenge'];
        $clientJson = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => 'http://localhost'], JSON_UNESCAPED_SLASHES);
        $authData = hash('sha256', 'localhost', true).chr(0x05).pack('N', 4);
        openssl_sign($authData.hash('sha256', $clientJson, true), $sig, $key, OPENSSL_ALGO_SHA256);
        $result = $webauthn->assert($admin, [
            'credential_id' => $this->b64u($credId),
            'client_data_json' => $this->b64u($clientJson),
            'authenticator_data' => $this->b64u($authData),
            'signature' => $this->b64u((string) $sig),
        ]);
        $this->assertSame(4, (int) $result->sign_count);
    }

    #[Test]
    public function customer_registration_uses_the_attestation_too(): void
    {
        $this->seed();
        $customer = Customer::factory()->create([
            'email' => 'pk@example.test',
            'password' => Hash::make('CustomerPass1!'),
            'is_enabled' => true,
            'email_verified_at' => now(),
        ]);
        [$key, $pem] = $this->p256();
        [, $otherPem] = $this->p256();
        $credId = random_bytes(16);

        $this->actingAs($customer, 'customer');
        $challenge = (string) $this->getJson('/api/v1/auth/passkey/register-options')->assertOk()->json('challenge');
        $other = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $otherPem));
        $this->postJson('/api/v1/auth/passkey/register', $this->registration($challenge, $key, $credId, [
            'extra' => ['public_key' => $this->b64u($other)],
        ]))->assertOk();

        $row = $customer->webauthnCredentials()->firstOrFail();
        $this->assertTrue($this->samePem($pem, $row->public_key));
    }

    #[Test]
    public function a_client_supplied_public_key_is_ignored(): void
    {
        $admin = $this->admin();
        [$key, $pem] = $this->p256();
        [, $attackerPem] = $this->p256();
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $attackerPem));

        $this->assertSame(302, $this->adminRegister($admin, $key, random_bytes(16), [
            'extra' => ['public_key' => $this->b64u($der), 'authenticator_data' => $this->b64u('junk')],
        ]));
        $stored = $admin->webauthnCredentials()->firstOrFail()->public_key;
        $this->assertTrue($this->samePem($pem, $stored));
        $this->assertFalse($this->samePem($attackerPem, $stored));
    }

    #[Test]
    public function registration_without_an_attestation_object_is_refused(): void
    {
        $admin = $this->admin();
        [$key, $pem] = $this->p256();
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));

        $this->actingAs($admin, 'admin');
        $challenge = (string) $this->getJson('/admin/mfa/passkey/register-options')->assertOk()->json('challenge');
        $body = $this->registration($challenge, $key, random_bytes(16));
        unset($body['attestation_object']);
        $body['public_key'] = $this->b64u($der);
        $body['authenticator_data'] = $this->b64u(hash('sha256', 'localhost', true).chr(0x45).pack('N', 0));
        $this->postJson('/admin/mfa/passkey/register', $body)->assertStatus(422);
        $this->assertSame(0, $admin->webauthnCredentials()->count());
    }

    #[Test]
    public function a_mismatched_credential_id_is_refused(): void
    {
        $admin = $this->admin();
        [$key] = $this->p256();

        $this->assertSame(422, $this->adminRegister($admin, $key, random_bytes(16), ['reportedId' => random_bytes(16)]));
        $this->assertSame(0, $admin->webauthnCredentials()->count());
    }

    #[Test]
    public function the_attested_credential_data_flag_is_required(): void
    {
        $admin = $this->admin();
        [$key] = $this->p256();

        $this->assertSame(422, $this->adminRegister($admin, $key, random_bytes(16), ['flags' => 0x05]));
        $this->assertSame(0, $admin->webauthnCredentials()->count());
    }

    #[Test]
    public function unsupported_algorithms_are_refused(): void
    {
        $admin = $this->admin();
        [$key] = $this->p256();

        // EC2 key labelled with alg -8 (EdDSA).
        $this->assertSame(422, $this->adminRegister($admin, $key, random_bytes(16), ['cose' => $this->coseEs256($key, -8)]));
        // OKP / Ed25519 key.
        $okp = $this->cborMap([
            [$this->cborInt(1), $this->cborInt(1)],
            [$this->cborInt(3), $this->cborInt(-8)],
            [$this->cborInt(-1), $this->cborInt(6)],
            [$this->cborInt(-2), $this->cborBytes(random_bytes(32))],
        ]);
        $this->actingAs($admin, 'admin');
        $challenge = (string) $this->getJson('/admin/mfa/passkey/register-options')->json('challenge');
        $this->postJson('/admin/mfa/passkey/register', $this->registration($challenge, $key, random_bytes(16), ['cose' => $okp]))
            ->assertStatus(422)
            ->assertJsonPath('errors.passkey.0', 'This passkey uses an unsupported algorithm. Use a passkey that supports ES256 or RS256.');
        $this->assertSame(0, $admin->webauthnCredentials()->count());
    }

    #[Test]
    public function rs256_keys_are_accepted(): void
    {
        $admin = $this->admin();
        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $details = openssl_pkey_get_details($rsa);
        $cose = $this->cborMap([
            [$this->cborInt(1), $this->cborInt(3)],
            [$this->cborInt(3), $this->cborInt(-257)],
            [$this->cborInt(-1), $this->cborBytes($details['rsa']['n'])],
            [$this->cborInt(-2), $this->cborBytes($details['rsa']['e'])],
        ]);
        [$ec] = $this->p256();

        $this->assertSame(302, $this->adminRegister($admin, $ec, random_bytes(16), ['cose' => $cose]));
        $this->assertTrue($this->samePem($details['key'], $admin->webauthnCredentials()->firstOrFail()->public_key));
    }

    #[Test]
    public function malformed_cbor_is_refused_cleanly(): void
    {
        $admin = $this->admin();
        [$key] = $this->p256();
        $credId = random_bytes(16);
        $good = $this->authData($credId, $this->coseEs256($key));

        $bad = [
            'garbage' => random_bytes(40),
            'truncated map' => "\xA3".$this->cborText('fmt'),
            'huge length' => "\x5B\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF",
            'indefinite' => "\xBF\xFF",
            'not a map' => $this->cborText('none'),
            'authData as text' => $this->cborMap([
                [$this->cborText('fmt'), $this->cborText('none')],
                [$this->cborText('attStmt'), $this->cborMap([])],
                [$this->cborText('authData'), $this->cborText($good)],
            ]),
            'trailing bytes in authData' => $this->cborMap([
                [$this->cborText('fmt'), $this->cborText('none')],
                [$this->cborText('attStmt'), $this->cborMap([])],
                [$this->cborText('authData'), $this->cborBytes($good."\x00")],
            ]),
            'broken COSE key' => $this->cborMap([
                [$this->cborText('fmt'), $this->cborText('none')],
                [$this->cborText('attStmt'), $this->cborMap([])],
                [$this->cborText('authData'), $this->cborBytes(substr($good, 0, -10))],
            ]),
            'unknown fmt' => $this->cborMap([
                [$this->cborText('fmt'), $this->cborText('made-up')],
                [$this->cborText('attStmt'), $this->cborMap([])],
                [$this->cborText('authData'), $this->cborBytes($good)],
            ]),
        ];
        foreach ($bad as $label => $object) {
            $this->assertSame(422, $this->adminRegister($admin, $key, $credId, ['attestationObject' => $object]), $label);
        }
        // Non-string fields are refused, not a 500.
        $this->assertSame(422, $this->adminRegister($admin, $key, $credId, ['extra' => ['attestation_object' => ['x' => 1]]]));
        $this->assertSame(422, $this->adminRegister($admin, $key, $credId, ['extra' => ['credential_id' => ['x' => 1]]]));
        $this->assertSame(422, $this->adminRegister($admin, $key, $credId, ['extra' => ['client_data_json' => ['x' => 1]]]));
        $this->assertSame(0, $admin->webauthnCredentials()->count());
    }

    #[Test]
    public function packed_self_attestation_is_verified(): void
    {
        $admin = $this->admin();
        [$key] = $this->p256();
        [$other] = $this->p256();

        $this->assertSame(422, $this->adminRegister($admin, $key, random_bytes(16), ['fmt' => 'packed', 'signer' => $other]));
        $this->assertSame(0, $admin->webauthnCredentials()->count());
        $this->assertSame(302, $this->adminRegister($admin, $key, random_bytes(16), ['fmt' => 'packed']));
        $this->assertSame(1, $admin->webauthnCredentials()->count());
    }

    #[Test]
    public function cbor_decoder_handles_the_needed_types(): void
    {
        $data = $this->cborMap([
            [$this->cborInt(1), $this->cborInt(-257)],
            [$this->cborText('b'), $this->cborBytes("\x01\x02")],
            [$this->cborInt(-3), $this->cborHead(4, 3).$this->cborInt(500).chr(0xF5).chr(0xF6)],
        ]);
        $decoded = Cbor::decodeAll($data);
        $this->assertSame(-257, $decoded[1]);
        $this->assertInstanceOf(CborBytes::class, $decoded['b']);
        $this->assertSame("\x01\x02", $decoded['b']->value);
        $this->assertSame([500, true, null], $decoded[-3]);

        foreach (["\xA2\x01\x01\x01\x02", "\xA1\x61\x33\x01", "\xC1\x00", "\xFA\x00\x00\x00\x00", ''] as $bad) {
            try {
                Cbor::decodeAll($bad);
                $this->fail('accepted '.bin2hex($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
