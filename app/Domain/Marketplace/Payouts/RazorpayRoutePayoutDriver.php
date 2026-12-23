<?php

namespace App\Domain\Marketplace\Payouts;

use App\Domain\Marketplace\Contracts\PayoutDriver;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use Illuminate\Support\Facades\Http;

class RazorpayRoutePayoutDriver implements PayoutDriver
{
    public function code(): string
    {
        return 'razorpay_route';
    }

    public function label(): string
    {
        return 'Razorpay Route Transfers';
    }

    public function supports(Seller $seller, SellerWithdrawal $withdrawal): bool
    {
        return ! empty($seller->razorpay_account_id)
            && $this->keyId() !== ''
            && $this->keySecret() !== '';
    }

    public function disburse(Seller $seller, SellerWithdrawal $withdrawal, array $config = []): array
    {
        $key = (string) ($config['key_id'] ?? $this->keyId());
        $secret = (string) ($config['key_secret'] ?? $this->keySecret());
        $accountId = (string) ($seller->razorpay_account_id ?? '');

        if ($key === '' || $secret === '' || $accountId === '') {
            return [
                'status' => 'failed',
                'reference' => null,
                'raw' => [],
                'error' => 'Razorpay Route credentials or seller linked account ID missing.',
            ];
        }

        // The amount is in the withdrawal's currency (the default currency earnings are
        // kept in). Never send it labelled as another currency.
        $currency = strtoupper($withdrawal->payoutCurrency());
        if (! empty($config['currency']) && strtoupper((string) $config['currency']) !== strtoupper($currency)) {
            return [
                'status' => 'failed',
                'reference' => null,
                'raw' => [],
                'error' => 'Payout currency '.strtoupper((string) $config['currency']).' does not match the withdrawal currency '.strtoupper($currency).'.',
            ];
        }
        $amountPaise = (int) round(((float) $withdrawal->amount) * 100);

        $response = Http::withBasicAuth($key, $secret)
            ->post('https://api.razorpay.com/v1/transfers', [
                'transfers' => [[
                    'account' => $accountId,
                    'amount' => $amountPaise,
                    'currency' => $currency,
                    'notes' => [
                        'seller_id' => (string) $seller->id,
                        'withdrawal_id' => (string) $withdrawal->id,
                    ],
                ]],
            ]);

        $json = $response->json() ?? [];
        $transferId = (string) ($json['items'][0]['id'] ?? $json['id'] ?? '');
        if ($response->successful() && $transferId !== '') {
            return [
                'status' => 'paid',
                'reference' => $transferId,
                'raw' => is_array($json) ? $json : [],
            ];
        }

        return [
            'status' => 'failed',
            'reference' => null,
            'raw' => is_array($json) ? $json : [],
            'error' => (string) ($json['error']['description'] ?? 'Razorpay Route transfer failed.'),
        ];
    }

    protected function keyId(): string
    {
        return (string) (config('services.razorpay.key') ?: env('RAZORPAY_KEY', ''));
    }

    protected function keySecret(): string
    {
        return (string) (config('services.razorpay.secret') ?: env('RAZORPAY_SECRET', ''));
    }
}
