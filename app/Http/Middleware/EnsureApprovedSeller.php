<?php

namespace App\Http\Middleware;

use App\Domain\Auth\ImpersonationGuard;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerStaffToken;
use App\Domain\Marketplace\Models\SellerUser;
use App\Domain\Marketplace\SellerStaffTokenSchema;
use App\Domain\Marketplace\Services\SellerSubscriptionGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seller portal access: the shop owner (customer session) or a seller team member
 * (Bearer token from POST /seller/login, limited by their role's permissions).
 *
 * Security: `seller:<permission>,owner` marks owner-only routes. Team members are refused
 * there whatever their role says: payout and payment-method (bank details) changes,
 * withdrawal and payment requests, and plan purchases. Everything else a role permission
 * names (catalog, orders and returns, shipping, marketing, ...) stays open to staff with that
 * permission; profile/shop settings and team management check for the owner themselves.
 */
class EnsureApprovedSeller
{
    public function handle(Request $request, Closure $next, string $permission = '', string $actor = ''): Response
    {
        $customer = $request->user('customer');
        $seller = $customer?->seller()->first();
        $gate = app(SellerSubscriptionGate::class);

        // Portal operations require an ACTIVE (approved) seller. Pending, rejected,
        // and suspended (blocked) sellers keep normal customer account access.
        if ($seller instanceof Seller && $seller->canAccessPortal()) {
            // Security: customer impersonation needs only customers.customers; the seller
            // portal (payouts, bank details, staff) needs the marketplace permission too.
            if (! ImpersonationGuard::impersonatorMay($request, ImpersonationGuard::SELLER_PORTAL_PERMISSION)) {
                abort(403, 'The seller portal is not available while signed in as this customer from the admin.');
            }
            if ($permission !== '') {
                $gate->assertPlanAllows($seller, $permission);
            }
            $request->attributes->set('seller', $seller);
            $request->attributes->set('marketplace.actor', 'owner');

            return $next($request);
        }
        SellerStaffTokenSchema::ensure();
        $header = (string) $request->header('Authorization', '');
        $plain = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
        if ($plain !== '') {
            $token = SellerStaffToken::query()
                ->with(['user.role', 'user.seller'])
                ->where('token_hash', hash('sha256', $plain))
                ->first();
            $user = $token?->user;
            $staffSeller = $user?->seller;
            if ($token && $token->isValid()
                && $user instanceof SellerUser
                && $user->is_enabled
                && $staffSeller instanceof Seller
                && $staffSeller->canAccessPortal()) {
                if ($actor === 'owner') {
                    abort(403, 'Only the shop owner can do this.');
                }
                // Security: a team member without a role has no permissions (was: everything).
                if ($permission !== '' && (! $user->role || ! $user->role->allows($permission))) {
                    abort(403, 'Forbidden.');
                }
                if ($permission !== '') {
                    $gate->assertPlanAllows($staffSeller, $permission);
                }
                $token->forceFill(['last_used_at' => now()])->save();
                $request->attributes->set('seller', $staffSeller);
                $request->attributes->set('marketplace.actor', 'staff');
                $request->attributes->set('marketplace.staff', $user);

                return $next($request);
            }
        }

        abort(403, 'Seller access is not available.');
    }
}
