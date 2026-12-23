<?php

namespace App\Http\Middleware;

use App\Domain\Auth\ImpersonationGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security: refuse this route while an admin is signed in as the customer, unless the
 * admin holds the given permission (no permission given: always refuse). Used for the
 * customer's own sign-in factors (MFA, passkeys) and the seller application.
 */
class BlockDuringImpersonation
{
    public function handle(Request $request, Closure $next, string $permission = ''): Response
    {
        $allowed = $permission === ''
            ? ! ImpersonationGuard::isImpersonating($request)
            : ImpersonationGuard::impersonatorMay($request, $permission);
        if (! $allowed) {
            return response()->json([
                'message' => 'Not available while signed in as this customer from the admin.',
                'error' => 'impersonation_forbidden',
            ], 403);
        }

        return $next($request);
    }
}
