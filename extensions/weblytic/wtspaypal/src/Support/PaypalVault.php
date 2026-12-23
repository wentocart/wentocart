<?php

namespace Modules\Weblytic\Wtspaypal\Support;

use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\SavedPaymentMethods;

/**
 * PayPal Vault (v3 payment tokens) for subscription renewals.
 *
 * A saved method's reference is "<source>:<token id>" (paypal, venmo or card) so a renewal knows which
 * payment_source to charge it through without another API call.
 */
class PaypalVault
{
    /** @var list<string> */
    public const SOURCES = ['paypal', 'venmo', 'card'];

    public static function reference(string $source, string $tokenId): string
    {
        $source = in_array($source, self::SOURCES, true) ? $source : 'paypal';

        return $source.':'.trim($tokenId);
    }

    /**
     * @return array{0: string, 1: string} [source, token id]; token id '' when the reference is unusable
     */
    public static function parse(?string $reference): array
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return ['paypal', ''];
        }
        if (str_contains($reference, ':')) {
            [$source, $token] = explode(':', $reference, 2);
            $source = strtolower(trim($source));
            if (! in_array($source, self::SOURCES, true)) {
                return ['paypal', ''];
            }

            return [$source, preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim($token)) === 1 ? trim($token) : ''];
        }

        // Plain token id (older format): a PayPal wallet token.
        return ['paypal', preg_match('/^[A-Za-z0-9_-]{1,64}$/', $reference) === 1 ? $reference : ''];
    }

    /**
     * payment_source.<source>.attributes for "save with purchase".
     *
     * @return array<string, mixed>
     */
    public static function saveAttributes(string $source, ?string $paypalCustomerId): array
    {
        $vault = $source === 'card'
            ? ['store_in_vault' => 'ON_SUCCESS']
            : ['store_in_vault' => 'ON_SUCCESS', 'usage_type' => 'MERCHANT', 'customer_type' => 'CONSUMER'];
        $attributes = ['vault' => $vault];
        if ($paypalCustomerId !== null && $paypalCustomerId !== '') {
            $attributes['customer'] = ['id' => $paypalCustomerId];
        }

        return $attributes;
    }

    /**
     * The vaulted token in a completed order (capture/authorize response), if PayPal created one.
     *
     * @param  array<string, mixed>  $orderJson
     * @return array{source: string, token: string, status: string, customer_id: string, brand: string, last4: string, exp_month: ?int, exp_year: ?int}|null
     */
    public static function fromOrder(array $orderJson): ?array
    {
        $paymentSource = is_array($orderJson['payment_source'] ?? null) ? $orderJson['payment_source'] : [];
        foreach (self::SOURCES as $source) {
            $data = is_array($paymentSource[$source] ?? null) ? $paymentSource[$source] : null;
            if ($data === null) {
                continue;
            }
            $vault = is_array($data['attributes']['vault'] ?? null) ? $data['attributes']['vault'] : [];
            $token = trim((string) ($vault['id'] ?? ''));
            $status = strtoupper((string) ($vault['status'] ?? ''));

            return self::describe($source, $data, $token, $status, (string) ($vault['customer']['id'] ?? ''));
        }

        return null;
    }

    /**
     * A VAULT.PAYMENT-TOKEN.CREATED resource.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>|null
     */
    public static function fromTokenResource(array $resource): ?array
    {
        $token = trim((string) ($resource['id'] ?? ''));
        $paymentSource = is_array($resource['payment_source'] ?? null) ? $resource['payment_source'] : [];
        foreach (self::SOURCES as $source) {
            if (is_array($paymentSource[$source] ?? null)) {
                return self::describe($source, $paymentSource[$source], $token, 'VAULTED', (string) ($resource['customer']['id'] ?? ''));
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{source: string, token: string, status: string, customer_id: string, brand: string, last4: string, exp_month: ?int, exp_year: ?int}
     */
    protected static function describe(string $source, array $data, string $token, string $status, string $customerId): array
    {
        $brand = 'paypal';
        $last4 = '';
        $expMonth = null;
        $expYear = null;
        if ($source === 'card') {
            $brand = strtolower(trim((string) ($data['brand'] ?? 'card'))) ?: 'card';
            $last4 = substr(preg_replace('/\D/', '', (string) ($data['last_digits'] ?? '')) ?? '', -4);
            // expiry is "YYYY-MM".
            if (preg_match('/^(\d{4})-(\d{2})$/', (string) ($data['expiry'] ?? ''), $m) === 1) {
                $expYear = (int) $m[1];
                $expMonth = (int) $m[2];
            }
        } elseif ($source === 'venmo') {
            $brand = 'venmo';
        }

        return [
            'source' => $source,
            'token' => $token,
            'status' => $status,
            'customer_id' => trim($customerId),
            'brand' => $brand,
            'last4' => $last4,
            'exp_month' => $expMonth,
            'exp_year' => $expYear,
        ];
    }

    /**
     * Store the vaulted method for the shop customer. Returns the saved row, or null when nothing was vaulted yet
     * (PayPal can finish vaulting a moment later and send VAULT.PAYMENT-TOKEN.CREATED).
     *
     * @param  array<string, mixed>|null  $vaulted  from fromOrder()/fromTokenResource()
     */
    public static function remember(int $customerId, ?array $vaulted): ?SavedPaymentMethod
    {
        if ($customerId <= 0 || $vaulted === null || ($vaulted['token'] ?? '') === '') {
            return null;
        }
        if (! in_array((string) ($vaulted['status'] ?? ''), ['VAULTED', 'CREATED', 'APPROVED', ''], true)) {
            return null;
        }

        return SavedPaymentMethods::remember(
            $customerId,
            PaypalSettings::DRIVER,
            self::reference((string) $vaulted['source'], (string) $vaulted['token']),
            array_filter([
                'gateway_customer_ref' => ($vaulted['customer_id'] ?? '') !== '' ? $vaulted['customer_id'] : null,
                'brand' => (string) ($vaulted['brand'] ?? 'paypal'),
                'last4' => ($vaulted['last4'] ?? '') !== '' ? $vaulted['last4'] : null,
                'exp_month' => $vaulted['exp_month'] ?? null,
                'exp_year' => $vaulted['exp_year'] ?? null,
            ], static fn ($v) => $v !== null),
        );
    }

    /**
     * Revoke every saved method for a deleted PayPal token.
     */
    public static function revokeToken(string $tokenId): int
    {
        $tokenId = trim($tokenId);
        if ($tokenId === '') {
            return 0;
        }
        $references = array_merge([$tokenId], array_map(static fn (string $s) => $s.':'.$tokenId, self::SOURCES));
        $rows = SavedPaymentMethod::query()
            ->where('driver', PaypalSettings::DRIVER)
            ->whereIn('reference', $references)
            ->whereNull('revoked_at')
            ->get();
        foreach ($rows as $row) {
            $row->revoke();
        }

        return $rows->count();
    }

    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        if (! str_contains($email, '@')) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
