<?php

namespace Modules\Weblytic\Wtsstripe\Support;

use App\Domain\Checkout\Models\Cart;
use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\SavedPaymentMethods;

/**
 * One Stripe Customer per shop customer and Stripe mode, reused across checkouts.
 *
 * Lookup order: our cache, the customer ref already stored with a saved method (checked against Stripe, since it
 * may belong to the other mode), a Stripe customer carrying our customer id in its metadata, and only then a new one.
 */
class StripeCustomers
{
    public const DRIVER = 'stripe';

    public static function ensure(StripeApi $api, string $secretKey, int $customerId, string $email, string $name = ''): ?string
    {
        if ($customerId <= 0) {
            return null;
        }

        $cacheKey = self::cacheKey($secretKey, $customerId);
        $cached = cache()->get($cacheKey);
        if (is_string($cached) && str_starts_with($cached, 'cus_')) {
            return $cached;
        }

        $known = SavedPaymentMethods::gatewayCustomerRef($customerId, self::DRIVER);
        if ($known !== null && str_starts_with($known, 'cus_')) {
            $response = $api->get('customers/'.$known);
            $json = StripeApi::json($response);
            if (StripeApi::ok($response) && empty($json['deleted'])) {
                cache()->forever($cacheKey, $known);

                return $known;
            }
        }

        $email = trim($email);
        if ($email !== '') {
            $response = $api->get('customers', ['email' => $email, 'limit' => 20]);
            if (StripeApi::ok($response)) {
                foreach ((array) (StripeApi::json($response)['data'] ?? []) as $row) {
                    if (is_array($row) && (string) ($row['metadata']['wento_customer_id'] ?? '') === (string) $customerId && ! empty($row['id'])) {
                        cache()->forever($cacheKey, (string) $row['id']);

                        return (string) $row['id'];
                    }
                }
            }
        }

        $form = ['metadata[wento_customer_id]' => (string) $customerId];
        if ($email !== '') {
            $form['email'] = $email;
        }
        if (trim($name) !== '') {
            $form['name'] = trim($name);
        }
        $response = $api->postIdempotent('customers', $form, 'wtsstripe-customer-'.self::keyHash($secretKey).'-'.$customerId);
        $json = StripeApi::json($response);
        if (! StripeApi::ok($response) || empty($json['id'])) {
            return null;
        }

        cache()->forever($cacheKey, (string) $json['id']);

        return (string) $json['id'];
    }

    /** The Stripe customer this shop customer already has in the current mode, without creating one. */
    public static function cached(string $secretKey, int $customerId): ?string
    {
        $cached = cache()->get(self::cacheKey($secretKey, $customerId));

        return is_string($cached) && str_starts_with($cached, 'cus_') ? $cached : null;
    }

    /** Same rule as SavedPaymentMethods::mustSave(), for the pre-checkout intent which has a cart but no snapshot. */
    public static function cartHasSubscription(Cart $cart): bool
    {
        return $cart->items()->whereNotNull('subscription_plan_id')->exists();
    }

    /**
     * Keep a PaymentMethod Stripe saved on the customer (setup_future_usage) for this shop customer.
     *
     * @param  array<string, mixed>  $paymentMethod  Stripe PaymentMethod object
     */
    public static function remember(int $customerId, string $stripeCustomer, array $paymentMethod, bool $makeDefault = false): ?SavedPaymentMethod
    {
        $id = (string) ($paymentMethod['id'] ?? '');
        if ($customerId <= 0 || ! str_starts_with($id, 'pm_') || ! str_starts_with($stripeCustomer, 'cus_')) {
            return null;
        }

        $type = (string) ($paymentMethod['type'] ?? 'card');
        $card = is_array($paymentMethod['card'] ?? null) ? $paymentMethod['card'] : [];
        $details = [
            'gateway_customer_ref' => $stripeCustomer,
            'make_default' => $makeDefault,
        ];
        if ($type === 'card') {
            $details['brand'] = (string) ($card['brand'] ?? 'card');
            $details['last4'] = (string) ($card['last4'] ?? '');
            $details['exp_month'] = isset($card['exp_month']) ? (int) $card['exp_month'] : null;
            $details['exp_year'] = isset($card['exp_year']) ? (int) $card['exp_year'] : null;
        } else {
            $sub = is_array($paymentMethod[$type] ?? null) ? $paymentMethod[$type] : [];
            $details['brand'] = str_replace('_', ' ', $type);
            $details['last4'] = (string) ($sub['last4'] ?? '');
        }

        try {
            return SavedPaymentMethods::remember($customerId, self::DRIVER, $id, $details);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    protected static function cacheKey(string $secretKey, int $customerId): string
    {
        return 'wtsstripe.customer.'.self::keyHash($secretKey).'.'.$customerId;
    }

    /** Short account+mode fingerprint of the secret key, never the key itself. */
    protected static function keyHash(string $secretKey): string
    {
        return substr(hash('sha256', $secretKey), 0, 12);
    }

    /**
     * Detach from Stripe the cards this customer removed in WentoCart, so Stripe's saved-card list (shown at checkout)
     * matches theirs. A detached card's reference becomes "detached:pm_..." so it is sent once; failures retry next checkout.
     */
    public static function detachRemoved(StripeApi $api, int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }
        try {
            $removed = SavedPaymentMethod::query()
                ->where('customer_id', $customerId)
                ->where('driver', self::DRIVER)
                ->whereNotNull('revoked_at')
                ->where('revoked_at', '>=', now()->subYear())
                ->limit(20)
                ->get();
            foreach ($removed as $method) {
                $reference = (string) $method->reference;
                if (! str_starts_with($reference, 'pm_')) {
                    continue; // not a Stripe card, or already detached ("detached:pm_...")
                }
                $response = $api->post('payment_methods/'.rawurlencode($reference).'/detach', []);
                // 400/404: already detached or gone at Stripe; nothing left to do either way.
                if (StripeApi::ok($response) || in_array((int) ($response['status'] ?? 0), [400, 404], true)) {
                    $method->forceFill(['reference' => 'detached:'.$reference])->save();
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
