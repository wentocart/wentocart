<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Localization\Models\Currency;
use App\Domain\Localization\Money;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderComment;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderStage;
use App\Domain\Order\OrderStageService;
use App\Domain\Order\Services\OrderNumberService;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Settings\ShopMailer;
use App\Domain\Shipping\Models\ShippingMethod;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Allowlisted order payment writes for extensions (partial / instalment progress).
 * No arbitrary column dumps — core validates amounts against grand_total.
 */
class ModuleOrdersWrite
{
    /** @var list<string> */
    protected array $detailKeys = [
        'plan_code', 'next_due_at', 'notes', 'schedule',
    ];

    /** @var list<string> */
    protected array $fulfillmentKeys = [
        'pickup_code', 'pickup_label', 'pickup_address', 'pickup_at', 'notes',
    ];

    /** @var list<string> */
    protected array $statuses = [
        'pending', 'partial', 'paid', 'failed', 'refunded',
    ];

    public function __construct(protected PluginManifest $manifest) {}

    /**
     * Store schedule / plan metadata on the order (merged into payment_details).
     *
     * @param  array<string, mixed>  $details
     */
    public function setPaymentDetails(int $orderId, array $details): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $merged = array_merge(
            is_array($order->payment_details) ? $order->payment_details : [],
            $this->sanitizeDetails($details),
            ['extension' => $this->manifest->id()]
        );
        $order->updateTrusted(['payment_details' => $merged]);
    }

    /**
     * Record a payment toward the order balance (down payment or later instalment).
     *
     * @param  array<string, mixed>|null  $details  optional payment_details merge
     */
    public function recordPayment(int $orderId, float $amount, ?array $details = null): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'amount must be greater than 0.']);
        }

        $grand = round((float) $order->grand_total, 2);
        $already = $order->amount_paid !== null ? round((float) $order->amount_paid, 2) : 0.0;
        $paid = round($already + $amount, 2);
        if ($paid > $grand + 0.009) {
            throw ValidationException::withMessages(['amount' => 'Payment would exceed the order total.']);
        }

        $due = round(max(0, $grand - $paid), 2);
        $status = $due <= 0.009 ? 'paid' : 'partial';

        $payload = [
            'amount_paid' => $paid,
            'amount_due' => $due,
            'payment_status' => $status,
        ];
        if ($details !== null) {
            $payload['payment_details'] = array_merge(
                is_array($order->payment_details) ? $order->payment_details : [],
                $this->sanitizeDetails($details),
                ['extension' => $this->manifest->id()]
            );
        }

        $order->updateTrusted($payload);
        wento_action('order.status', 'after', [
            'id' => $order->id,
            'number' => $order->number,
            'payment_status' => $status,
            'amount_paid' => $paid,
            'amount_due' => $due,
        ]);
    }

    /**
     * Store pickup / click-collect details on the order.
     *
     * @param  array<string, mixed>  $details
     */
    public function setFulfillmentDetails(int $orderId, array $details): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $clean = [];
        foreach ($this->fulfillmentKeys as $key) {
            if (! array_key_exists($key, $details) || ! is_string($details[$key])) {
                continue;
            }
            $value = Str::limit(trim(strip_tags($details[$key])), $key === 'notes' ? 500 : 180, '');
            if ($value !== '') {
                $clean[$key] = $value;
            }
        }
        $clean['extension'] = $this->manifest->id();
        $order->updateTrusted([
            'fulfillment_details' => array_merge(
                is_array($order->fulfillment_details) ? $order->fulfillment_details : [],
                $clean
            ),
        ]);
    }

    /**
     * Set payment_status only when it matches allowlisted values.
     */
    public function setPaymentStatus(int $orderId, string $status): void
    {
        $this->assertCanWrite();
        $status = strtolower(trim($status));
        if (! in_array($status, $this->statuses, true)) {
            throw ValidationException::withMessages(['payment_status' => 'Unsupported payment status.']);
        }
        $order = $this->findOrder($orderId);
        $order->updateTrusted(['payment_status' => $status]);
        wento_action('order.status', 'after', [
            'id' => $order->id,
            'number' => $order->number,
            'payment_status' => $status,
        ]);
    }

    /**
     * Assign (or clear) an enabled staff admin on the order.
     */
    public function assignAdmin(int $orderId, ?int $adminId): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        if ($adminId === null || $adminId === 0) {
            $order->updateTrusted(['assigned_admin_id' => null]);

            return;
        }
        $admin = Admin::query()->where('is_enabled', true)->find($adminId);
        if (! $admin) {
            throw ValidationException::withMessages(['assigned_admin_id' => 'Staff member was not found or is disabled.']);
        }
        $order->updateTrusted(['assigned_admin_id' => (int) $admin->id]);
    }

    /**
     * Move an order to an enabled journey stage (pending, processing, shipped, …).
     * Goes through OrderStageService (stock / mail / history).
     */
    public function setStatus(int $orderId, string $stageCode, ?string $comment = null): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $code = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($stageCode))) ?? '';
        if ($code === '') {
            throw ValidationException::withMessages(['status' => 'Invalid order stage.']);
        }
        $note = $comment !== null
            ? Str::limit(trim(strip_tags($comment)), 250, '')
            : null;

        $stage = app(\App\Domain\Order\OrderStageService::class)->findByCode($code);
        if (! $stage || ! $stage->is_enabled) {
            throw ValidationException::withMessages(['status' => 'Unknown or disabled order stage.']);
        }

        wento_action('order.status', 'before', [
            'id' => $order->id,
            'number' => $order->number,
            'status' => $code,
        ]);
        $fresh = app(OrderStageService::class)->apply($order, $code, $note);
        wento_action('order.status', 'after', [
            'id' => $fresh->id,
            'number' => $fresh->number,
            'status' => $fresh->status,
            'payment_status' => $fresh->payment_status,
        ]);
    }

    /**
     * List all order stages for connector mapping.
     *
     * @return list<array{id: int, code: string, name: string, position: int, is_enabled: bool}>
     */
    public function listStages(): array
    {
        if (! $this->manifest->can(Capabilities::ORDERS_READ) && ! $this->manifest->can(Capabilities::ORDERS_WRITE)) {
            throw new InvalidArgumentException('This app did not declare orders.read or orders.write.');
        }

        return OrderStage::query()
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'position', 'is_enabled'])
            ->map(fn (OrderStage $stage) => [
                'id' => (int) $stage->id,
                'code' => (string) $stage->code,
                'name' => (string) $stage->name,
                'position' => (int) $stage->position,
                'is_enabled' => (bool) $stage->is_enabled,
            ])
            ->values()
            ->all();
    }

    /**
     * Create (or return existing) order stage.
     */
    public function createStage(string $name, ?string $code = null): int
    {
        $this->assertCanWrite();
        $name = trim(strip_tags($name));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Stage name is required.']);
        }
        $slug = Str::slug($code !== null && trim($code) !== '' ? $code : $name, '_');
        if ($slug === '') {
            $slug = 'stage_'.substr(md5($name), 0, 8);
        }

        $existing = OrderStage::query()
            ->where('code', $slug)
            ->orWhereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }

        $stage = OrderStage::query()->create([
            'code' => $slug,
            'name' => $name,
            'buyer_label' => $name,
            'tone' => 'slate',
            'lane' => 'inbox',
            'is_system' => false,
            'is_enabled' => true,
            'position' => ((int) OrderStage::query()->max('position')) + 1,
        ]);

        return (int) $stage->id;
    }

    /**
     * Create a historical/imported order without sending buyer emails.
     *
     * Besides email, number, customer_id, currency, total, subtotal, shipping, tax, paid, stage_code, addresses, note and
     * items, since 1.2.0:
     * - discount, fee: totals of the order
     * - currency_rate: units of the order currency for 1 of the shop currency; default is the rate of the shop
     * - payment_method, shipping_method: id or code of a method of this shop
     * - placed_at: the real date of the order (a date in the future or before 2000 is ignored)
     * - book_stock: true takes the goods out of stock, for orders sold just now on another channel. Items need a product_id,
     *   and a combination_id for variants. Stock may fall below zero, because the goods are sold already.
     *
     * An order number that exists already returns that order; nothing is changed or booked twice.
     *
     * @param  array<string, mixed>  $input
     */
    public function createImported(array $input): int
    {
        $this->assertCanWrite();
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'A valid order email is required.']);
        }

        $number = trim(strip_tags((string) ($input['number'] ?? '')));
        if ($number !== '') {
            $existing = Order::query()->where('number', $number)->first();
            if ($existing) {
                return (int) $existing->id;
            }
        } else {
            $number = app(OrderNumberService::class)->next();
        }

        $total = max(0.0, round((float) ($input['total'] ?? 0), 2));
        $shipping = max(0.0, round((float) ($input['shipping'] ?? 0), 2));
        $tax = max(0.0, round((float) ($input['tax'] ?? 0), 2));
        $discount = max(0.0, round((float) ($input['discount'] ?? 0), 2));
        $fee = max(0.0, round((float) ($input['fee'] ?? 0), 2));
        $subtotal = isset($input['subtotal']) ? max(0.0, round((float) $input['subtotal'], 2)) : max(0.0, round($total - $shipping - $tax - $fee + $discount, 2));
        $paid = (bool) ($input['paid'] ?? false);
        $stageCode = trim((string) ($input['stage_code'] ?? ($paid ? 'processing' : 'pending')));
        $stage = app(OrderStageService::class)->findByCode($stageCode);
        $defaultCurrency = (string) (Currency::query()->where('is_default', true)->value('code') ?: 'USD');
        $currency = strtoupper(trim((string) ($input['currency'] ?? $defaultCurrency)));

        $rate = is_numeric($input['currency_rate'] ?? null) && (float) $input['currency_rate'] > 0
            ? round((float) $input['currency_rate'], 6)
            : ($currency === $defaultCurrency ? 1.0 : Money::rateFor($currency));
        $placedAt = $this->importedDate($input['placed_at'] ?? null);
        $paymentMethodId = $this->methodId(PaymentMethod::class, $input['payment_method'] ?? null);
        $shippingMethodId = $this->methodId(ShippingMethod::class, $input['shipping_method'] ?? null);

        $billingAddress = $this->normalizeImportedAddress($input['billing_address'] ?? null);
        $shippingAddress = $this->normalizeImportedAddress($input['shipping_address'] ?? null, $billingAddress);

        $paymentDetails = array_filter([
            'external_id' => isset($input['external_id']) ? trim((string) $input['external_id']) : null,
            'external_source' => isset($input['external_source']) ? trim((string) $input['external_source']) : null,
            'placed_at' => isset($input['placed_at']) ? trim((string) $input['placed_at']) : null,
            'payment_reference' => isset($input['payment_reference']) ? trim((string) $input['payment_reference']) : null,
        ], fn ($v) => $v !== null && $v !== '');

        $fulfillmentDetails = array_filter([
            'carrier_reference' => isset($input['carrier_reference']) ? trim((string) $input['carrier_reference']) : null,
            'external_id' => isset($input['external_id']) ? trim((string) $input['external_id']) : null,
            'external_source' => isset($input['external_source']) ? trim((string) $input['external_source']) : null,
        ], fn ($v) => $v !== null && $v !== '');

        // Order, items and note land together, so a failed import never leaves a half order that a retry would then skip.
        return (int) \Illuminate\Support\Facades\DB::transaction(function () use ($input, $email, $number, $stage, $paid, $currency, $rate, $placedAt, $paymentMethodId, $shippingMethodId, $subtotal, $discount, $fee, $shipping, $tax, $total, $billingAddress, $shippingAddress, $paymentDetails, $fulfillmentDetails): int {
            $order = ShopMailer::withoutMailTo($email, fn () => Order::createTrusted([
                // Scheduled and CLI imports have no web request; never save an order that no store shows.
                'store_id' => app(StoreContext::class)->requireId(),
                // Only a customer of this store; an id from another store is dropped.
                'customer_id' => ! empty($input['customer_id']) && \App\Domain\Customer\Models\Customer::query()->whereKey((int) $input['customer_id'])->exists()
                    ? (int) $input['customer_id']
                    : null,
                'number' => $number,
                'email' => $email,
                'status' => $stage?->code ?? 'pending',
                'order_stage_id' => $stage?->id,
                'payment_status' => $paid ? 'paid' : 'pending',
                'currency_code' => $currency !== '' ? $currency : 'USD',
                'currency_rate' => $rate,
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'fee_total' => $fee,
                'shipping_total' => $shipping,
                'tax_total' => $tax,
                'grand_total' => $total,
                'amount_paid' => $paid ? $total : 0,
                'amount_due' => $paid ? 0 : $total,
                'billing_address' => $billingAddress,
                'shipping_address' => $shippingAddress,
                'payment_details' => $paymentDetails !== [] ? $paymentDetails : null,
                'fulfillment_details' => $fulfillmentDetails !== [] ? $fulfillmentDetails : null,
                'payment_method_id' => $paymentMethodId,
                'shipping_method_id' => $shippingMethodId,
                'channel' => 'connector',
            ] + ($placedAt ? ['created_at' => $placedAt] : [])));

            foreach ((array) ($input['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $qty = max(0.01, (float) ($item['qty'] ?? 1));
                $unitPrice = max(0.0, round((float) ($item['unit_price'] ?? $item['price'] ?? 0), 2));
                $taxAmount = max(0.0, round((float) ($item['tax_amount'] ?? 0), 2));
                $lineTotal = max(0.0, round((float) ($item['total'] ?? ($unitPrice * $qty)), 2));

                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => ! empty($item['product_id']) ? (int) $item['product_id'] : null,
                    'combination_id' => ! empty($item['combination_id']) ? (int) $item['combination_id'] : null,
                    'sku' => Str::limit(trim((string) ($item['sku'] ?? 'IMPORTED')), 80, ''),
                    'name' => Str::limit(trim(strip_tags((string) ($item['name'] ?? 'Imported item'))), 200, ''),
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'tax_amount' => $taxAmount,
                    'total' => $lineTotal,
                ]);
            }
            if ($placedAt) {
                OrderItem::query()->where('order_id', $order->id)->update(['created_at' => $placedAt]);
            }
            if (filter_var($input['book_stock'] ?? false, FILTER_VALIDATE_BOOL)) {
                app(OrderStageService::class)->bookSoldElsewhere($order);
            }

            if (! empty($input['note']) && is_string($input['note'])) {
                $this->addPrivateNote((int) $order->id, Str::limit(trim(strip_tags($input['note'])), 500, ''));
            }

            return (int) $order->id;
        });
    }

    private function importedDate(mixed $raw): ?Carbon
    {
        if (! is_scalar($raw) || trim((string) $raw) === '') {
            return null;
        }
        try {
            $date = Carbon::parse(trim((string) $raw))->setTimezone((string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $date->isFuture() || $date->year < 2000 ? null : $date;
    }

    /**
     * @param  class-string<PaymentMethod|ShippingMethod>  $model
     */
    private function methodId(string $model, mixed $idOrCode): ?int
    {
        if (! is_scalar($idOrCode) || trim((string) $idOrCode) === '') {
            return null;
        }
        $key = trim((string) $idOrCode);
        $id = $model::query()->where('code', $key)->value('id') ?: (ctype_digit($key) ? $model::query()->whereKey((int) $key)->value('id') : null);

        return $id ? (int) $id : null;
    }

    /** A staff-only order comment written on behalf of this extension. */
    protected function addPrivateNote(int $orderId, string $body): void
    {
        if (trim($body) === '') {
            return;
        }
        OrderComment::query()->create([
            'order_id' => $orderId,
            'author_type' => 'system',
            'author_id' => null,
            'visibility' => OrderComment::VISIBILITY_PRIVATE,
            'body' => $body,
        ]);
    }

    /**
     * Update order stage/status quietly (no buyer email) during connector sync. The payment status stays as it is
     * (setPaymentStatus). A cancelled or returned order gives its goods back; an imported one only when book_stock was used.
     */
    public function setStatusQuiet(int $orderId, string $stageCode, ?string $comment = null): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $code = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($stageCode))) ?? '';
        if ($code === '') {
            throw ValidationException::withMessages(['status' => 'Invalid order stage.']);
        }
        $stage = app(OrderStageService::class)->findByCode($code);
        if (! $stage || ! $stage->is_enabled) {
            throw ValidationException::withMessages(['status' => 'Unknown or disabled order stage.']);
        }

        $note = $comment !== null ? Str::limit(trim(strip_tags($comment)), 250, '') : '';
        app(OrderStageService::class)->moveQuietly($order, $stage, $note !== '' ? $note : 'Synced quietly by extension.');
    }

    /**
     * Record a refund note safely on the order without executing gateway captures.
     */
    public function noteRefund(int $orderId, float $amount, ?string $reason = null): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $amount = max(0.0, round($amount, 2));

        $merged = array_merge(
            is_array($order->payment_details) ? $order->payment_details : [],
            [
                'refund_note_amount' => $amount,
                'refund_note_reason' => $reason !== null ? Str::limit(trim(strip_tags($reason)), 240, '') : null,
                'refund_noted_at' => now()->toIso8601String(),
                'extension' => $this->manifest->id(),
            ]
        );
        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $merged, $amount, $reason): void {
            $order->updateTrusted(['payment_details' => $merged]);
            $this->addPrivateNote((int) $order->id, 'Refund noted ('.number_format($amount, 2, '.', '').')'.($reason ? ': '.Str::limit(trim(strip_tags($reason)), 240, '') : '.'));
        });
    }

    /**
     * Record delivery slip / tracking metadata safely on the order.
     */
    public function noteDelivery(int $orderId, string $note, ?string $trackingNumber = null, ?string $carrier = null): void
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $cleanNote = Str::limit(trim(strip_tags($note)), 500, '');

        $merged = array_merge(
            is_array($order->fulfillment_details) ? $order->fulfillment_details : [],
            array_filter([
                'delivery_note' => $cleanNote,
                'tracking_number' => $trackingNumber !== null ? Str::limit(trim(strip_tags($trackingNumber)), 120, '') : null,
                'carrier' => $carrier !== null ? Str::limit(trim(strip_tags($carrier)), 120, '') : null,
                'delivery_noted_at' => now()->toIso8601String(),
                'extension' => $this->manifest->id(),
            ], fn ($v) => $v !== null && $v !== '')
        );
        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $merged, $cleanNote): void {
            $order->updateTrusted(['fulfillment_details' => $merged]);
            $this->addPrivateNote((int) $order->id, $cleanNote);
        });
    }

    /**
     * Execute an idempotent gateway refund on a paid/partially-refunded order.
     */
    public function refundViaGateway(int $orderId, float $amount, string $comment = ''): void
    {
        $this->assertCanWrite();
        // Sends real money back through the gateway, so it needs its own reviewed capability, not just orders.write.
        if (! $this->manifest->can(\App\Domain\Plugin\Capabilities::ORDERS_REFUND)) {
            throw new \InvalidArgumentException('Gateway refunds need the '.\App\Domain\Plugin\Capabilities::ORDERS_REFUND.' capability (certified apps only).');
        }
        $order = $this->findOrder($orderId);
        app(\App\Domain\Order\Services\PaymentRefundService::class)->refundAmount(
            $order,
            max(0.0, round($amount, 2)),
            Str::limit(trim(strip_tags($comment)), 240, ''),
        );
    }

    /**
     * Allowlisted payment snapshot for account / instalment UIs (not full orders.read).
     *
     * @return array{
     *   id: int,
     *   number: string,
     *   email: string,
     *   customer_id: ?int,
     *   status: string,
     *   payment_status: string,
     *   grand_total: float,
     *   amount_paid: float,
     *   amount_due: float,
     *   payment_details: array<string, mixed>
     * }|null
     */
    public function paymentSnapshot(int $orderId): ?array
    {
        $this->assertCanWrite();
        $order = Order::query()->find($orderId);
        if (! $order) {
            return null;
        }

        return $this->serializePayment($order);
    }

    /**
     * Open (unpaid / partial) orders for a customer — account “pay next” lists.
     *
     * @return list<array{
     *   id: int,
     *   number: string,
     *   email: string,
     *   customer_id: ?int,
     *   status: string,
     *   payment_status: string,
     *   grand_total: float,
     *   amount_paid: float,
     *   amount_due: float,
     *   payment_details: array<string, mixed>
     * }>
     */
    public function listOpenForCustomer(int $customerId, int $limit = 20): array
    {
        $this->assertCanWrite();
        $limit = max(1, min(50, $limit));

        return Order::query()
            ->where('customer_id', $customerId)
            ->whereIn('payment_status', ['pending', 'partial'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Order $order) => $this->serializePayment($order))
            ->all();
    }

    /**
     * Enabled staff for assignment pickers (id, name, email only).
     *
     * @return list<array{id: int, name: string, email: string}>
     */
    public function listStaff(): array
    {
        $this->assertCanWrite();

        return Admin::query()
            ->where('is_enabled', true)
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'email'])
            ->map(static fn (Admin $admin) => [
                'id' => (int) $admin->id,
                'name' => (string) $admin->name,
                'email' => (string) $admin->email,
            ])
            ->all();
    }

    /**
     * @return array{
     *   id: int,
     *   number: string,
     *   email: string,
     *   customer_id: ?int,
     *   status: string,
     *   payment_status: string,
     *   grand_total: float,
     *   amount_paid: float,
     *   amount_due: float,
     *   payment_details: array<string, mixed>
     * }
     */
    protected function serializePayment(Order $order): array
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];

        return [
            'id' => (int) $order->id,
            'number' => (string) $order->number,
            'email' => (string) $order->email,
            'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
            'status' => (string) $order->status,
            'payment_status' => (string) $order->payment_status,
            'grand_total' => round((float) $order->grand_total, 2),
            'amount_paid' => round((float) ($order->amount_paid ?? 0), 2),
            'amount_due' => round((float) ($order->amount_due ?? $order->grand_total), 2),
            'payment_details' => $details,
        ];
    }

    /**
     * Create a shipment for an order (needs orders.write). Lines default to everything not yet shipped;
     * a qty above what is left is refused. The shipment events (action.shipment.created and, once it is
     * shipped or delivered, action.shipment.dispatched / delivered) fire as for an admin shipment.
     *
     * @param  array{items?: list<array{order_item_id: int, qty: int}>, carrier?: string, tracking_number?: string, tracking_url?: string, status?: string, shipping_cost?: float, notes?: string}  $input
     */
    public function createShipment(int $orderId, array $input = []): int
    {
        $this->assertCanWrite();
        $order = $this->findOrder($orderId);
        $order->loadMissing('items');
        $remaining = $this->unshippedQuantities($order);

        $lines = [];
        $requested = isset($input['items']) && is_array($input['items']) ? $input['items'] : null;
        if ($requested === null) {
            foreach ($remaining as $itemId => $qty) {
                if ($qty > 0) {
                    $lines[$itemId] = $qty;
                }
            }
        } else {
            foreach ($requested as $row) {
                $itemId = (int) ($row['order_item_id'] ?? 0);
                $qty = (int) ($row['qty'] ?? 0);
                if (! array_key_exists($itemId, $remaining)) {
                    throw ValidationException::withMessages(['items' => 'Order item '.$itemId.' is not part of order '.$orderId.'.']);
                }
                if ($qty < 1 || $qty + ($lines[$itemId] ?? 0) > $remaining[$itemId]) {
                    throw ValidationException::withMessages(['items' => 'Only '.$remaining[$itemId].' of order item '.$itemId.' are left to ship.']);
                }
                $lines[$itemId] = ($lines[$itemId] ?? 0) + $qty;
            }
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Nothing is left to ship on order '.$orderId.'.']);
        }

        $status = (string) ($input['status'] ?? \App\Domain\Shipping\Models\Shipment::STATUS_PROCESSING);
        if (! in_array($status, [\App\Domain\Shipping\Models\Shipment::STATUS_PROCESSING, \App\Domain\Shipping\Models\Shipment::STATUS_READY_TO_SHIP, \App\Domain\Shipping\Models\Shipment::STATUS_SHIPPED], true)) {
            throw ValidationException::withMessages(['status' => 'A new shipment starts as processing, ready_to_ship or shipped.']);
        }

        return (int) \Illuminate\Support\Facades\DB::transaction(function () use ($order, $input, $lines, $status): int {
            $shipment = \App\Domain\Shipping\Models\Shipment::query()->create(array_merge($this->shipmentFields($input), [
                'order_id' => $order->id,
                'status' => $status,
                'shipping_method_id' => $order->shipping_method_id,
                'shipping_address' => is_array($order->shipping_address) ? $order->shipping_address : null,
                'shipped_at' => $status === \App\Domain\Shipping\Models\Shipment::STATUS_SHIPPED ? now() : null,
            ]));
            foreach ($lines as $itemId => $qty) {
                $shipment->items()->create(['order_item_id' => $itemId, 'qty' => $qty]);
            }

            return $shipment->id;
        });
    }

    /**
     * Update tracking details or move a shipment on (processing → ready_to_ship → shipped → delivered, or cancelled).
     *
     * @param  array{carrier?: string, tracking_number?: string, tracking_url?: string, status?: string, shipping_cost?: float, notes?: string}  $input
     */
    public function updateShipment(int $shipmentId, array $input): void
    {
        $this->assertCanWrite();
        $shipment = $this->findShipment($shipmentId);
        $fields = $this->shipmentFields($input);
        if (isset($input['status']) && (string) $input['status'] !== $shipment->status) {
            $to = (string) $input['status'];
            if (! $shipment->canTransitionTo($to)) {
                throw ValidationException::withMessages(['status' => 'A '.$shipment->status.' shipment cannot become '.$to.'.']);
            }
            $fields['status'] = $to;
            if ($to === \App\Domain\Shipping\Models\Shipment::STATUS_SHIPPED && ! $shipment->shipped_at) {
                $fields['shipped_at'] = now();
            }
            if ($to === \App\Domain\Shipping\Models\Shipment::STATUS_DELIVERED) {
                $fields['delivered_at'] = now();
            }
        }
        if ($fields !== []) {
            $shipment->forceFill($fields)->save();
        }
    }

    /**
     * @return list<array{id: int, status: string, carrier: ?string, tracking_number: ?string, tracking_url: ?string, shipped_at: ?string, delivered_at: ?string, items: list<array{order_item_id: int, qty: int}>}>
     */
    public function listShipments(int $orderId): array
    {
        if (! $this->manifest->can(Capabilities::ORDERS_READ) && ! $this->manifest->can(Capabilities::ORDERS_WRITE)) {
            throw new InvalidArgumentException('This app did not declare orders.read.');
        }
        $order = $this->findOrder($orderId);

        return \App\Domain\Shipping\Models\Shipment::query()->with('items')->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn ($s) => [
                'id' => (int) $s->id,
                'status' => (string) $s->status,
                'carrier' => $s->carrier,
                'tracking_number' => $s->tracking_number,
                'tracking_url' => $s->tracking_url,
                'shipped_at' => $s->shipped_at?->toIso8601String(),
                'delivered_at' => $s->delivered_at?->toIso8601String(),
                'items' => $s->items->map(fn ($i) => ['order_item_id' => (int) $i->order_item_id, 'qty' => (int) $i->qty])->values()->all(),
            ])->values()->all();
    }

    /**
     * @return array<int, int> order item id => qty not yet in an active shipment
     */
    protected function unshippedQuantities(Order $order): array
    {
        $shipped = \App\Domain\Shipping\Models\ShipmentItem::query()
            ->whereIn('shipment_id', \App\Domain\Shipping\Models\Shipment::query()->where('order_id', $order->id)->where('status', '!=', \App\Domain\Shipping\Models\Shipment::STATUS_CANCELLED)->select('id'))
            ->selectRaw('order_item_id, SUM(qty) as qty')->groupBy('order_item_id')->pluck('qty', 'order_item_id');
        $out = [];
        foreach ($order->items as $item) {
            $out[(int) $item->id] = max(0, (int) $item->qty - (int) ($shipped[$item->id] ?? 0));
        }

        return $out;
    }

    protected function findShipment(int $shipmentId): \App\Domain\Shipping\Models\Shipment
    {
        $shipment = \App\Domain\Shipping\Models\Shipment::query()->find($shipmentId);
        // Through the order, so a shipment of another store is not found.
        if (! $shipment || ! Order::query()->whereKey($shipment->order_id)->exists()) {
            throw ValidationException::withMessages(['id' => 'Shipment '.$shipmentId.' was not found.']);
        }

        return $shipment;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function shipmentFields(array $input): array
    {
        $out = [];
        foreach (['carrier' => 64, 'tracking_number' => 128, 'notes' => 2000] as $key => $max) {
            if (array_key_exists($key, $input)) {
                $value = trim(strip_tags((string) $input[$key]));
                $out[$key] = $value === '' ? null : mb_substr($value, 0, $max);
            }
        }
        if (array_key_exists('tracking_url', $input)) {
            $url = trim((string) $input['tracking_url']);
            if ($url !== '' && (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url))) {
                throw ValidationException::withMessages(['tracking_url' => 'The tracking URL must be an http(s) address.']);
            }
            $out['tracking_url'] = $url === '' ? null : mb_substr($url, 0, 500);
        }
        if (array_key_exists('shipping_cost', $input)) {
            $out['shipping_cost'] = max(0.0, round((float) $input['shipping_cost'], 2));
        }

        return $out;
    }

    /**
     * Move the date of an order (requires orders.date). History and comments move by the same time.
     *
     * @param  string  $date  Y-m-d H:i[:s] in the time zone of the server, not in the future
     * @return string the former date
     */
    public function setPlacedAt(int $orderId, string $date): string
    {
        $this->assertCap(Capabilities::ORDERS_DATE);
        $order = $this->findOrder($orderId);
        try {
            $to = \Illuminate\Support\Carbon::createFromFormat(strlen(trim($date)) > 16 ? 'Y-m-d H:i:s' : 'Y-m-d H:i', trim($date));
        } catch (\Throwable) {
            $to = null;
        }
        if (! $to) {
            throw ValidationException::withMessages(['date' => 'Give the date as 2027-01-31 14:30.']);
        }
        if (strlen(trim($date)) <= 16) {
            $to->second(0);
        }
        $before = app(\App\Domain\Order\Services\OrderRemovalService::class)->moveDate($order, $to);
        wento_action('order.save', 'after', ['id' => (int) $order->id, 'order_id' => (int) $order->id, 'number' => (string) $order->number, 'status' => (string) $order->status, 'payment_status' => (string) $order->payment_status]);

        return $before;
    }

    /** Why an order cannot be deleted, or null (requires orders.delete). */
    public function deleteRefusal(int $orderId): ?string
    {
        $this->assertCap(Capabilities::ORDERS_DELETE);

        return app(\App\Domain\Order\Services\OrderRemovalService::class)->refusal($this->findOrder($orderId));
    }

    /**
     * Delete an order for good (requires orders.delete). The answer holds an encrypted copy for restoreDeleted().
     *
     * Money is never moved: refund first when a payment was taken.
     *
     * @return array{id: int, number: string, email: string, total: float, restocked: bool, archive: string}
     */
    public function delete(int $orderId, bool $restock = false): array
    {
        $this->assertCap(Capabilities::ORDERS_DELETE);
        $order = $this->findOrder($orderId);
        $payload = ['id' => (int) $order->id, 'order_id' => (int) $order->id, 'number' => (string) $order->number, 'extension' => $this->manifest->id()];
        $before = wento_action('order.delete', 'before', $payload);
        if (! empty($before['abort']) && is_string($before['abort'])) {
            throw ValidationException::withMessages(['id' => $before['abort']]);
        }
        $done = app(\App\Domain\Order\Services\OrderRemovalService::class)->delete($order, $restock);
        wento_action('order.delete', 'after', $payload + ['restocked' => $done['restocked']]);

        return $done;
    }

    /** Put an order back that delete() removed (requires orders.delete). Returns its id. */
    public function restoreDeleted(string $archive): int
    {
        $this->assertCap(Capabilities::ORDERS_DELETE);
        $id = app(\App\Domain\Order\Services\OrderRemovalService::class)->restore($archive);
        wento_action('order.restore', 'after', ['id' => $id, 'order_id' => $id, 'extension' => $this->manifest->id()]);

        return $id;
    }

    protected function assertCap(string $capability): void
    {
        if (! $this->manifest->can($capability)) {
            throw new InvalidArgumentException('This app did not declare '.$capability.'.');
        }
    }

    protected function findOrder(int $orderId): Order
    {
        $order = Order::query()->find($orderId);
        if (! $order) {
            throw ValidationException::withMessages(['id' => 'Order '.$orderId.' was not found.']);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    protected function sanitizeDetails(array $details): array
    {
        $clean = [];
        foreach ($this->detailKeys as $key) {
            if (! array_key_exists($key, $details)) {
                continue;
            }
            $value = $details[$key];
            if ($key === 'schedule' && is_array($value)) {
                $clean[$key] = $this->sanitizeSchedule($value);
            } elseif ($key === 'notes' && is_string($value)) {
                $clean[$key] = Str::limit(trim(strip_tags($value)), 500, '');
            } elseif ($key === 'plan_code' && is_string($value)) {
                $code = preg_replace('/[^a-z0-9_-]/', '', strtolower($value)) ?? '';
                if ($code !== '') {
                    $clean[$key] = substr($code, 0, 48);
                }
            } elseif ($key === 'next_due_at' && is_string($value)) {
                $clean[$key] = Str::limit(trim(strip_tags($value)), 40, '');
            }
        }

        return $clean;
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array{due_at: string, amount: float, status: string}>
     */
    protected function sanitizeSchedule(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || count($out) >= 36) {
                break;
            }
            $dueAt = isset($row['due_at']) && is_string($row['due_at'])
                ? Str::limit(trim(strip_tags($row['due_at'])), 40, '')
                : '';
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $status = strtolower((string) ($row['status'] ?? 'pending'));
            if (! in_array($status, ['pending', 'paid', 'overdue', 'cancelled'], true)) {
                $status = 'pending';
            }
            if ($dueAt === '' || $amount < 0) {
                continue;
            }
            $out[] = [
                'due_at' => $dueAt,
                'amount' => $amount,
                'status' => $status,
            ];
        }

        return $out;
    }

    /**
     * Split selected item quantities from an order into a new child order (Backorder / Order Split).
     *
     * Tax moves with the items in proportion to the quantity moved. Money already paid stays on the parent up to its
     * new total; anything paid beyond that is carried to the child, so splitting a paid order never asks for payment twice.
     *
     * @param  array<int, int|float>  $itemQuantities  order_item_id => qty to move to child order
     */
    public function splitOrder(int $orderId, array $itemQuantities, string $reason = ''): int
    {
        $this->assertCanWrite();
        $parent = $this->findOrder($orderId);
        $parent->loadMissing('items');

        $moves = [];
        foreach ($parent->items as $item) {
            $moveQty = round((float) ($itemQuantities[$item->id] ?? 0), 4);
            if ($moveQty > 0 && $moveQty <= (float) $item->qty + 0.00001) {
                $moves[$item->id] = min($moveQty, (float) $item->qty);
            }
        }
        if ($moves === []) {
            throw ValidationException::withMessages(['items' => 'Select at least one valid item quantity to split.']);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($parent, $moves, $reason): int {
            // Columns only: toArray() would also carry the loaded items relation into the insert.
            $childAttrs = $parent->withoutRelations()->replicate(['id', 'number', 'created_at', 'updated_at'])->attributesToArray();
            $childAttrs['number'] = app(OrderNumberService::class)->next();
            $childAttrs['subtotal'] = 0;
            $childAttrs['discount_total'] = 0;
            $childAttrs['tax_total'] = 0;
            $childAttrs['shipping_total'] = 0;
            $childAttrs['grand_total'] = 0;
            $childAttrs['amount_paid'] = 0;
            $childAttrs['amount_due'] = 0;
            $childAttrs['payment_status'] = 'pending';
            $child = Order::createTrusted($childAttrs);

            $childSub = 0.0;
            $childTax = 0.0;
            $movedTax = 0.0;
            foreach ($parent->items as $item) {
                $moveQty = $moves[$item->id] ?? 0;
                if ($moveQty <= 0) {
                    continue;
                }
                $itemQty = max(0.0001, (float) $item->qty);
                $ratio = min(1.0, $moveQty / $itemQty);
                $unit = round((float) $item->unit_price, 2);
                $lineTotal = round($unit * $moveQty, 2);
                $lineTax = round((float) $item->tax_amount * $ratio, 2);
                $childSub = round($childSub + $lineTotal, 2);
                $childTax = round($childTax + $lineTax, 2);
                $movedTax = round($movedTax + $lineTax, 2);

                $copy = $item->replicate(['id', 'order_id', 'created_at', 'updated_at'])->toArray();
                OrderItem::create(array_merge($copy, [
                    'order_id' => $child->id,
                    'qty' => $moveQty,
                    'unit_price' => $unit,
                    'tax_amount' => $lineTax,
                    'total' => $lineTotal,
                ]));

                $remain = round($itemQty - $moveQty, 4);
                if ($remain <= 0) {
                    $item->delete();
                } else {
                    $item->update([
                        'qty' => $remain,
                        'tax_amount' => round((float) $item->tax_amount - $lineTax, 2),
                        'total' => round($unit * $remain, 2),
                    ]);
                }
            }

            $paid = round((float) ($parent->amount_paid ?? 0), 2);
            $parent->load('items');
            $parentSub = round((float) $parent->items->sum('total'), 2);
            $parentTax = round(max(0, (float) $parent->tax_total - $movedTax), 2);
            $parentGrand = round(max(0, $parentSub - (float) $parent->discount_total + $parentTax + (float) $parent->shipping_total), 2);
            $parentPaid = round(min($paid, $parentGrand), 2);
            $parent->updateTrusted([
                'subtotal' => $parentSub,
                'tax_total' => $parentTax,
                'grand_total' => $parentGrand,
                'amount_paid' => $parentPaid,
                'amount_due' => round(max(0, $parentGrand - $parentPaid), 2),
            ]);

            $childGrand = round($childSub + $childTax, 2);
            $childPaid = round(min($childGrand, max(0, $paid - $parentPaid)), 2);
            $childDue = round(max(0, $childGrand - $childPaid), 2);
            $child->updateTrusted([
                'subtotal' => $childSub,
                'tax_total' => $childTax,
                'grand_total' => $childGrand,
                'amount_paid' => $childPaid,
                'amount_due' => $childDue,
                'payment_status' => $childDue <= 0 ? (string) $parent->payment_status : ($childPaid > 0 ? 'partial' : 'pending'),
            ]);

            $this->addPrivateNote((int) $child->id, Str::limit(trim(strip_tags($reason)) ?: 'Split from order #'.$parent->number, 500, ''));

            wento_action('order.create', 'after', ['id' => $child->id, 'number' => $child->number]);

            return (int) $child->id;
        });
    }

    /**
     * Paginated connector-safe order list (requires orders.read).
     *
     * @return list<array<string, mixed>>
     */
    public function listOrdersPage(int $afterId = 0, int $limit = 100): array
    {
        $this->assertCanRead();
        $limit = max(1, min(200, $limit));
        $storeId = app(StoreContext::class)->id();

        return Order::query()
            ->with('items')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->when($afterId > 0, fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Order $order) => $this->mapSafeOrder($order))
            ->all();
    }

    /**
     * Fetch a single order with items in connector-safe format (requires orders.read).
     *
     * @return array<string, mixed>|null
     */
    public function findOrderWithItems(int $orderId): ?array
    {
        $this->assertCanRead();
        $storeId = app(StoreContext::class)->id();

        $order = Order::query()
            ->with('items')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->find($orderId);

        return $order ? $this->mapSafeOrder($order) : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapSafeOrder(Order $order): array
    {
        return [
            'id' => (int) $order->id,
            'number' => (string) $order->number,
            'email' => (string) $order->email,
            'status' => (string) $order->status,
            'channel' => (string) $order->channel,
            'customer_id' => $order->customer_id ? (int) $order->customer_id : null,
            'created_at' => $order->created_at?->toIso8601String(),
            'currency_code' => (string) $order->currency_code,
            'currency_rate' => (float) ($order->currency_rate ?: 1),
            'subtotal' => (float) $order->subtotal,
            'discount_total' => (float) $order->discount_total,
            'fee_total' => (float) $order->fee_total,
            'tax_total' => (float) $order->tax_total,
            'shipping_total' => (float) $order->shipping_total,
            'grand_total' => (float) $order->grand_total,
            'payment_status' => (string) $order->payment_status,
            'billing_address' => is_array($order->billing_address) ? $order->billing_address : [],
            'shipping_address' => is_array($order->shipping_address) ? $order->shipping_address : [],
            'items' => $order->items->map(fn (OrderItem $item) => [
                'id' => (int) $item->id,
                'product_id' => $item->product_id ? (int) $item->product_id : null,
                'combination_id' => $item->combination_id ? (int) $item->combination_id : null,
                'sku' => (string) $item->sku,
                'name' => (string) $item->name,
                'qty' => (float) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'tax_amount' => (float) ($item->tax_amount ?? 0),
                'total' => (float) $item->total,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $fallback
     * @return array<string, mixed>
     */
    protected function normalizeImportedAddress(mixed $raw, ?array $fallback = null): array
    {
        if (! is_array($raw) || $raw === []) {
            return $fallback ?? [];
        }

        return [
            'first_name' => trim((string) ($raw['first_name'] ?? $raw['firstName'] ?? '')),
            'last_name' => trim((string) ($raw['last_name'] ?? $raw['lastName'] ?? '')),
            'phone' => trim((string) ($raw['phone'] ?? '')),
            'line1' => trim((string) ($raw['line1'] ?? $raw['address1'] ?? '')),
            'line2' => trim((string) ($raw['line2'] ?? $raw['address2'] ?? '')) ?: null,
            'city' => trim((string) ($raw['city'] ?? '')),
            'state' => trim((string) ($raw['state'] ?? '')) ?: null,
            'postal_code' => trim((string) ($raw['postal_code'] ?? $raw['postalCode'] ?? $raw['postcode'] ?? '')) ?: null,
            'country_code' => strtoupper(trim((string) ($raw['country_code'] ?? $raw['countryCode'] ?? $raw['country'] ?? ''))),
        ];
    }

    protected function assertCanRead(): void
    {
        if (! $this->manifest->can(Capabilities::ORDERS_READ)) {
            throw new InvalidArgumentException('This app did not declare orders.read.');
        }
    }

    protected function assertCanWrite(): void
    {
        if (! $this->manifest->can(Capabilities::ORDERS_WRITE)) {
            throw new InvalidArgumentException('This app did not declare orders.write.');
        }
    }
}
