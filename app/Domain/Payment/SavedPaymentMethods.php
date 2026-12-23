<?php

namespace App\Domain\Payment;

use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\SavedPaymentMethod;
use Illuminate\Support\Facades\DB;

/**
 * The one place payment extensions store and look up a customer's reusable payment method
 * (a Stripe PaymentMethod, a PayPal vault token...). Subscription renewals charge it through
 * the gateway's ChargesSavedMethods::chargeStored(); customers manage them in their account.
 *
 * Gateways call remember() after a successful checkout when shouldSave() says so.
 */
final class SavedPaymentMethods
{
    /**
     * Save (or refresh) a reusable method for a customer.
     *
     * @param  array{gateway_customer_ref?: ?string, brand?: ?string, last4?: ?string, exp_month?: ?int, exp_year?: ?int, make_default?: bool}  $details
     */
    public static function remember(int $customerId, string $driver, string $reference, array $details = []): SavedPaymentMethod
    {
        return DB::transaction(function () use ($customerId, $driver, $reference, $details) {
            $hasDefault = SavedPaymentMethod::query()
                ->where('customer_id', $customerId)
                ->whereNull('revoked_at')
                ->where('is_default', true)
                ->exists();
            $makeDefault = (bool) ($details['make_default'] ?? false) || ! $hasDefault;
            if ($makeDefault) {
                SavedPaymentMethod::query()->where('customer_id', $customerId)->update(['is_default' => false]);
            }

            return SavedPaymentMethod::query()->updateOrCreate(
                ['customer_id' => $customerId, 'driver' => $driver, 'reference' => $reference],
                [
                    'gateway_customer_ref' => $details['gateway_customer_ref'] ?? null,
                    'brand' => isset($details['brand']) ? substr((string) $details['brand'], 0, 40) : null,
                    'last4' => isset($details['last4']) ? substr(preg_replace('/\D/', '', (string) $details['last4']), -4) : null,
                    'exp_month' => $details['exp_month'] ?? null,
                    'exp_year' => $details['exp_year'] ?? null,
                    'is_default' => $makeDefault,
                    'revoked_at' => null,
                    'pending_action_url' => null,
                ]
            );
        });
    }

    /** The gateway customer id already used for this customer on this driver (reuse it, don't create duplicates). */
    public static function gatewayCustomerRef(int $customerId, string $driver): ?string
    {
        $ref = SavedPaymentMethod::query()
            ->where('customer_id', $customerId)
            ->where('driver', $driver)
            ->whereNotNull('gateway_customer_ref')
            ->orderByDesc('id')
            ->value('gateway_customer_ref');

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /**
     * True when this checkout must keep the payment method for later off-session charges:
     * the cart has a subscription line and the shopper is a signed-in customer.
     */
    public static function mustSave(CheckoutSnapshot $snapshot): bool
    {
        return self::customerIdFor($snapshot) !== null && self::snapshotHasSubscription($snapshot);
    }

    /** Signed-in customer id for a checkout, or null for guests. */
    public static function customerIdFor(CheckoutSnapshot $snapshot): ?int
    {
        $id = (int) ($snapshot->customer?->id ?? 0);

        return $id > 0 ? $id : null;
    }

    public static function snapshotHasSubscription(CheckoutSnapshot $snapshot): bool
    {
        return $snapshot->cart->items()->whereNotNull('subscription_plan_id')->exists();
    }

    public static function orderHasSubscription(Order $order): bool
    {
        return $order->items()->whereNotNull('subscription_plan_id')->exists();
    }

    /** Mark a stored method as needing the customer (e.g. 3-D Secure) with a link to finish. */
    public static function flagAction(SavedPaymentMethod $method, string $url): void
    {
        $method->forceFill(['pending_action_url' => $url])->save();
    }
}
