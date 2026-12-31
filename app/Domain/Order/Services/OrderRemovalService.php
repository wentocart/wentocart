<?php

namespace App\Domain\Order\Services;

use App\Domain\Catalog\Models\InventoryMovement;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Ops\ShopStats;
use App\Domain\Order\Models\Order;
use App\Domain\Order\OrderStageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Deletes orders for good, with an encrypted copy that can put them back, and moves the date of an order.
 *
 * Refused: orders with parts of marketplace sellers (payouts hang on them) and orders with a running subscription.
 */
class OrderRemovalService
{
    /** Tables that belong to an order alone. Order matters for putting back. */
    private const PARTS = [
        'order_items' => 'order_id',
        'order_status_histories' => 'order_id',
        'order_comments' => 'order_id',
        'order_downloads' => 'order_id',
        'order_returns' => 'order_id',
        'shipments' => 'order_id',
        'eu_withdrawal_requests' => 'order_id',
        'discount_redemptions' => 'order_id',
    ];

    private const GRANDPARTS = [
        'order_return_items' => ['order_return_id', 'order_returns'],
        'shipment_items' => ['shipment_id', 'shipments'],
    ];

    public function __construct(private OrderStageService $stages, private InventoryService $inventory) {}

    /** @return string|null why this order cannot be deleted */
    public function refusal(Order $order): ?string
    {
        if (Schema::hasTable('seller_orders') && DB::table('seller_orders')->where('order_id', $order->id)->exists()) {
            return 'Order '.$order->number.' has parts of marketplace sellers and cannot be deleted.';
        }
        if (Schema::hasTable('customer_subscriptions')
            && DB::table('customer_subscriptions')->where('order_id', $order->id)->whereNotIn('status', ['cancelled', 'canceled', 'expired', 'ended'])->exists()) {
            return 'Order '.$order->number.' has a running subscription and cannot be deleted.';
        }

        return null;
    }

    /** @return array{id: int, number: string, email: string, total: float, restocked: bool, archive: string} */
    public function delete(Order $order, bool $restock): array
    {
        $why = $this->refusal($order);
        if ($why !== null) {
            throw ValidationException::withMessages(['id' => $why]);
        }

        return DB::transaction(function () use ($order, $restock): array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $rows = ['orders' => [(array) DB::table('orders')->where('id', $order->id)->first()]];
            foreach (self::PARTS as $table => $column) {
                $rows[$table] = Schema::hasTable($table) ? $this->plain(DB::table($table)->where($column, $order->id)->orderBy('id')->get()) : [];
            }
            foreach (self::GRANDPARTS as $table => [$column, $parent]) {
                $ids = array_column($rows[$parent], 'id');
                $rows[$table] = $ids !== [] && Schema::hasTable($table) ? $this->plain(DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()) : [];
            }
            // Goods of cancelled or returned orders are back already; the stock journal also refuses a second time.
            $returned = $restock && ! $this->isReturned($order);
            if ($returned) {
                $this->stages->returnStock($order);
            }
            if ($rows['order_return_items'] !== []) {
                DB::table('order_return_items')->whereIn('id', array_column($rows['order_return_items'], 'id'))->delete();
            }
            foreach (['payment_checkouts', 'customer_credits', 'loyalty_movements'] as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'order_id')) {
                    DB::table($table)->where('order_id', $order->id)->update(['order_id' => null]);
                }
            }
            DB::table('discount_redemptions')->where('order_id', $order->id)->delete();
            $order->delete();
            ShopStats::flushOrders();

