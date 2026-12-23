<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Warehouse;
use App\Domain\Catalog\Models\WarehouseStock;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Localization\Models\Currency;
use App\Domain\Ops\Models\WebhookEndpoint;
use App\Domain\Ops\WebhookCatalog;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderComment;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\OrderStageCatalog;
use App\Domain\Order\OrderStageService;
use App\Domain\Order\Services\OrderNumberService;
use App\Domain\Order\Services\PaymentRefundService;
use App\Domain\Security\SafeUrl;
use App\Domain\Store\StoreContext;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Console sync parity endpoints for connectors:
 * - /console/webhooks
 * - /console/orders (POST create, PUT/PATCH status, POST refund)
 * - /console/inventories/bulk
 */
class AdminConsoleSyncController extends Controller
{
    public function webhooksIndex(): JsonResponse
    {
        if ($denied = $this->guardAny(['settings.manage', 'integrations.manage', 'catalog.manage', 'orders.manage'])) {
            return $denied;
        }

        $rows = WebhookEndpoint::query()
            ->latest('id')
            ->get()
            ->map(fn (WebhookEndpoint $row) => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'url' => (string) $row->url,
                'events' => $row->subscribedEvents(),
                'is_enabled' => (bool) $row->is_enabled,
                'secret_prefix' => (string) ($row->secret_prefix ?? ''),
                'created_at' => $row->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json(['data' => $rows]);
    }

    public function webhooksStore(Request $request): JsonResponse
    {
        if ($denied = $this->guardAny(['settings.manage', 'integrations.manage'])) {
            return $denied;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'url', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'max:80'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);

        try {
            SafeUrl::assertPublicHttp((string) $data['url']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'invalid_url'], 422);
        }

        $events = WebhookEndpoint::normalizeEvents($data['events']);
        if ($events === []) {
            return response()->json(['message' => 'Choose at least one known event.', 'error' => 'validation'], 422);
        }
        // Security: order and customer events carry personal data to any URL.
        foreach (WebhookCatalog::permissionsForEvents($events) as $permission) {
            if (! Auth::guard('admin')->user()?->hasPermission($permission)) {
                return response()->json(['message' => 'Order and customer events need the Orders or Customers permission.', 'error' => 'forbidden'], 403);
            }
        }

        $plain = WebhookEndpoint::generateSecret();
        $endpoint = new WebhookEndpoint;
        $endpoint->name = $data['name'];
        $endpoint->url = $data['url'];
        $endpoint->events = $events;
        $endpoint->event_pattern = in_array('*', $events, true) ? '*' : ($events[0] ?? '*');
        $endpoint->is_enabled = array_key_exists('is_enabled', $data) ? (bool) $data['is_enabled'] : true;
        $endpoint->setPlainSecret($plain);
        $endpoint->save();

        return response()->json([
            'data' => [
                'id' => (int) $endpoint->id,
                'name' => (string) $endpoint->name,
                'url' => (string) $endpoint->url,
                'events' => $endpoint->subscribedEvents(),
                'is_enabled' => (bool) $endpoint->is_enabled,
                'secret' => $plain,
            ],
            'warning' => 'The signing secret is shown once. Store it now.',
        ], 201);
    }

