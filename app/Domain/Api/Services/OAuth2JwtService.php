<?php

namespace App\Domain\Api\Services;

use App\Domain\Api\Models\OAuth2Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OAuth2JwtService
{
    /**
     * Issue a stateless HS256 JWT access token + persisted refresh token.
     *
     * @param  list<string>  $scopes
     * @return array{token_type: string, expires_in: int, access_token: string, refresh_token: string, scope: string}
     */
    public function issueTokens(
        OAuth2Client $client,
        string $subjectType = 'client',
        ?int $subjectId = null,
        array $scopes = [],
        int $ttlSeconds = 3600,
    ): array {
        // Security: granted scopes are always a subset of the client's allowed scopes. A client
        // with no allowed scopes used to receive whatever it asked for.
        $allowed = is_array($client->scopes) ? array_values(array_map('strval', $client->scopes)) : [];
        if ($scopes === []) {
            $scopes = $allowed;
        } else {
            $scopes = array_values(array_unique(array_intersect(array_map('strval', $scopes), $allowed)));
        }

        $now = time();
        $exp = $now + max(60, $ttlSeconds);
        $jti = (string) Str::uuid();

        $claims = [
            'iss' => (string) config('app.url', 'wentocart'),
            'sub' => $subjectType.':'.($subjectId ?? $client->client_id),
            'aud' => $client->client_id,
            'jti' => $jti,
            'iat' => $now,
            'exp' => $exp,
            'scope' => implode(' ', $scopes),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ];

        $accessToken = $this->encodeJwt($claims);

        $rawRefresh = Str::random(64);
        DB::table('oauth2_refresh_tokens')->insert([
            'oauth2_client_id' => $client->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'token_hash' => hash('sha256', $rawRefresh),
            'scopes' => json_encode($scopes),
            'expires_at' => now()->addDays(30),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'token_type' => 'Bearer',
            'expires_in' => $exp - $now,
            'access_token' => $accessToken,
            'refresh_token' => $rawRefresh,
            'scope' => implode(' ', $scopes),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function verifyAccessToken(string $jwt): ?array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            return null;
        }

        [$headB64, $payloadB64, $sigB64] = $parts;
        $expectedSig = $this->base64UrlEncode(
            hash_hmac('sha256', $headB64.'.'.$payloadB64, $this->signingKey(), true)
        );

        if (! hash_equals($expectedSig, $sigB64)) {
            return null;
        }

        $claims = json_decode($this->base64UrlDecode($payloadB64), true);
        if (! is_array($claims)) {
            return null;
        }

        if (isset($claims['exp']) && (int) $claims['exp'] < time()) {
            return null;
        }

        return $claims;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    public function encodeJwt(array $claims): string
    {
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode((string) json_encode($claims));
        $sig = $this->base64UrlEncode(
            hash_hmac('sha256', $header.'.'.$payload, $this->signingKey(), true)
        );

        return $header.'.'.$payload.'.'.$sig;
    }

    protected function signingKey(): string
    {
        $env = (string) env('OAUTH_JWT_SECRET', '');
        if ($env !== '') {
            return $env;
        }

        $appKey = (string) config('app.key', 'wentocart-fallback-key');
        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $appKey;
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    protected function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }

        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }
}
