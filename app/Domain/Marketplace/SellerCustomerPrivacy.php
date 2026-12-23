<?php

namespace App\Domain\Marketplace;

/**
 * Security: Marketplace setting "can view customers" (marketplace.can_view_customers).
 * When it is off, sellers see orders without the shopper's contact data: email and name are
 * masked, and addresses, phone numbers and payment details are removed from every seller
 * response (order list/detail, dashboard, export, invoice, delivery slip, bookings).
 */
final class SellerCustomerPrivacy
{
    /** Keys removed from a seller order (or its parent order) when customers are hidden. */
    private const DROP_KEYS = [
        'billing_address', 'shipping_address', 'customer_phone', 'phone', 'customer_id',
        'payment_details', 'fulfillment_details', 'customer_note', 'po_number', 'tax_details',
        'customer_ip', 'ip_address', 'user_agent',
    ];

    /**
     * Seller-facing array for one seller order (with any loaded relations), scrubbed by the
     * "can view customers" setting. Every seller portal response that returns a seller order
     * goes through here.
     *
     * @return array<string, mixed>
     */
    public static function presentOrder(\App\Domain\Marketplace\Models\SellerOrder $order): array
    {
        return self::scrubOrder($order->withCustomerData()->toArray());
    }

    public static function visible(): bool
    {
        return MarketplaceSettings::canViewCustomers();
    }

    /**
     * @param  array<string, mixed>  $row  seller order as array (may contain a nested `order`)
     * @return array<string, mixed>
     */
    public static function scrubOrder(array $row): array
    {
        if (self::visible()) {
            return $row;
        }

        foreach (self::DROP_KEYS as $key) {
            unset($row[$key]);
        }
        foreach (['customer_email', 'email'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = self::maskEmail((string) ($row[$key] ?? ''));
            }
        }
        foreach (['customer_name', 'customer_first_name', 'customer_last_name'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = self::maskName((string) ($row[$key] ?? ''));
            }
        }
        if (isset($row['order']) && is_array($row['order'])) {
            $row['order'] = self::scrubOrder($row['order']);
        }
        // Loaded shipments carry the delivery address too.
        if (isset($row['shipments']) && is_array($row['shipments'])) {
            foreach ($row['shipments'] as $i => $shipment) {
                if (is_array($shipment)) {
                    $row['shipments'][$i] = self::scrubOrder($shipment);
                }
            }
        }

        return $row;
    }

    public static function maskEmail(string $email): string
    {
        if ($email === '' || ! str_contains($email, '@')) {
            return '***';
        }
        [$user, $domain] = explode('@', $email, 2);

        return substr($user, 0, 1).'***@'.$domain;
    }

    public static function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '***';
        }

        return mb_substr($name, 0, 1).str_repeat('*', max(2, mb_strlen($name) - 1));
    }
}
