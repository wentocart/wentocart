<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerLedgerEntry;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\Models\SellerProduct;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use App\Domain\Marketplace\Services\SellerLedgerService;
use App\Domain\Marketplace\Services\SellerPayoutService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;

/**
 * Capability-gated marketplace API for extensions.
 * Read methods require marketplace.read; write methods require marketplace.write.
 */
class ModuleMarketplace
{
    public function __construct(protected PluginManifest $manifest) {}

    /**
     * List sellers with optional status filter.
     *
     * @param  array{status?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     */
    public function sellers(array $filters = []): array
    {
        $this->requireRead();

        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $query = Seller::query()->orderByDesc('id');
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        return $query->limit($limit)->get()->map(fn (Seller $s) => SecretColumns::strip($s->toArray()))->all();
    }

    /**
     * Fetch a single seller by ID or slug.
     *
     * @return array<string, mixed>|null
     */
    public function seller(int|string $idOrSlug): ?array
    {
        $this->requireRead();

        $seller = is_int($idOrSlug) || ctype_digit((string) $idOrSlug)
            ? Seller::query()->find((int) $idOrSlug)
            : Seller::query()->where('shop_slug', (string) $idOrSlug)->first();

        return $seller ? SecretColumns::strip($seller->toArray()) : null;
    }

    /**
     * List products belonging to a seller.
     *
     * @return list<array<string, mixed>>
     */
    public function sellerProducts(int $sellerId, ?string $approvalStatus = null, int $limit = 50): array
    {
        $this->requireRead();

        $limit = max(1, min(200, $limit));
        $query = SellerProduct::query()
            ->where('seller_id', $sellerId)
            ->orderByDesc('id');

        if ($approvalStatus !== null && $approvalStatus !== '') {
            $query->where('approval_status', $approvalStatus);
        }

        return $query->limit($limit)->get()->map(fn (SellerProduct $row) => SecretColumns::strip($row->toArray()))->all();
    }

    /**
     * List seller orders.
     *
     * @param  array{seller_id?: int, order_id?: int, status?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     */
    public function sellerOrders(array $filters = []): array
    {
        $this->requireRead();

        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $query = SellerOrder::query()->orderByDesc('id');

        if (! empty($filters['seller_id'])) {
            $query->where('seller_id', (int) $filters['seller_id']);
        }
        if (! empty($filters['order_id'])) {
            $query->where('order_id', (int) $filters['order_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        return $query->limit($limit)->get()->map(fn (SellerOrder $row) => SecretColumns::strip($row->withCustomerData()->toArray()))->all();
    }

    /**
     * List seller payout/withdrawal requests.
     *
     * @param  array{seller_id?: int, status?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     */
    public function payouts(array $filters = []): array
    {
        $this->requireRead();

        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $query = SellerWithdrawal::query()->orderByDesc('id');

        if (! empty($filters['seller_id'])) {
            $query->where('seller_id', (int) $filters['seller_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        return $query->limit($limit)->get()->map(fn (SellerWithdrawal $row) => SecretColumns::strip($row->toArray()))->all();
    }

    /**
     * List ledger entries for a seller.
     *
     * @return list<array<string, mixed>>
     */
    public function ledger(int $sellerId, int $limit = 50): array
    {
        $this->requireRead();

        $limit = max(1, min(200, $limit));

        return SellerLedgerEntry::query()
            ->where('seller_id', $sellerId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (SellerLedgerEntry $row) => SecretColumns::strip($row->toArray()))
            ->all();
    }

    /**
     * Reconcile wallet balances for a seller.
     *
     * @return array<string, mixed>
     */
    public function balance(int $sellerId): array
    {
        $this->requireRead();

        $seller = Seller::query()->findOrFail($sellerId);

        return app(SellerLedgerService::class)->reconcile($seller);
    }

    /**
     * Approve, reject, or suspend/block a seller.
     *
     * @return array<string, mixed>
     */
    public function setSellerStatus(int $sellerId, string $action, ?string $note = null, ?float $commissionRate = null): array
    {
        $this->requireWrite();

        $seller = Seller::query()->findOrFail($sellerId);

        return SecretColumns::strip(app(SellerService::class)->review($seller, $action, $note, null, $commissionRate)->toArray());
    }

    /**
     * Approve or reject a pending seller product.
     *
     * @return array<string, mixed>
     */
    public function setProductStatus(int $sellerProductId, string $action, ?string $note = null): array
    {
        $this->requireWrite();

        $row = SellerProduct::query()->findOrFail($sellerProductId);

        return SecretColumns::strip(app(SellerService::class)->reviewProduct($row, $action, $note, null)->toArray());
    }

    /**
     * Update seller order status (pending, processing, cancelled).
     *
     * @return array<string, mixed>
     */
    public function setSellerOrderStatus(int $sellerId, int $sellerOrderId, string $status): array
    {
        $this->requireWrite();

        $seller = Seller::query()->findOrFail($sellerId);
        $sellerOrder = SellerOrder::query()->findOrFail($sellerOrderId);

        return SecretColumns::strip(app(SellerService::class)->updateSellerOrderStatus($seller, $sellerOrder, $status)->withCustomerData()->toArray());
    }

    /**
     * Process a seller payout withdrawal (review, reject, process, pay, fail, retry).
     *
     * @return array<string, mixed>
     */
    public function processPayout(int $withdrawalId, string $action, ?string $note = null): array
    {
        $this->requireWrite();

        $row = SellerWithdrawal::query()->findOrFail($withdrawalId);

        return SecretColumns::strip(app(SellerPayoutService::class)->process($row, $action, null, $note)->toArray());
    }

    /**
     * Set commission rate on a seller.
     *
     * @return array<string, mixed>
     */
    public function setCommission(int $sellerId, float $rate, ?string $notes = null): array
    {
        $this->requireWrite();

        $seller = Seller::query()->findOrFail($sellerId);

        return SecretColumns::strip(app(SellerService::class)->setCommission($seller, $rate, $notes)->toArray());
    }

    protected function requireRead(): void
    {
        if (! $this->manifest->can(Capabilities::MARKETPLACE_READ)) {
            throw new \InvalidArgumentException('This app did not declare marketplace.read.');
        }
    }

    protected function requireWrite(): void
    {
        if (! $this->manifest->can(Capabilities::MARKETPLACE_WRITE)) {
            throw new \InvalidArgumentException('This app did not declare marketplace.write.');
        }
    }
}
