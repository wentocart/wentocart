<?php

namespace App\Domain\Auth;

use App\Domain\Api\Graphql\GraphqlAdminImpersonate;
use App\Domain\Auth\Models\AdminImpersonation;
use App\Domain\Customer\Models\Customer;
use App\Models\Admin;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Security: limits what an admin may do while signed in as a customer.
 *
 * Impersonation needs only customers.customers. It must not hand that admin the
 * customer's seller portal (payout details, withdrawals, seller staff) unless the admin
 * may manage the marketplace, nor let them plant a second factor or passkey on the
 * customer's account.
 */
final class ImpersonationGuard
{
    /** Admin permission needed to use a customer's seller portal while impersonating. */
    public const SELLER_PORTAL_PERMISSION = 'multivendor.manage';

    /**
     * 0 when the request is not an impersonation; otherwise the impersonating admin's id
     * (-1 when it cannot be told which admin).
     */
    public static function impersonatorId(Request $request): int
    {
        if ($request->hasSession()) {
            $id = (int) $request->session()->get('impersonator_admin_id', 0);
            if ($id > 0) {
                return $id;
            }
        }

        $customer = $request->user('customer');
        if (! $customer instanceof Customer) {
            return 0;
        }
        $token = $customer->currentAccessToken();
        if (! $token instanceof PersonalAccessToken || $token->name !== GraphqlAdminImpersonate::TOKEN_NAME) {
            return 0;
        }

        $adminId = AdminImpersonation::query()
            ->where('customer_id', $customer->id)
            ->whereNull('ended_at')
            ->latest('id')
            ->value('admin_id');

        return $adminId ? (int) $adminId : -1;
    }

    public static function isImpersonating(Request $request): bool
    {
        return self::impersonatorId($request) !== 0;
    }

    /** Not impersonating, or the impersonating admin is enabled and holds $permission. */
    public static function impersonatorMay(Request $request, string $permission): bool
    {
        $id = self::impersonatorId($request);
        if ($id === 0) {
            return true;
        }
        if ($id < 0) {
            return false;
        }
        $admin = Admin::query()->find($id);

        return $admin instanceof Admin && $admin->is_enabled && $admin->hasPermission($permission);
    }
}
