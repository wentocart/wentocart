<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\PluginManifest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Per-extension namespaced metadata store for products, orders, customers, categories, brands, carts and
 * single cart / order lines (`cart_item`, `order_item`). Eliminates the need for extensions to alter core tables.
 *
 * At checkout, values on the cart move to the order and values on each cart line move to its order line
 * (see carryOver), so a gift message or an engraving text saved on a cart line reaches the order.
 */
class ModuleMeta
{
    /** @var list<string> */
    protected array $entities = ['product', 'order', 'customer', 'category', 'brand', 'cart', 'cart_item', 'order_item', 'discount_rule'];

    public function __construct(protected PluginManifest $manifest) {}

    public function get(string $entityType, int $entityId, string $key, mixed $default = null): mixed
    {
        $entityType = $this->normalizeEntity($entityType);
        if (! Schema::hasTable('extension_meta')) {
            return $default;
        }

        $row = DB::table('extension_meta')
            ->where('extension', $this->manifest->id())
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('meta_key', $this->normalizeKey($key))
            ->first();

        if (! $row) {
            return $default;
        }

        $decoded = json_decode((string) $row->meta_value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $row->meta_value;
    }

    public function set(string $entityType, int $entityId, string $key, mixed $value): void
    {
        $entityType = $this->normalizeEntity($entityType);
        $cleanKey = $this->normalizeKey($key);
        if (! Schema::hasTable('extension_meta')) {
            return;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
        $now = now();

        DB::table('extension_meta')->updateOrInsert(
            [
                'extension' => $this->manifest->id(),
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'meta_key' => $cleanKey,
            ],
            [
                'meta_value' => $encoded === false ? 'null' : $encoded,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function all(string $entityType, int $entityId): array
    {
        $entityType = $this->normalizeEntity($entityType);
        if (! Schema::hasTable('extension_meta')) {
            return [];
        }

        $rows = DB::table('extension_meta')
            ->where('extension', $this->manifest->id())
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->get(['meta_key', 'meta_value']);

        $out = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->meta_value, true);
            $out[(string) $row->meta_key] = json_last_error() === JSON_ERROR_NONE ? $decoded : $row->meta_value;
        }

        return $out;
    }

    public function forget(string $entityType, int $entityId, ?string $key = null): void
    {
        $entityType = $this->normalizeEntity($entityType);
        if (! Schema::hasTable('extension_meta')) {
            return;
        }

        $query = DB::table('extension_meta')
            ->where('extension', $this->manifest->id())
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId);

        if ($key !== null) {
            $query->where('meta_key', $this->normalizeKey($key));
        }

        $query->delete();
    }

    /**
     * Copy every extension's values from one record to another (cart → order, cart_item → order_item).
     * Existing values on the target are kept. Never fails checkout.
     */
    public static function carryOver(string $fromType, int $fromId, string $toType, int $toId): void
    {
        if ($fromId < 1 || $toId < 1) {
            return;
        }
        try {
            if (! Schema::hasTable('extension_meta')) {
                return;
            }
            $rows = DB::table('extension_meta')->where('entity_type', $fromType)->where('entity_id', $fromId)->get();
            foreach ($rows as $row) {
                DB::table('extension_meta')->insertOrIgnore([
                    'extension' => $row->extension,
                    'entity_type' => $toType,
                    'entity_id' => $toId,
                    'meta_key' => $row->meta_key,
                    'meta_value' => $row->meta_value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Extension meta carry-over failed: '.$e->getMessage());
        }
    }

    protected function normalizeEntity(string $entityType): string
    {
        $entityType = strtolower(trim($entityType));
        if (! in_array($entityType, $this->entities, true)) {
            throw new InvalidArgumentException("Unsupported metadata entity '{$entityType}'.");
        }

        return $entityType;
    }

    protected function normalizeKey(string $key): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._-]/', '', trim($key)) ?? '';
        if ($clean === '') {
            throw new InvalidArgumentException('Metadata key is required.');
        }

        return substr($clean, 0, 120);
    }
}
