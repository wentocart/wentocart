<?php

namespace App\Domain\Marketplace\Payouts;

use App\Domain\Marketplace\Contracts\PayoutDriver;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use Illuminate\Support\Facades\Http;

class PayPalPayoutsDriver implements PayoutDriver
{
    public function code(): string
    {
        return 'paypal_payouts';
    }

    public function label(): string
    {
        return 'PayPal Payouts API';
    }

    public function supports(Seller $seller, SellerWithdrawal $withdrawal): bool
    {
        $recipient = $this->recipientEmail($seller, $withdrawal);

        return $recipient !== '' && $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function disburse(Seller $seller, SellerWithdrawal $withdrawal, array $config = []): array
    {
        $clientId = (string) ($config['client_id'] ?? $this->clientId());
        $secret = (string) ($config['client_secret'] ?? $this->clientSecret());
        $recipient = $this->recipientEmail($seller, $withdrawal);

        if ($clientId === '' || $secret === '' || $recipient === '') {
            return [
                'status' => 'failed',
                'reference' => null,
                'raw' => [],
                'error' => 'PayPal Payouts credentials or seller PayPal email missing.',
            ];
        }

        $baseUrl = ! empty($config['sandbox'] ?? env('PAYPAL_SANDBOX', false))
            ? 'https://api-m.sandbox.paypal.com'
            : 'https://api-m.paypal.com';

        $authResp = Http::withBasicAuth($clientId, $secret)
            ->asForm()
            ->post($baseUrl.'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        $token = (string) ($authResp->json('access_token') ?? '');
        if (! $authResp->successful() || $token === '') {
            return [
                'status' => 'failed',
                'reference' => null,
                'raw' => $authResp->json() ?? [],
                'error' => 'PayPal OAuth2 authentication failed.',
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
        $payoutResp = Http::withToken($token)
            ->withHeaders(['PayPal-Request-Id' => 'wento-payout-'.$withdrawal->id])
            ->post($baseUrl.'/v1/payments/payouts', [
                'sender_batch_header' => [
                    'sender_batch_id' => 'WENTO_PAYOUT_'.$withdrawal->id.'_'.time(),
                    'email_subject' => 'You have a marketplace payout',
                ],
                'items' => [[
                    'recipient_type' => 'EMAIL',
                    'amount' => [
                        'value' => number_format((float) $withdrawal->amount, 2, '.', ''),
                        'currency' => $currency,
                    ],
                    'receiver' => $recipient,
                    'note' => 'Seller payout #'.$withdrawal->id,
                    'sender_item_id' => 'wento-item-'.$withdrawal->id,
                ]],
            ]);

        $json = $payoutResp->json() ?? [];
        $batchId = (string) ($json['batch_header']['payout_batch_id'] ?? '');
        if ($payoutResp->successful() && $batchId !== '') {
            return [
                'status' => 'processing',
                'reference' => $batchId,
                'raw' => is_array($json) ? $json : [],
            ];
        }

        return [
            'status' => 'failed',
            'reference' => null,
            'raw' => is_array($json) ? $json : [],
            'error' => (string) ($json['message'] ?? 'PayPal Payouts request failed (HTTP '.$payoutResp->status().').'),
        ];
    }

    protected function recipientEmail(Seller $seller, SellerWithdrawal $withdrawal): string
    {
        $withdrawal->loadMissing('paymentMethod');

        return trim((string) ($withdrawal->paymentMethod?->paypal_email ?: $seller->paypal_merchant_id ?: $seller->email ?: ''));
    }

    protected function clientId(): string
    {
        return (string) (config('services.paypal.client_id') ?: env('PAYPAL_CLIENT_ID', ''));
    }

    protected function clientSecret(): string
    {
        return (string) (config('services.paypal.secret') ?: env('PAYPAL_SECRET', ''));
    }
}
