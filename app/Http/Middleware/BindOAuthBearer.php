<?php

namespace App\Http\Middleware;

use App\Domain\Api\Services\OAuth2JwtService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BindOAuthBearer
{
    public function handle(Request $request, Closure $next, string ...$requiredScopes): Response
    {
        $header = (string) $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            return response()->json(['message' => 'Missing Bearer token.'], 401);
        }

        $jwt = substr($header, 7);
        $claims = app(OAuth2JwtService::class)->verifyAccessToken($jwt);
        if (! $claims) {
            return response()->json(['message' => 'Invalid or expired JWT token.'], 401);
        }

        $tokenScopes = array_filter(explode(' ', (string) ($claims['scope'] ?? '')));
        foreach ($requiredScopes as $scope) {
            if (! in_array($scope, $tokenScopes, true)) {
                return response()->json(['message' => "Missing required OAuth scope [{$scope}]."], 403);
            }
        }

        $request->attributes->set('oauth.claims', $claims);

        return $next($request);
    }
}
