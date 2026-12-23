<?php

namespace App\Domain\Api\Graphql;

use App\Domain\Customer\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Optional Bearer token auth for headless GraphQL.
 * Session/cookie auth via Sanctum stateful API continues to work unchanged.
 */
final class GraphqlCustomerAuth
{
    public static function bind(Request $request): void
    {
        $plain = $request->bearerToken();
        if ($plain === null || $plain === '') {
            return;
        }

        // Sanctum tokens contain "|" — UUID cart tokens do not.
        if (! str_contains($plain, '|')) {
            return;
        }

        $access = self::validToken($plain);
        $user = $access !== null ? self::customerFor($access) : null;
        if ($user !== null && $access !== null) {
            $user->withAccessToken($access);
            Auth::guard('customer')->setUser($user);
        }
    }

    /**
     * The token for this plain text, or null when unknown or past its lifetime.
     *
     * Security: findToken() alone ignores expiry. Honour the token's own expires_at
     * (impersonation tokens: 1 hour) and the global sanctum.expiration (minutes),
     * the same two checks Sanctum's guard makes.
     */
    public static function validToken(string $plain): ?PersonalAccessToken
    {
        $access = PersonalAccessToken::findToken($plain);
        if (! $access instanceof PersonalAccessToken) {
            return null;
        }
        if ($access->expires_at !== null && $access->expires_at->isPast()) {
            return null;
        }
        $minutes = config('sanctum.expiration');
        if ($minutes && $access->created_at !== null && $access->created_at->lte(now()->subMinutes((int) $minutes))) {
            return null;
        }

        return $access;
    }

    /**
     * The enabled customer that owns this token and may use it in the current shop.
     *
     * Security: a disabled customer's tokens stop working, and a token only works on
     * shops that can see the customer (inCurrentShop honours shared-customer groups).
     */
    public static function customerFor(PersonalAccessToken $access): ?Customer
    {
        if ($access->tokenable_type !== (new Customer)->getMorphClass()) {
            return null;
        }
        $user = Customer::query()
            ->withoutGlobalScopes()
            ->inCurrentShop()
            ->whereKey($access->tokenable_id)
            ->first();
        if (! $user instanceof Customer || ! $user->is_enabled) {
            return null;
        }

        return $user;
    }

    /** Delete the personal access token presented as Bearer, if any. */
    public static function revokeBearer(Request $request): bool
    {
        $plain = $request->bearerToken();
        if ($plain === null || $plain === '') {
            return false;
        }
        $access = PersonalAccessToken::findToken($plain);
        if (! $access) {
            return false;
        }
        $access->delete();

        return true;
    }
}
