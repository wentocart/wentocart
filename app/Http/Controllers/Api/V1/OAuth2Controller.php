<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Api\Models\OAuth2Client;
use App\Domain\Api\Services\OAuth2JwtService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OAuth2Controller extends Controller
{
    public function token(Request $request, OAuth2JwtService $jwt): JsonResponse
    {
        $grantType = (string) $request->input('grant_type', '');
        $clientId = (string) $request->input('client_id', '');
        $clientSecret = (string) $request->input('client_secret', '');

        $client = OAuth2Client::query()
            ->where('client_id', $clientId)
            ->where('is_enabled', true)
            ->first();

        if (! $client || ($client->is_confidential && ! $client->verifySecret($clientSecret))) {
            return response()->json([
                'error' => 'invalid_client',
                'error_description' => 'Invalid OAuth2 client credentials.',
            ], 401);
        }

        if ($grantType === 'client_credentials') {
            // Security: a public client has no secret, so client_id alone would mint a token.
            // RFC 6749 4.4 limits this grant to confidential clients.
            if (! $client->is_confidential) {
                return response()->json([
                    'error' => 'unauthorized_client',
                    'error_description' => 'Public clients cannot use the client_credentials grant.',
                ], 400);
            }
            $rawScope = trim((string) $request->input('scope', ''));
            $scopes = $rawScope !== '' ? preg_split('/\s+/', $rawScope) ?: [] : [];
            $allowed = is_array($client->scopes) ? $client->scopes : [];
            if (array_diff($scopes, $allowed) !== []) {
                return response()->json([
                    'error' => 'invalid_scope',
                    'error_description' => 'Requested scope is not allowed for this client.',
                ], 400);
            }

            return response()->json($jwt->issueTokens($client, 'client', null, $scopes));
        }

        if ($grantType === 'refresh_token') {
            $refresh = (string) $request->input('refresh_token', '');
            $row = DB::table('oauth2_refresh_tokens')
                ->where('oauth2_client_id', $client->id)
                ->where('token_hash', hash('sha256', $refresh))
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->first();

            // Refresh tokens minted for a public client through client_credentials (before
            // that grant was limited to confidential clients) must not keep working.
            if ($row && (string) $row->subject_type === 'client' && ! $client->is_confidential) {
                $row = null;
            }
            if (! $row) {
                return response()->json([
                    'error' => 'invalid_grant',
                    'error_description' => 'Refresh token is invalid or expired.',
                ], 401);
            }

            DB::table('oauth2_refresh_tokens')->where('id', $row->id)->update(['revoked_at' => now()]);
            $scopes = json_decode((string) $row->scopes, true) ?: [];

            return response()->json($jwt->issueTokens(
                $client,
                (string) $row->subject_type,
                $row->subject_id ? (int) $row->subject_id : null,
                $scopes,
            ));
        }

        return response()->json([
            'error' => 'unsupported_grant_type',
            'error_description' => 'Supported grants: client_credentials, refresh_token.',
        ], 400);
    }

    public function introspect(Request $request, OAuth2JwtService $jwt): JsonResponse
    {
        $token = (string) $request->input('token', '');
        $claims = $jwt->verifyAccessToken($token);

        return response()->json($claims ? array_merge(['active' => true], $claims) : ['active' => false]);
    }

    public function revoke(Request $request): JsonResponse
    {
        $token = (string) $request->input('token', '');
        if ($token !== '') {
            DB::table('oauth2_refresh_tokens')
                ->where('token_hash', hash('sha256', $token))
                ->update(['revoked_at' => now()]);
        }

        return response()->json(['revoked' => true]);
    }
}
