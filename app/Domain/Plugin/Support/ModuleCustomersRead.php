<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Store\StoreContext;
use InvalidArgumentException;

/**
 * Read-only, store-scoped customer lookup API for extensions.
 * Returns only safe non-sensitive fields.
 */
class ModuleCustomersRead
{
    public function __construct(protected PluginManifest $manifest) {}

    /**
     * @return array{id: int, name: string, email: string, is_enabled: bool, is_guest: bool, can_impersonate: bool}|null
     */
    public function eligibleCustomerById(int $id): ?array
    {
        $this->assertCanRead();
        if ($id < 1) {
            return null;
        }

        $storeId = app(StoreContext::class)->id();
        $customer = Customer::query()
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->find($id);

        return $customer ? $this->mapSafe($customer) : null;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{id: int, name: string, email: string, is_enabled: bool, is_guest: bool, can_impersonate: bool}>
     */
    public function eligibleCustomersByIds(array $ids): array
    {
        $this->assertCanRead();
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($v) => $v > 0)));
        if ($clean === []) {
            return [];
        }

        $storeId = app(StoreContext::class)->id();

        return Customer::query()
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereIn('id', array_slice($clean, 0, 100))
            ->orderBy('id')
            ->get()
            ->map(fn (Customer $c) => $this->mapSafe($c))
            ->all();
    }

    /**
     * @return list<array{id: int, name: string, email: string, is_enabled: bool, is_guest: bool, can_impersonate: bool}>
     */
    public function searchEligibleCustomers(string $query, int $limit = 20): array
    {
        $this->assertCanRead();
        $limit = max(1, min(50, $limit));
        $q = trim(strip_tags($query));
        $storeId = app(StoreContext::class)->id();

        return Customer::query()
            ->when($storeId, fn ($builder) => $builder->where('store_id', $storeId))
            ->where('is_enabled', true)
            ->when($q !== '', function ($builder) use ($q) {
                $builder->where(function ($inner) use ($q) {
                    $inner->where('email', 'like', "%{$q}%")
                        ->orWhere('name', 'like', "%{$q}%")
                        ->orWhere('first_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Customer $c) => $this->mapSafe($c))
            ->all();
    }

    /**
     * @return array{id: int, name: string, email: string, is_enabled: bool, is_guest: bool, can_impersonate: bool}
     */
    protected function mapSafe(Customer $customer): array
    {
        $enabled = (bool) $customer->is_enabled;
        $guest = (bool) ($customer->is_guest ?? false);
        $name = trim((string) ($customer->name ?: trim(($customer->first_name ?? '').' '.($customer->last_name ?? ''))));

        return [
            'id' => (int) $customer->id,
            'name' => $name !== '' ? $name : (string) $customer->email,
            'email' => (string) $customer->email,
            'is_enabled' => $enabled,
            'is_guest' => $guest,
            'can_impersonate' => $enabled && ! $guest,
        ];
    }

    protected function assertCanRead(): void
    {
        if (! $this->manifest->can(Capabilities::CUSTOMERS_READ)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::CUSTOMERS_READ.'.');
        }
    }
}