            return [
                'id' => (int) $order->id,
                'number' => (string) $order->number,
                'email' => (string) $order->email,
                'total' => (float) $order->grand_total,
                'restocked' => $returned,
                'archive' => Crypt::encryptString((string) json_encode(['v' => 1, 'restocked' => $returned, 'rows' => $rows], JSON_INVALID_UTF8_SUBSTITUTE)),
            ];
        });
    }

    /** Put a deleted order back from its copy. Goods that went back to stock are taken out again. */
    public function restore(string $archive): int
    {
        try {
            $data = json_decode(Crypt::decryptString($archive), true);
        } catch (\Throwable) {
            $data = null;
        }
        $row = $data['rows']['orders'][0] ?? null;
        if (! is_array($row) || ($data['v'] ?? 0) !== 1) {
            throw ValidationException::withMessages(['archive' => 'This copy of an order cannot be read.']);
        }
        if (DB::table('orders')->where('id', $row['id'])->orWhere('number', $row['number'])->exists()) {
            throw ValidationException::withMessages(['archive' => 'Order '.$row['number'].' exists already.']);
        }

        return DB::transaction(function () use ($data, $row): int {
            foreach (['customer_id' => 'customers', 'assigned_admin_id' => 'admins', 'payment_method_id' => 'payment_methods', 'shipping_method_id' => 'shipping_methods', 'order_stage_id' => 'order_stages'] as $column => $table) {
                if (! empty($row[$column]) && ! DB::table($table)->where('id', $row[$column])->exists()) {
                    $row[$column] = null;
                }
            }
            $this->insert('orders', [$row]);
            foreach (array_keys(self::PARTS) as $table) {
                $rows = $data['rows'][$table] ?? [];
                if ($table === 'discount_redemptions') {
                    $rows = array_filter($rows, fn ($r) => DB::table('discount_rules')->where('id', $r['discount_rule_id'])->exists());
                }
                if ($table === 'order_items') {
                    foreach ($rows as $i => $item) {
                        if (! empty($item['product_id']) && ! DB::table('products')->where('id', $item['product_id'])->exists()) {
                            $rows[$i]['product_id'] = null;
                        }
                    }
                }
                $this->insert($table, $rows);
            }
            foreach (array_keys(self::GRANDPARTS) as $table) {
                $this->insert($table, $data['rows'][$table] ?? []);
            }
            $order = Order::query()->with('items.product')->findOrFail((int) $row['id']);
            if (! empty($data['restocked'])) {
                foreach ($order->items as $item) {
                    if ($item->product) {
                        $this->inventory->deduct($item->product, (float) $item->qty, InventoryMovement::ACTION_ADJUSTMENT,
                            InventoryService::lineReference($order->number.'-back-'.time(), (int) $item->id), null,
                            $item->combination_id ? (int) $item->combination_id : null,
                            is_array($item->bundle_selection) ? $item->bundle_selection : null);
                    }
                }
            }
            ShopStats::flushOrders();

            return (int) $order->id;
        });
    }

    /**
     * Move the date of an order. The history and the comments move by the same time, so the course stays readable.
     *
     * @return string the former date, Y-m-d H:i:s
     */
    public function moveDate(Order $order, Carbon $to): string
    {
        if ($to->isFuture()) {
            throw ValidationException::withMessages(['date' => 'An order cannot lie in the future.']);
        }
        if ($to->year < 2000) {
            throw ValidationException::withMessages(['date' => 'This date is too old.']);
        }
        $from = Carbon::parse((string) DB::table('orders')->where('id', $order->id)->value('created_at'));
        $seconds = $to->getTimestamp() - $from->getTimestamp();
        if ($seconds === 0) {
            return $from->format('Y-m-d H:i:s');
        }
        DB::transaction(function () use ($order, $to, $seconds): void {
            DB::table('orders')->where('id', $order->id)->update(['created_at' => $to->format('Y-m-d H:i:s')]);
            foreach (['order_items', 'order_status_histories', 'order_comments'] as $table) {
                if (! Schema::hasColumn($table, 'created_at')) {
                    continue;
                }
                foreach (DB::table($table)->where('order_id', $order->id)->whereNotNull('created_at')->get(['id', 'created_at']) as $line) {
                    $time = Carbon::parse($line->created_at)->addSeconds($seconds);
                    DB::table($table)->where('id', $line->id)->update(['created_at' => ($time->isFuture() ? now() : $time)->format('Y-m-d H:i:s')]);
                }
            }
        });
        ShopStats::flushOrders();

        return $from->format('Y-m-d H:i:s');
    }

    private function isReturned(Order $order): bool
    {
        return in_array($order->status, ['cancelled', 'refunded', 'returned'], true) || $order->stage?->stock_move === 'return';
    }

    /** @return list<array<string, mixed>> */
    private function plain($rows): array
    {
        return array_map(fn ($row): array => (array) $row, $rows->all());
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function insert(string $table, array $rows): void
    {
        if ($rows === [] || ! Schema::hasTable($table)) {
            return;
        }
        $columns = array_flip(Schema::getColumnListing($table));
        foreach ($rows as $row) {
            DB::table($table)->insert(array_intersect_key($row, $columns));
        }
    }
}
