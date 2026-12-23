<?php

namespace App\Domain\Api\Graphql;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Optional Bearer token auth for admin GraphQL (Integration token parity).
 * Session cookie auth continues to work unchanged.
 */
final class GraphqlAdminAuth
{
    public static function bind(Request $request): void
    {
        $plain = $request->bearerToken();
        if ($plain === null || $plain === '') {
            // Session cookie auth continues to work when no Bearer is present.
            return;
        }

        // Bearer Integration tokens take precedence (parity + IP allowlists).
        Auth::guard('admin')->logout();

        // Security: same lifetime checks as the Sanctum guard and GraphqlCustomerAuth:
        // the token's own expires_at and the global sanctum.expiration.
        $access = GraphqlCustomerAuth::validToken($plain);
        $user = $access?->tokenable;
        if ($user instanceof Admin && $access) {
            if (! $user->is_enabled) {
                return;
            }
            if (! IntegrationTokenAllowlist::allows($access, $request->ip())) {
                return;
            }
            $user->withAccessToken($access);
            Auth::guard('admin')->setUser($user);
        }
    }
}
