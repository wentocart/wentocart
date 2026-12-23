<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\InventoryMovement;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Localization\Models\Currency;
use App\Domain\Localization\Models\Language;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\PosCashMovement;
use App\Domain\Order\Models\PosHeldOrder;
use App\Domain\Order\Models\PosOutlet;
use App\Domain\Order\Models\PosSession;
use App\Domain\Order\Services\OrderNumberService;
use App\Domain\Order\Services\PaymentRefundService;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Store\StoreContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosRegisterController extends Controller
{
    public function index(Request $request): Response
    {
        $storeId = app(StoreContext::class)->id() ?: 1;
        $locale = Language::defaultCode();

        $outlets = PosOutlet::query()
            ->where(fn ($q) => $q->where('store_id', $storeId)->orWhereNull('store_id'))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        if ($outlets->isEmpty()) {
            $outlets = collect([PosOutlet::query()->create([
                'store_id' => $storeId,
                'name' => 'Main Retail Outlet',
                'code' => 'MAIN-'.$storeId,
                'default_tax_rate' => 0,
                'receipt_footer' => 'Thank you for shopping with us!',
                'is_active' => true,
            ])]);
        }

        $selectedOutletId = (int) ($request->integer('outlet_id') ?: $outlets->first()->id);

        $activeSession = PosSession::query()
            ->with('cashMovements')
            ->where('store_id', $storeId)
            ->where('outlet_id', $selectedOutletId)
            ->where('status', 'open')
            ->latest('id')
            ->first();

        $products = Product::query()
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->where('is_enabled', true)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'barcode' => $p->barcode ?? $p->sku,
                'name' => $p->translations->first()?->name ?? $p->sku,
                'price' => (float) $p->price,
                'stock_qty' => (int) $p->stock_qty,
            ]);

        $heldOrders = PosHeldOrder::query()
            ->where('store_id', $storeId)
            ->where('outlet_id', $selectedOutletId)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return Inertia::render('Pos/Register', [
            'outlets' => $outlets->values(),
            'selected_outlet_id' => $selectedOutletId,
            'session' => $activeSession,
            'products' => $products,
            'held_orders' => $heldOrders,
            'payment_methods' => PaymentMethod::query()->where('is_enabled', true)->orderBy('position')->get(['id', 'code', 'name']),
            'currency' => (string) (Currency::query()->where('is_default', true)->value('code') ?: 'USD'),
        ]);
    }

    public function storeOutlet(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:40', 'unique:pos_outlets,code'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:40'],
            'warehouse_id' => ['nullable', 'integer'],
            'default_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'receipt_header' => ['nullable', 'string', 'max:1000'],
            'receipt_footer' => ['nullable', 'string', 'max:1000'],
        ]);

        $data['store_id'] = app(StoreContext::class)->id() ?: 1;
        $data['code'] = strtoupper(trim($data['code']));
        $data['default_tax_rate'] = (float) ($data['default_tax_rate'] ?? 0);
        $data['is_active'] = true;

        $outlet = PosOutlet::query()->create($data);

        return response()->json(['outlet' => $outlet], 201);
    }

    public function searchProducts(Request $request): JsonResponse
    {
        $q = trim($request->string('q')->toString());
        $locale = Language::defaultCode();

        $rows = Product::query()
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->where('is_enabled', true)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('sku', 'like', "%{$q}%")
                        ->orWhere('barcode', 'like', "%{$q}%")
                        ->orWhereHas('translations', fn ($t) => $t->where('name', 'like', "%{$q}%"));
                });
            })
            ->limit(50)
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'barcode' => $p->barcode ?? $p->sku,
                'name' => $p->translations->first()?->name ?? $p->sku,
                'price' => (float) $p->price,
                'stock_qty' => (int) $p->stock_qty,
            ]);

        return response()->json(['products' => $rows]);
    }

    public function searchCustomers(Request $request): JsonResponse
    {
        $q = trim($request->string('q')->toString());
        $storeId = app(StoreContext::class)->id() ?: 1;

        $rows = Customer::query()
            ->where('store_id', $storeId)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('email', 'like', "%{$q}%")
                        ->orWhere('first_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%")
                        ->orWhere('phone', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get(['id', 'first_name', 'last_name', 'email', 'phone']);

        return response()->json(['customers' => $rows]);
    }

    public function createCustomer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $storeId = app(StoreContext::class)->id() ?: 1;
        $existing = Customer::query()->where('store_id', $storeId)->where('email', $data['email'])->first();
        if ($existing) {
            return response()->json(['customer' => $existing]);
        }

        $customer = Customer::createTrusted([
            'store_id' => $storeId,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? '',
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make(Str::random(24)),
            'is_active' => true,
        ]);

        return response()->json(['customer' => $customer], 201);
    }

    public function openSession(Request $request): JsonResponse
    {
        $data = $request->validate([
            'outlet_id' => ['nullable', 'integer'],
            'register_name' => ['nullable', 'string', 'max:80'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $storeId = app(StoreContext::class)->id() ?: 1;
        $outletId = ! empty($data['outlet_id']) ? (int) $data['outlet_id'] : null;

        $existing = PosSession::query()
            ->with('cashMovements')
            ->where('store_id', $storeId)
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->where('status', 'open')
            ->first();
        if ($existing) {
            return response()->json(['session' => $existing]);
        }

        $session = PosSession::query()->create([
            'store_id' => $storeId,
            'outlet_id' => $outletId,
            'admin_id' => Auth::guard('admin')->id(),
            'register_name' => trim((string) ($data['register_name'] ?? 'Main Register')),
            'opening_cash' => round((float) $data['opening_cash'], 2),
            'status' => 'open',
            'opened_at' => now(),
        ]);

        return response()->json(['session' => $session->fresh('cashMovements')], 201);
    }

    public function recordCashMovement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'integer', 'exists:pos_sessions,id'],
            'type' => ['required', 'string', 'in:pay_in,pay_out,drop'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $session = PosSession::query()->where('status', 'open')->findOrFail((int) $data['session_id']);
        $movement = PosCashMovement::query()->create([
            'pos_session_id' => $session->id,
            'admin_id' => Auth::guard('admin')->id(),
            'type' => $data['type'],
            'amount' => round((float) $data['amount'], 2),
            'reason' => $data['reason'] ?? null,
        ]);

        return response()->json([
            'movement' => $movement,
            'session' => $session->fresh('cashMovements'),
        ], 201);
    }

    public function closeSession(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'integer', 'exists:pos_sessions,id'],
            'closing_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $session = PosSession::query()->with('cashMovements')->findOrFail((int) $data['session_id']);

        $orders = Order::query()
            ->where('channel', 'pos')
            ->when($session->outlet_id, fn ($q) => $q->where('pos_outlet_id', $session->outlet_id))
            ->where('created_at', '>=', $session->opened_at)
            ->where('payment_status', 'paid')
            ->get(['grand_total', 'payment_details']);

        $cashSales = 0.0;
        $cardSales = 0.0;
        $otherSales = 0.0;

        foreach ($orders as $order) {
            $tenders = $order->payment_details['tenders'] ?? null;
            if (is_array($tenders) && $tenders !== []) {
                foreach ($tenders as $t) {
                    $m = strtolower((string) ($t['method'] ?? 'other'));
                    $amt = round((float) ($t['applied'] ?? $t['amount'] ?? 0), 2);
                    if ($m === 'cash') {
                        $cashSales = round($cashSales + $amt, 2);
                    } elseif ($m === 'card') {
                        $cardSales = round($cardSales + $amt, 2);
                    } else {
                        $otherSales = round($otherSales + $amt, 2);
                    }
                }
            } else {
                $cashSales = round($cashSales + (float) $order->grand_total, 2);
            }
        }

        $payIns = (float) $session->cashMovements->where('type', 'pay_in')->sum('amount');
        $payOuts = (float) $session->cashMovements->whereIn('type', ['pay_out', 'drop'])->sum('amount');

        $expected = round((float) $session->opening_cash + $cashSales + $payIns - $payOuts, 2);
        $closing = round((float) $data['closing_cash'], 2);

        $session->forceFill([
            'closing_cash' => $closing,
            'expected_cash' => $expected,
            'cash_sales' => $cashSales,
            'card_sales' => $cardSales,
            'other_sales' => $otherSales,
            'variance' => round($closing - $expected, 2),
            'status' => 'closed',
            'closed_at' => now(),
            'notes' => $data['notes'] ?? null,
        ])->save();

        return response()->json(['session' => $session->fresh('cashMovements')]);
    }

    public function holdOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'outlet_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:80'],
            'customer_id' => ['nullable', 'integer'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'items' => ['required', 'array', 'min:1'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $held = PosHeldOrder::query()->create([
            'store_id' => app(StoreContext::class)->id() ?: 1,
            'outlet_id' => $data['outlet_id'] ?? null,
            'admin_id' => Auth::guard('admin')->id(),
            'reference' => trim((string) ($data['reference'] ?? ('HOLD-'.strtoupper(Str::random(5))))),
            'customer_id' => $data['customer_id'] ?? null,
            'customer_name' => $data['customer_name'] ?? 'Walk-in Customer',
            'items' => $data['items'],
            'discount_amount' => round((float) ($data['discount_amount'] ?? 0), 2),
            'note' => $data['note'] ?? null,
        ]);

        return response()->json(['held_order' => $held], 201);
    }

    public function deleteHeldOrder(PosHeldOrder $held): JsonResponse
    {
        $held->delete();

        return response()->json(['deleted' => true]);
    }

    public function recentOrders(Request $request): JsonResponse
    {
        $outletId = $request->integer('outlet_id');
        $orders = Order::query()
            ->with('items')
            ->where('channel', 'pos')
            ->when($outletId > 0, fn ($q) => $q->where('pos_outlet_id', $outletId))
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json(['orders' => $orders]);
    }

    public function refundOrder(Request $request, Order $order, PaymentRefundService $refunds, InventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
            'restock' => ['nullable', 'boolean'],
        ]);

        // The register refunds only its own sales. Web orders go through the order screen, which checks orders.manage.
        abort_unless($order->channel === 'pos', 404);

        $amount = round((float) ($data['amount'] ?? $order->grand_total), 2);
        $reason = trim((string) ($data['reason'] ?? 'In-store POS return'));
        $refundedBefore = round((float) $order->refunded_total, 2);
        $refunds->refundAmount($order, $amount, $reason);
        $order->refresh();

        if (round((float) $order->refunded_total, 2) <= $refundedBefore) {
            throw ValidationException::withMessages(['amount' => 'Nothing left to refund on this order.']);
        }

        // Restock once, when this refund settles the order in full. Partial refunds and repeated calls never add stock.
        if (($data['restock'] ?? true) && $order->payment_status === 'refunded') {
            $order->loadMissing('items.product');
            foreach ($order->items as $item) {
                if ($item->product) {
                    $inventory->restock(
                        $item->product,
                        (float) $item->qty,
                        InventoryMovement::ACTION_RETURN,
                        'POS Return '.$order->number,
                        null,
                        $item->combination_id ? (int) $item->combination_id : null,
                    );
                }
            }
        }

        return response()->json(['order' => $order->fresh('items')]);
    }

    public function checkout(Request $request, OrderNumberService $numbers, InventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'outlet_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'customer_email' => ['nullable', 'email'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.name' => ['nullable', 'string', 'max:255'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_type' => ['nullable', 'string', 'in:fixed,percent'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tender_type' => ['nullable', 'string', 'in:cash,card,split,store_credit,other'],
            'amount_tendered' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required_with:payments', 'string', 'in:cash,card,store_credit,gift_card,other'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
            'offline_uuid' => ['nullable', 'string', 'max:64'],
            'held_order_id' => ['nullable', 'integer'],
            'payment_method_id' => ['nullable', 'integer'],
        ]);

        $result = $this->persistPosOrder($data, $numbers, $inventory);

        if (! empty($data['held_order_id'])) {
            PosHeldOrder::query()->whereKey((int) $data['held_order_id'])->delete();
        }

        return response()->json($result, 201);
    }

    public function syncOffline(Request $request, OrderNumberService $numbers, InventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        $synced = [];
        foreach ($data['orders'] as $entry) {
            if (! is_array($entry) || empty($entry['items'])) {
                continue;
            }
            $synced[] = $this->persistPosOrder($entry, $numbers, $inventory);
        }

        return response()->json([
            'synced_count' => count($synced),
            'orders' => $synced,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{order: Order, change_due: float}
     */
    protected function persistPosOrder(array $data, OrderNumberService $numbers, InventoryService $inventory): array
    {
        $offlineUuid = isset($data['offline_uuid']) ? trim((string) $data['offline_uuid']) : null;
        if ($offlineUuid !== null && $offlineUuid !== '') {
            $existing = Order::query()->with('items')->where('offline_uuid', $offlineUuid)->first();
            if ($existing) {
                return [
                    'order' => $existing,
                    'change_due' => (float) ($existing->payment_details['change_due'] ?? 0),
                ];
            }
        }

        $storeId = app(StoreContext::class)->id() ?: 1;
        $locale = Language::defaultCode();
        $outlet = ! empty($data['outlet_id']) ? PosOutlet::query()->find((int) $data['outlet_id']) : null;
        $customer = ! empty($data['customer_id']) ? Customer::query()->find((int) $data['customer_id']) : null;

        $order = DB::transaction(function () use ($data, $numbers, $inventory, $storeId, $locale, $outlet, $customer, $offlineUuid) {
            $subtotal = 0.0;
            $lines = [];

            foreach ($data['items'] as $entry) {
                $pid = (int) ($entry['product_id'] ?? 0);
                $qty = max(1, (int) ($entry['qty'] ?? 1));
                $product = $pid > 0
                    ? Product::query()->with(['translations' => fn ($t) => $t->where('language_code', $locale)])->find($pid)
                    : null;

                $unit = $product
                    ? round((float) ($entry['unit_price'] ?? $product->price), 2)
                    : round((float) ($entry['unit_price'] ?? 0), 2);
                $lineTotal = round($unit * $qty, 2);
                $subtotal = round($subtotal + $lineTotal, 2);

                $lines[] = [
                    'product' => $product,
                    'qty' => $qty,
                    'unit_price' => $unit,
                    'total' => $lineTotal,
                    'sku' => $product?->sku ?? 'CUSTOM-POS',
                    'name' => $product?->translations->first()?->name ?? (string) ($entry['name'] ?? 'Custom Item'),
                ];
            }

            $rawDiscount = (float) ($data['discount_amount'] ?? 0);
            $discount = ($data['discount_type'] ?? 'fixed') === 'percent'
                ? round($subtotal * (min(100, max(0, $rawDiscount)) / 100), 2)
                : round(min($subtotal, max(0, $rawDiscount)), 2);

            $taxable = max(0, round($subtotal - $discount, 2));
            $taxRate = (float) ($data['tax_rate'] ?? $outlet?->default_tax_rate ?? 0);
            $taxTotal = round($taxable * ($taxRate / 100), 2);
            $grand = round($taxable + $taxTotal, 2);

            $tenders = [];
            $tenderedTotal = 0.0;
            if (! empty($data['payments']) && is_array($data['payments'])) {
                $remaining = $grand;
                foreach ($data['payments'] as $p) {
                    $amt = round((float) ($p['amount'] ?? 0), 2);
                    if ($amt <= 0) {
                        continue;
                    }
                    $applied = min($remaining, $amt);
                    $remaining = max(0, round($remaining - $applied, 2));
                    $tenderedTotal = round($tenderedTotal + $amt, 2);
                    $tenders[] = [
                        'method' => (string) ($p['method'] ?? 'cash'),
                        'amount' => $amt,
                        'applied' => $applied,
                    ];
                }
            } else {
                $amt = round((float) ($data['amount_tendered'] ?? $grand), 2);
                $tenderedTotal = $amt;
                $tenders[] = [
                    'method' => (string) ($data['tender_type'] ?? 'cash'),
                    'amount' => $amt,
                    'applied' => min($grand, $amt),
                ];
            }

            $changeDue = max(0, round($tenderedTotal - $grand, 2));

            $order = Order::createTrusted([
                'number' => $numbers->next(),
                'customer_id' => $customer?->id,
                'email' => $customer?->email ?? ($data['customer_email'] ?? 'pos-walkin@store.local'),
                'status' => 'completed',
                'channel' => 'pos',
                'currency_code' => (string) (Currency::query()->where('is_default', true)->value('code') ?: 'USD'),
                'currency_rate' => 1,
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'shipping_total' => 0,
                'discount_total' => $discount,
                'grand_total' => $grand,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'payment_status' => 'paid',
                'amount_paid' => $grand,
                'amount_due' => 0,
                'payment_details' => [
                    'pos_tender_type' => count($tenders) > 1 ? 'split' : ($tenders[0]['method'] ?? 'cash'),
                    'tenders' => $tenders,
                    'amount_tendered' => $tenderedTotal,
                    'change_due' => $changeDue,
                    'outlet_name' => $outlet?->name,
                ],
                'billing_address' => [
                    'first_name' => $customer?->first_name ?? 'Walk-in',
                    'last_name' => $customer?->last_name ?? 'Customer',
                ],
                'shipping_address' => [
                    'first_name' => $customer?->first_name ?? 'Walk-in',
                    'last_name' => $customer?->last_name ?? 'Customer',
                ],
                'store_id' => $storeId,
                'pos_outlet_id' => $outlet?->id,
                'offline_uuid' => $offlineUuid ?: null,
            ]);

            foreach ($lines as $line) {
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $line['product']?->id,
                    'sku' => $line['sku'],
                    'name' => $line['name'],
                    'qty' => $line['qty'],
                    'unit_price' => $line['unit_price'],
                    'total' => $line['total'],
                ]);
                if ($line['product']) {
                    $inventory->deduct($line['product'], $line['qty'], 'POS Sale '.$order->number);
                }
            }

            return $order->fresh(['items']);
        });

        return [
            'order' => $order,
            'change_due' => (float) ($order->payment_details['change_due'] ?? 0),
        ];
    }
}
