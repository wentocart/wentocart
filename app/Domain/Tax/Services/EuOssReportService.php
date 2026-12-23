<?php

namespace App\Domain\Tax\Services;

use App\Domain\Order\Models\Order;
use Carbon\CarbonInterface;

class EuOssReportService
{
    /** @var list<string> */
    public const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'GR', 'ES', 'FI',
        'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT',
        'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * Generate EU OSS VAT summary grouped by destination country.
     *
     * @return list<array{country_code: string, order_count: int, net_total: float, tax_total: float, gross_total: float}>
     */
    public function summarize(CarbonInterface $from, CarbonInterface $to, ?string $homeCountry = null): array
    {
        $home = $homeCountry ? strtoupper(trim($homeCountry)) : null;

        $orders = Order::query()
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])
            ->whereIn('payment_status', ['paid', 'partially_refunded'])
            ->get(['id', 'shipping_address', 'billing_address', 'subtotal', 'discount_total', 'tax_total', 'grand_total']);

        $buckets = [];
        foreach ($orders as $order) {
            $cc = strtoupper((string) ($order->shipping_address['country_code'] ?? $order->billing_address['country_code'] ?? ''));
            if ($cc === '' || ! in_array($cc, self::EU_COUNTRIES, true)) {
                continue;
            }
            if ($home !== null && $cc === $home) {
                continue;
            }
            if (! isset($buckets[$cc])) {
                $buckets[$cc] = [
                    'country_code' => $cc,
                    'order_count' => 0,
                    'net_total' => 0.0,
                    'tax_total' => 0.0,
                    'gross_total' => 0.0,
                ];
            }
            $net = round((float) $order->subtotal - (float) $order->discount_total, 2);
            $tax = round((float) $order->tax_total, 2);
            $gross = round((float) $order->grand_total, 2);

            $buckets[$cc]['order_count']++;
            $buckets[$cc]['net_total'] = round($buckets[$cc]['net_total'] + $net, 2);
            $buckets[$cc]['tax_total'] = round($buckets[$cc]['tax_total'] + $tax, 2);
            $buckets[$cc]['gross_total'] = round($buckets[$cc]['gross_total'] + $gross, 2);
        }

        ksort($buckets);

        return array_values($buckets);
    }
}