    public function webhooksDestroy(int $id): JsonResponse
    {
        if ($denied = $this->guardAny(['settings.manage', 'integrations.manage'])) {
            return $denied;
        }

        $endpoint = WebhookEndpoint::query()->find($id);
        if (! $endpoint) {
            return response()->json(['message' => 'Webhook endpoint not found.', 'error' => 'not_found'], 404);
        }

        $endpoint->delete();

        return response()->json(['ok' => true]);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        if ($denied = $this->guardAny(['orders.manage'])) {
            return $denied;
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:180'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'number' => ['nullable', 'string', 'max:64'],
            'currency_code' => ['nullable', 'string', 'max:8'],
            'currency' => ['nullable', 'string', 'max:8'],
            'status' => ['nullable', 'string', 'max:60'],
            'stage_code' => ['nullable', 'string', 'max:60'],
            'paid' => ['sometimes', 'boolean'],
            'payment_status' => ['nullable', 'string', 'max:40'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'shipping_total' => ['nullable', 'numeric', 'min:0'],
            'shipping' => ['nullable', 'numeric', 'min:0'],
            'tax_total' => ['nullable', 'numeric', 'min:0'],
            'tax' => ['nullable', 'numeric', 'min:0'],
            'discount_total' => ['nullable', 'numeric', 'min:0'],
            'grand_total' => ['nullable', 'numeric', 'min:0'],
            'total' => ['nullable', 'numeric', 'min:0'],
            'billing_address' => ['nullable', 'array'],
            'shipping_address' => ['nullable', 'array'],
            'external_id' => ['nullable', 'string', 'max:120'],
            'external_source' => ['nullable', 'string', 'max:60'],
            'placed_at' => ['nullable', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'carrier_reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', 'min:1'],
            'items.*.combination_id' => ['nullable', 'integer', 'min:1'],
            'items.*.sku' => ['nullable', 'string', 'max:80'],
            'items.*.name' => ['required', 'string', 'max:200'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.total' => ['nullable', 'numeric', 'min:0'],
        ]);

        $number = trim(strip_tags((string) ($data['number'] ?? '')));
        if ($number !== '') {
            $existing = Order::query()->where('number', $number)->first();
            if ($existing) {
                return response()->json([
                    'message' => 'Order already exists.',
                    'data' => $this->presentOrder($existing),
                ], 200);
            }
        } else {
            $number = app(OrderNumberService::class)->next();
        }

        OrderStageCatalog::seed();
        $paid = (bool) ($data['paid'] ?? (($data['payment_status'] ?? '') === 'paid'));
        $stageCode = trim((string) ($data['status'] ?? $data['stage_code'] ?? ($paid ? 'processing' : 'pending')));
        $stage = app(OrderStageService::class)->findByCode($stageCode);

        $defaultCurrency = (string) (Currency::query()->where('is_default', true)->value('code') ?: 'USD');
        $currency = strtoupper(trim((string) ($data['currency_code'] ?? $data['currency'] ?? $defaultCurrency)));

        $computedSubtotal = 0.0;
        foreach ($data['items'] as $item) {
            $qty = max(0.01, (float) ($item['qty'] ?? 1));
            $unit = max(0.0, round((float) ($item['unit_price'] ?? $item['price'] ?? 0), 2));
            $line = max(0.0, round((float) ($item['total'] ?? ($unit * $qty)), 2));
            $computedSubtotal += $line;
        }

        $shipping = max(0.0, round((float) ($data['shipping_total'] ?? $data['shipping'] ?? 0), 2));
        $tax = max(0.0, round((float) ($data['tax_total'] ?? $data['tax'] ?? 0), 2));
        $discount = max(0.0, round((float) ($data['discount_total'] ?? 0), 2));
        $subtotal = isset($data['subtotal'])
            ? max(0.0, round((float) $data['subtotal'], 2))
            : round($computedSubtotal, 2);
        $grandTotal = isset($data['grand_total']) || isset($data['total'])
            ? max(0.0, round((float) ($data['grand_total'] ?? $data['total']), 2))
            : max(0.0, round($subtotal + $shipping + $tax - $discount, 2));

        $billing = $this->normalizeAddress($data['billing_address'] ?? []);
        $shippingAddr = $this->normalizeAddress($data['shipping_address'] ?? $billing, $billing);

        $paymentDetails = array_filter([
            'external_id' => $data['external_id'] ?? null,
            'external_source' => $data['external_source'] ?? null,
            'placed_at' => $data['placed_at'] ?? null,
            'payment_reference' => $data['payment_reference'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $fulfillmentDetails = array_filter([
            'carrier_reference' => $data['carrier_reference'] ?? null,
            'external_id' => $data['external_id'] ?? null,
            'external_source' => $data['external_source'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        // Order, items and note are written together, so a failure never leaves a partial order behind.
        $order = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $number, $stage, $paid, $currency, $subtotal, $shipping, $tax, $discount, $grandTotal, $billing, $shippingAddr, $paymentDetails, $fulfillmentDetails) {
            $order = Order::createTrusted([
                'store_id' => app(StoreContext::class)->store()?->id,
                'customer_id' => ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
                'number' => $number,
                'email' => strtolower(trim((string) $data['email'])),
                'status' => $stage?->code ?? 'pending',
                'order_stage_id' => $stage?->id,
                'payment_status' => $data['payment_status'] ?? ($paid ? 'paid' : 'pending'),
                'currency_code' => $currency !== '' ? $currency : 'USD',
                'currency_rate' => 1,
                'subtotal' => $subtotal,
                'shipping_total' => $shipping,
                'tax_total' => $tax,
                'discount_total' => $discount,
                'grand_total' => $grandTotal,
                'amount_paid' => $paid ? $grandTotal : 0,
                'amount_due' => $paid ? 0 : $grandTotal,
                'billing_address' => $billing,
                'shipping_address' => $shippingAddr,
                'payment_details' => $paymentDetails !== [] ? $paymentDetails : null,
                'fulfillment_details' => $fulfillmentDetails !== [] ? $fulfillmentDetails : null,
                'channel' => (string) ($data['external_source'] ?? 'console_api'),
            ]);

            foreach ($data['items'] as $item) {
                $qty = max(0.01, (float) ($item['qty'] ?? 1));
                $unit = max(0.0, round((float) ($item['unit_price'] ?? $item['price'] ?? 0), 2));
                $taxAmount = max(0.0, round((float) ($item['tax_amount'] ?? 0), 2));
                $lineTotal = max(0.0, round((float) ($item['total'] ?? ($unit * $qty)), 2));

                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => ! empty($item['product_id']) ? (int) $item['product_id'] : null,
                    'combination_id' => ! empty($item['combination_id']) ? (int) $item['combination_id'] : null,
                    'sku' => Str::limit(trim((string) ($item['sku'] ?? 'CONSOLE-ITEM')), 80, ''),
                    'name' => Str::limit(trim(strip_tags((string) $item['name'])), 200, ''),
                    'qty' => $qty,
                    'unit_price' => $unit,
                    'tax_amount' => $taxAmount,
                    'total' => $lineTotal,
                ]);
            }

            if (! empty($data['note'])) {
                OrderComment::query()->create([
                    'order_id' => $order->id,
                    'author_type' => 'system',
                    'author_id' => null,
                    'visibility' => OrderComment::VISIBILITY_PRIVATE,
                    'body' => Str::limit(trim(strip_tags((string) $data['note'])), 500, ''),
                ]);
            }

            return $order;
        });

        return response()->json([
            'message' => 'Order created successfully.',
            'data' => $this->presentOrder($order->fresh()),
        ], 201);
    }

    public function updateOrderStatus(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->guardAny(['orders.manage'])) {
            return $denied;
        }

        $order = Order::query()->find($id);
        if (! $order) {
            return response()->json(['message' => 'Order not found.', 'error' => 'not_found'], 404);
        }

        $data = $request->validate([
            'status' => ['required', 'string', 'max:60'],
            'comment' => ['nullable', 'string', 'max:500'],
            'notify' => ['sometimes', 'boolean'],
        ]);

        OrderStageCatalog::seed();
        $code = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($data['status']))) ?? '';
        if ($code === '') {
            return response()->json(['message' => 'Invalid order status.', 'error' => 'validation'], 422);
        }

        try {
            app(OrderStageService::class)->apply(
                $order,
                $code,
                trim((string) ($data['comment'] ?? 'Status updated via Console API')),
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'status_error'], 422);
        }

