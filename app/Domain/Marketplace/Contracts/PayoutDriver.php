<?php

namespace App\Domain\Marketplace\Contracts;

use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerWithdrawal;

interface PayoutDriver
{
    public function code(): string;

    public function label(): string;

    public function supports(Seller $seller, SellerWithdrawal $withdrawal): bool;

    /**
     * @param  array<string, mixed>  $config
     * @return array{
     *   status: 'paid'|'processing'|'failed',
     *   reference: ?string,
     *   raw: array<string, mixed>,
     *   error?: ?string
     * }
     */
    public function disburse(Seller $seller, SellerWithdrawal $withdrawal, array $config = []): array;
}
