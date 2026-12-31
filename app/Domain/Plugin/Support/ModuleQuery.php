<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ModuleQuery
{
    /** @var array<string, list<string>> */
    protected array $tables = [
        // Extensions resolve labels/URLs themselves — this API only allowlists reads.
        Capabilities::CATALOG_READ => [
            'products', 'product_translations', 'product_images',
            'categories', 'category_translations',
            'brands', 'brand_translations',
            'suppliers', 'supplier_translations',
            'attributes', 'attribute_translations', 'attribute_values', 'attribute_value_translations', 'product_variants', 'warehouses',
        ],
        Capabilities::CMS_READ => [
            'cms_pages', 'cms_page_translations', 'url_rewrites', 'languages',
            'menus', 'menu_items', 'menu_item_translations',
        ],
        Capabilities::CUSTOMERS_READ => ['customers', 'customer_addresses', 'customer_groups', 'newsletter_subscribers'],
        Capabilities::CARTS_READ => ['carts', 'cart_items'],
        Capabilities::ORDERS_READ => ['orders', 'order_items', 'shipping_methods', 'payment_methods', 'order_stages'],
        Capabilities::REVIEWS_READ => ['reviews'],
    ];

    public function __construct(protected PluginManifest $manifest)
    {
    }

    /**
     * Read rows ordered by id.
     *
     * @param  list<string>  $columns
     * @param  array<string, scalar|null>  $where  Equality filters, for example ['customer_id' => 5]
     * @return list<array<string, mixed>>
     */
    public function rows(string $table, array $columns, int $limit = 50, array $where = [], int $afterId = 0): array
    {
        $this->assertTable($table);
        $clean = $this->cleanColumns($columns);
        if ($clean === []) {
            return [];
        }
        $limit = max(1, min(2000, $limit));

        return $this->base($table, $where)
            ->select($clean)
            ->when($afterId > 0, fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * Incremental sync read: rows updated at or after an ISO-8601 timestamp.
     *
     * Prefer rowsAfter() for large tables: with many rows sharing one updated_at second this read cannot move past them.
     *
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    public function rowsSince(string $table, array $columns, string $sinceIso, int $limit = 500): array
    {
        $this->assertTable($table);
        $clean = $this->cleanColumns($columns);
        if ($clean === []) {
            return [];
        }
        $limit = max(1, min(2000, $limit));
        $since = date('Y-m-d H:i:s', strtotime($sinceIso) ?: 0);

        return $this->base($table)
            ->select($clean)
            ->where('updated_at', '>=', $since)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * Change feed with a stable cursor. Pass the updated_at and id of the last row you received; rows are returned
     * strictly after that point, ordered by (updated_at, id), so a bulk update sharing one timestamp is never skipped
     * or repeated. The returned rows always include id and updated_at.
     *
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    public function rowsAfter(string $table, array $columns, ?string $updatedAtIso = null, int $afterId = 0, int $limit = 500): array
    {
        $this->assertTable($table);
        $clean = $this->cleanColumns(array_values(array_unique(array_merge($columns, ['id', 'updated_at']))));
        $limit = max(1, min(2000, $limit));
        $since = $updatedAtIso !== null && $updatedAtIso !== '' ? date('Y-m-d H:i:s', strtotime($updatedAtIso) ?: 0) : null;

        return $this->base($table)
            ->select($clean)
            ->when($since !== null, fn ($q) => $q->where(fn ($w) => $w
                ->where('updated_at', '>', $since)
                ->orWhere(fn ($same) => $same->where('updated_at', '=', $since)->where('id', '>', $afterId))))
            ->when($since === null && $afterId > 0, fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /** @param  array<string, scalar|null>  $where */
    public function count(string $table, array $where = []): int
    {
        $this->assertTable($table);

        return (int) $this->base($table, $where)->count();
    }

    /**
     * avg, sum, min or max of one column, for example the average review rating of a product.
     * Returns null when no row matches.
     *
     * @param  array<string, scalar|null>  $where
     */
    public function aggregate(string $table, string $function, string $column, array $where = []): ?float
    {
        $this->assertTable($table);
        $function = strtolower($function);
        if (! in_array($function, ['avg', 'sum', 'min', 'max'], true)) {
            throw new \InvalidArgumentException('Use avg, sum, min or max.');
        }
        $clean = $this->cleanColumns([$column]);
        if ($clean === []) {
            throw new \InvalidArgumentException('Column '.$column.' cannot be read.');
        }
        $value = $this->base($table, $where)->{$function}($clean[0]);

        return $value === null ? null : (float) $value;
    }

    /**
     * Table query limited to the current shop when the table belongs to a shop, with validated equality filters.
     *
     * @param  array<string, scalar|null>  $where
     */
    protected function base(string $table, array $where = []): \Illuminate\Database\Query\Builder
    {
        $query = DB::table($table);
        $storeContext = app(\App\Domain\Store\StoreContext::class);
        if ($storeContext->filters()) {
            // Child tables have no store_id of their own: scope them through the parent row.
            $parents = [
                'customer_addresses' => ['customer_id', 'customers'],
                'cart_items' => ['cart_id', 'carts'],
                'order_items' => ['order_id', 'orders'],
                'menu_items' => ['menu_id', 'menus'],
            ];
            if (isset($parents[$table])) {
                [$key, $parent] = $parents[$table];
                $query->whereIn($table.'.'.$key, DB::table($parent)->select('id')->where('store_id', $storeContext->id()));
            } elseif (\Illuminate\Support\Facades\Schema::hasColumn($table, 'store_id')) {
                $query->where($table.'.store_id', $storeContext->id());
            }
        }
        foreach ($where as $column => $value) {
            if (! is_string($column) || $this->cleanColumns([$column]) === [] || ! (is_scalar($value) || $value === null)) {
                throw new InvalidArgumentException('Invalid filter on '.$table.'.');
            }
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query;
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    protected function cleanColumns(array $columns): array
    {
        $clean = [];
        foreach ($columns as $column) {
            if (! is_string($column) || preg_match('/^[a-z][a-z0-9_]{0,40}$/', $column) !== 1) {
                continue;
            }
            if ($this->isSecretColumn($column)) {
                continue;
            }
            $clean[] = $column;
        }

        return $clean;
    }

    public function isSecretColumn(string $column): bool
    {
        return SecretColumns::isSecret($column);
    }

    protected function assertTable(string $table): void
    {
        $allowed = [];
        foreach ($this->tables as $capability => $tables) {
            if ($this->manifest->can($capability)) {
                $allowed = array_merge($allowed, $tables);
            }
        }
        if (! in_array($table, $allowed, true)) {
            throw new InvalidArgumentException('This app cannot query '.$table.'.');
        }
    }
}
