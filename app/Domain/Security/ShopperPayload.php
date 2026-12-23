<?php

namespace App\Domain\Security;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Cleans order and cart data before it is returned to shoppers (customers and guests).
 *
 * Orders, carts and their eager-loaded relations are serialised from Eloquent models, and
 * those models carry merchant-only columns: payment gateway credentials in
 * payment_methods.config, seller payout / bank / KYC data, product cost prices and
 * marketplace commission figures. This removes them wherever they appear in the tree:
 *
 *  - any `seller` object is reduced to its public shop card;
 *  - any `payment_method` object keeps only what the storefront shows;
 *  - merchant-only keys are dropped at every depth.
 *
 * Download tokens, cart tokens and other shopper-owned values are kept.
 */
final class ShopperPayload
{
    /** Public fields of a seller shown to shoppers. */
    private const SELLER_PUBLIC = [
        'id', 'shop_name', 'shop_slug', 'slug', 'profile_name', 'logo', 'logo_path', 'logo_url',
        'banner', 'banner_path', 'banner_url', 'city', 'country_code', 'rating', 'average_rating',
        'reviews_count', 'is_verified', 'vacation_mode', 'vacation_message', 'translations',
    ];

    /** Fields of a payment method shown to shoppers. */
    private const PAYMENT_METHOD_PUBLIC = [
        'id', 'code', 'name', 'driver', 'description', 'position', 'is_enabled', 'seller_id', 'translations',
    ];

    /** Merchant-only keys removed at any depth. */
    private const HIDDEN_KEYS = [
        'config', 'credentials', 'secret', 'key_secret', 'api_key', 'private_key', 'client_secret',
        'webhook_secret', 'gateway_payload', 'password', 'remember_token', 'totp_secret',
        'stripe_connect_account_id', 'paypal_merchant_id', 'razorpay_account_id',
        'tax_id', 'vat_number', 'review_note', 'assigned_admin_id', 'admin_note', 'admin_notes',
        'internal_note', 'internal_notes', 'staff_note', 'staff_notes',
        'cost_price', 'wholesale_price', 'commission_total', 'commission_amount', 'commission_rate',
        'commission', 'earning_total', 'earnings_total', 'net_earning', 'seller_payout_status',
    ];

    /** Key fragments that are always merchant-only. */
    private const HIDDEN_FRAGMENTS = ['payout_', 'bank_', '_bank', 'iban', 'ifsc', 'swift', 'upi_id', 'two_factor'];

    /**
     * @param  array<array-key, mixed>|Arrayable<array-key, mixed>|JsonSerializable|null  $data
     * @return array<array-key, mixed>|null
     */
    public static function clean(mixed $data): ?array
    {
        if ($data === null) {
            return null;
        }
        $array = self::toArray($data);

        return is_array($array) ? self::walk($array) : null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function walk(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                if (self::isHidden($key)) {
                    continue;
                }
                $value = self::toArray($value);
                if (($key === 'seller' || $key === 'shop_seller') && is_array($value)) {
                    $out[$key] = self::only($value, self::SELLER_PUBLIC);

                    continue;
                }
                if (($key === 'payment_method' || $key === 'paymentMethod') && is_array($value)) {
                    $out[$key] = self::only($value, self::PAYMENT_METHOD_PUBLIC);

                    continue;
                }
            } else {
                $value = self::toArray($value);
            }
            $out[$key] = is_array($value) ? self::walk($value) : $value;
        }

        return $out;
    }

    public static function isHidden(string $key): bool
    {
        $key = strtolower($key);
        if (in_array($key, self::HIDDEN_KEYS, true)) {
            return true;
        }
        foreach (self::HIDDEN_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function only(array $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                $value = self::toArray($row[$key]);
                $out[$key] = is_array($value) ? self::walk($value) : $value;
            }
        }

        return $out;
    }

    private static function toArray(mixed $value): mixed
    {
        if ($value instanceof Arrayable) {
            return $value->toArray();
        }
        if ($value instanceof JsonSerializable) {
            $json = $value->jsonSerialize();

            return is_array($json) ? $json : $value;
        }

        return $value;
    }
}
