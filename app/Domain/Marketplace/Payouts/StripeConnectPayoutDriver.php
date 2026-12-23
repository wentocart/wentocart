<?php

namespace App\Domain\Marketplace\Payouts;

use App\Domain\Marketplace\Contracts\PayoutDriver;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use Illuminate\Support\Facades\Http;

class StripeConnectPayoutDriver implements PayoutDriver
{
    public function code(): string
    {
        return 'stripe_connect';
    }

    public function label(): string
    {
        return 'Stripe Connect Transfers';
    }

    public function supports(Seller $seller, SellerWithdrawal $withdrawal): bool
    {
        return ! empty($seller->stripe_connect_account_id)
            && ! empty($this->secret());
    }

    public function disburse(Seller $seller, SellerWithdrawal $withdrawal, array $config = []): array
    {
        $secret = (string) ($config['secret'] ?? $this->secret());
        $destination = (string) ($seller->stripe_connect_account_id ?? '');
        if ($secret === '' || $destination === '') {
            return [
                'status' => 'failed',
                'reference' => null,
                'raw' => [],
                'error' => 'Stripe Connect secret or seller connected account ID is missing.',
            ];
        }

        // The amount is in the withdrawal's currency (the default currency earnings are
        // kept in). Never send it labelled as another currency.
        $currency = strtolower($withdrawal->payoutCurrency());
        if (! empty($config['currency']) && strtoupper((string) $config['currency']) !== strtoupper($currency)) {
            return [
                'status' => 'failed',
                'reference' => null,
                'raw' => [],
                'error' => 'Payout currency '.strtoupper((string) $config['currency']).' does not match the withdrawal currency '.strtoupper($currency).'.',
            ];
        }
        $amountCents = (int) round(((float) $withdrawal->amount) * 100);

        $response = Http::withToken($secret)
            ->withHeaders(['Idempotency-Key' => 'wento-payout-'.$withdrawal->id])
            ->asForm()
            ->post('https://api.stripe.com/v1/transfers', [
                'amount' => $amountCents,
                'currency' => $currency,
                'destination' => $destination,
                'transfer_group' => 'SELLER_PAYOUT_'.$withdrawal->id,
                'metadata[seller_id]' => (string) $seller->id,
                'metadata[withdrawal_id]' => (string) $withdrawal->id,
            ]);

        $json = $response->json() ?? [];
        if ($response->successful() && ! empty($json['id'])) {
            return [
                'status' => 'paid',
                'reference' => (string) $json['id'],
                'raw' => is_array($json) ? $json : [],
            ];
        }

        return [
            'status' => 'failed',
            'reference' => null,
            'raw' => is_array($json) ? $json : [],
            'error' => (string) ($json['error']['message'] ?? 'Stripe transfer failed (HTTP '.$response->status().').'),
        ];
    }

    protected function secret(): string
    {
        return (string) (config('services.stripe.secret') ?: env('STRIPE_SECRET', ''));
    }
}