        return response()->json([
            'message' => 'Order status updated successfully.',
            'data' => $this->presentOrder($order->fresh()),
        ]);
    }

    public function refundOrder(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->guardAny(['orders.manage'])) {
            return $denied;
        }

        $order = Order::query()->find($id);
        if (! $order) {
            return response()->json(['message' => 'Order not found.', 'error' => 'not_found'], 404);
        }

        $amount = (float) ($request->input('refund.grand_total')
            ?? $request->input('amount')
            ?? $request->input('grand_total')
            ?? 0);
        if ($amount <= 0) {
            $amount = max(0.0, round((float) $order->grand_total - (float) ($order->refunded_total ?? 0), 2));
        }
        if ($amount <= 0) {
            return response()->json(['message' => 'Refund amount must be greater than zero.', 'error' => 'validation'], 422);
        }

        $before = round((float) ($order->refunded_total ?? 0), 2);
        try {
            app(PaymentRefundService::class)->refundAmount(
                $order,
                $amount,
                trim((string) ($request->input('comment') ?? 'Refund via Console API')),
            );
        } catch (ValidationException $e) {
            $messages = collect($e->errors())->flatten()->filter()->values()->all();

            return response()->json(['message' => $messages[0] ?? 'Refund failed.', 'error' => 'refund_error'], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'refund_error'], 422);
        }

        $fresh = $order->fresh();
        if (round((float) ($fresh->refunded_total ?? 0), 2) <= $before) {
            return response()->json([
                'message' => 'Refund was not applied. Order payment status must be paid or partially_refunded.',
                'error' => 'refund_error',
            ], 422);
        }

        return response()->json([
            'message' => 'Order refunded successfully.',
            'data' => $this->presentOrder($fresh),
        ], 201);
    }

    public function bulkInventories(Request $request): JsonResponse
    {
        if ($denied = $this->guardAny(['catalog.manage'])) {
            return $denied;
        }

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.sku' => ['required', 'string', 'max:80'],
            'items.*.qty' => ['required', 'numeric', 'min:0'],
            'items.*.warehouse_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $defaultWarehouseId = (int) (Warehouse::query()->orderBy('id')->value('id') ?? 0);
        if ($defaultWarehouseId < 1) {
            return response()->json(['message' => 'No warehouse configured.', 'error' => 'warehouse_missing'], 422);
        }

        $inventory = app(InventoryService::class);
        $updated = [];
        $errors = [];

        foreach ($data['items'] as $idx => $entry) {
            $sku = trim((string) $entry['sku']);
            $product = Product::query()->where('sku', $sku)->first();
            if (! $product) {
                $errors[] = ['index' => $idx, 'sku' => $sku, 'error' => 'product_not_found'];
                continue;
            }

            $wid = (int) ($entry['warehouse_id'] ?? $defaultWarehouseId);
            if ($wid < 1 || ! Warehouse::query()->whereKey($wid)->exists()) {
                $errors[] = ['index' => $idx, 'sku' => $sku, 'error' => 'warehouse_not_found'];
                continue;
            }

            $qty = max(0, (float) $entry['qty']);
            $before = (float) ($product->stock_qty ?? 0);
            $inventory->syncFromForm($product, [
                'warehouse_stocks' => [[
                    'warehouse_id' => $wid,
                    'qty' => $qty,
                    'reserved_qty' => 0,
                ]],
            ], $before);

            $stock = WarehouseStock::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $wid)
                ->first();

            $updated[] = [
                'product_id' => (int) $product->id,
                'sku' => (string) $product->sku,
                'warehouse_id' => $wid,
                'qty' => (float) ($stock?->qty ?? $qty),
            ];
        }

        return response()->json([
            'message' => 'Bulk inventory sync completed.',
            'data' => $updated,
            'errors' => $errors,
        ], $updated === [] && $errors !== [] ? 422 : 200);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function guardAny(array $permissions): ?JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof Admin) {
            return response()->json(['message' => 'Unauthenticated.', 'error' => 'unauthenticated'], 401);
        }
        foreach ($permissions as $perm) {
            if ($admin->hasPermission($perm)) {
                return null;
            }
        }

        return response()->json(['message' => 'Forbidden.', 'error' => 'forbidden'], 403);
    }

    /**
     * @param  array<string, mixed>  $address
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    private function normalizeAddress(array $address, array $fallback = []): array
    {
        $source = $address !== [] ? $address : $fallback;

        return [
            'first_name' => trim((string) ($source['first_name'] ?? '')),
            'last_name' => trim((string) ($source['last_name'] ?? '')),
            'phone' => trim((string) ($source['phone'] ?? '')),
            'line1' => trim((string) ($source['line1'] ?? '')),
            'line2' => isset($source['line2']) ? trim((string) $source['line2']) : null,
            'city' => trim((string) ($source['city'] ?? '')),
            'state' => isset($source['state']) ? trim((string) $source['state']) : null,
            'postal_code' => isset($source['postal_code']) ? trim((string) $source['postal_code']) : null,
            'country_code' => strtoupper(trim((string) ($source['country_code'] ?? ''))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOrder(Order $order): array
    {
        $order->loadMissing('items');

        return [
            'id' => (int) $order->id,
            'number' => (string) $order->number,
            'email' => (string) $order->email,
            'status' => (string) $order->status,
            'payment_status' => (string) ($order->payment_status ?? 'pending'),
            'currency_code' => (string) ($order->currency_code ?? 'USD'),
            'subtotal' => (float) ($order->subtotal ?? 0),
            'shipping_total' => (float) ($order->shipping_total ?? 0),
            'tax_total' => (float) ($order->tax_total ?? 0),
            'discount_total' => (float) ($order->discount_total ?? 0),
            'grand_total' => (float) ($order->grand_total ?? 0),
            'refunded_total' => (float) ($order->refunded_total ?? 0),
            'billing_address' => is_array($order->billing_address) ? $order->billing_address : [],
            'shipping_address' => is_array($order->shipping_address) ? $order->shipping_address : [],
            'items' => $order->items->map(fn (OrderItem $item) => [
                'id' => (int) $item->id,
                'product_id' => $item->product_id ? (int) $item->product_id : null,
                'combination_id' => $item->combination_id ? (int) $item->combination_id : null,
                'sku' => (string) ($item->sku ?? ''),
                'name' => (string) ($item->name ?? ''),
                'qty' => (float) ($item->qty ?? 0),
                'unit_price' => (float) ($item->unit_price ?? 0),
                'tax_amount' => (float) ($item->tax_amount ?? 0),
                'total' => (float) ($item->total ?? 0),
            ])->values()->all(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }
}
