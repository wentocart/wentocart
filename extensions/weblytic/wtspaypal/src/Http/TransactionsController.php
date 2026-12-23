<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Plugin;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;

/**
 * PayPal order transactions list with filtering, sorting, and pagination.
 */
class TransactionsController extends ModuleController
{
    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    protected function page(array $document): array
    {
        $document['nav'] = Plugin::primaryNav('transactions');

        return parent::page($document);
    }

    public function index(ModuleRequest $request): array
    {
        $filters = $this->filtersFromRequest($request);
        $sort = $request->string('sort', 'id');
        $dir = strtolower($request->string('dir')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['id', 'number', 'email', 'total', 'payment_status', 'created_at'];
        if (! in_array($sort, $allowedSort, true)) {
            $sort = 'id';
        }
        $dbSort = $sort === 'total' ? 'grand_total' : $sort;

        $perPage = (int) $request->string('per_page', '25');
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 25;
        }
        $page = max(1, (int) $request->string('page', '1'));

        $query = Order::query()
            ->where('payment_details->gateway->driver', PaypalSettings::DRIVER);
        $this->applyFilters($query, $filters);

        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $orders = $query
            ->orderBy($dbSort, $dir)
            ->forPage($page, $perPage)
            ->get();

        $baseDriver = Order::query()
            ->where('payment_details->gateway->driver', PaypalSettings::DRIVER);
        $allTotal = (clone $baseDriver)->count();
        $paid = (clone $baseDriver)->where('payment_status', 'paid')->count();
        $pending = (clone $baseDriver)->whereIn('payment_status', ['pending', 'authorized', 'partial'])->count();
        $failed = (clone $baseDriver)->whereIn('payment_status', ['failed', 'cancelled', 'refunded'])->count();

        $rows = $orders->map(static function (Order $order): array {
            return [
                'id' => (string) $order->id,
                'number' => (string) $order->number,
                'email' => (string) $order->email,
                'total' => number_format((float) $order->grand_total, 2).' '.($order->currency_code ?: ''),
                'payment_status' => (string) $order->payment_status,
                'paypal_status' => (string) data_get($order->payment_details, 'gateway.trans_status', '—'),
                'paypal_order_id' => (string) data_get($order->payment_details, 'gateway.paypal_order_id', '—'),
                'capture_id' => (string) data_get($order->payment_details, 'gateway.capture_id', '—'),
                'payer_email' => (string) data_get($order->payment_details, 'gateway.payer_email', '—'),
                'created_at' => optional($order->created_at)?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?: '—',
                'edit' => false,
                'delete' => false,
            ];
        })->all();

        return $this->page([
            'title' => 'PayPal Transactions',
            'kpis' => [
                ['label' => 'Total', 'value' => (string) $allTotal, 'tone' => 'sky'],
                ['label' => 'Paid', 'value' => (string) $paid, 'tone' => 'emerald'],
                ['label' => 'Pending', 'value' => (string) $pending, 'tone' => 'amber'],
                ['label' => 'Failed / other', 'value' => (string) $failed, 'tone' => 'violet'],
            ],
            'list' => [
                'id_key' => 'id',
                'search' => false,
                'filters' => $filters,
                'per_page_options' => [10, 25, 50, 100],
                'per_page' => $perPage,
                'page' => $page,
                'last_page' => $lastPage,
                'total' => $total,
                'sort' => $sort,
                'dir' => $dir,
                'empty' => 'No PayPal transactions yet.',
                'columns' => [
                    [
                        'key' => 'number',
                        'label' => 'Order',
                        'sort' => true,
                        'filter' => ['type' => 'text', 'placeholder' => 'Order #'],
                    ],
                    [
                        'key' => 'email',
                        'label' => 'Customer',
                        'sort' => true,
                        'filter' => ['type' => 'text', 'placeholder' => 'Customer email'],
                    ],
                    [
                        'key' => 'total',
                        'label' => 'Amount',
                        'sort' => true,
                        'filter' => ['type' => 'range', 'min_param' => 'total_min', 'max_param' => 'total_max'],
                    ],
                    [
                        'key' => 'payment_status',
                        'label' => 'Payment',
                        'sort' => true,
                        'filter' => [
                            'type' => 'select',
                            'options' => [
                                ['value' => 'paid', 'label' => 'Paid'],
                                ['value' => 'pending', 'label' => 'Pending'],
                                ['value' => 'authorized', 'label' => 'Authorized'],
                                ['value' => 'partial', 'label' => 'Partial'],
                                ['value' => 'failed', 'label' => 'Failed'],
                                ['value' => 'cancelled', 'label' => 'Cancelled'],
                                ['value' => 'refunded', 'label' => 'Refunded'],
                            ],
                        ],
                    ],
                    [
                        'key' => 'paypal_status',
                        'label' => 'PayPal status',
                        'filter' => ['type' => 'text', 'placeholder' => 'PayPal status'],
                    ],
                    [
                        'key' => 'paypal_order_id',
                        'label' => 'PayPal order ID',
                        'filter' => ['type' => 'text', 'placeholder' => 'PayPal order ID'],
                    ],
                    [
                        'key' => 'capture_id',
                        'label' => 'Capture ID',
                        'filter' => ['type' => 'text', 'placeholder' => 'Capture ID'],
                    ],
                    [
                        'key' => 'payer_email',
                        'label' => 'PayPal payer',
                        'filter' => ['type' => 'text', 'placeholder' => 'Payer email'],
                    ],
                    [
                        'key' => 'created_at',
                        'label' => 'Date',
                        'sort' => true,
                        'filter' => ['type' => 'date', 'param' => 'created_at'],
                    ],
                ],
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function filtersFromRequest(ModuleRequest $request): array
    {
        $keys = [
            'number', 'email', 'total_min', 'total_max', 'payment_status',
            'paypal_status', 'paypal_order_id', 'capture_id', 'payer_email', 'created_at',
        ];
        $filters = [];
        foreach ($keys as $key) {
            $value = trim($request->string($key));
            if ($value !== '') {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }

    /**
     * @param  mixed  $query  Order query builder
     * @param  array<string, string>  $filters
     */
    protected function applyFilters(mixed $query, array $filters): void
    {
        if (($filters['number'] ?? '') !== '') {
            $query->where('number', 'like', $this->like($filters['number']));
        }
        if (($filters['email'] ?? '') !== '') {
            $query->where('email', 'like', $this->like($filters['email']));
        }
        if (($filters['total_min'] ?? '') !== '' && is_numeric($filters['total_min'])) {
            $query->where('grand_total', '>=', (float) $filters['total_min']);
        }
        if (($filters['total_max'] ?? '') !== '' && is_numeric($filters['total_max'])) {
            $query->where('grand_total', '<=', (float) $filters['total_max']);
        }
        if (($filters['payment_status'] ?? '') !== '') {
            $query->where('payment_status', $filters['payment_status']);
        }
        foreach ([
            'paypal_status' => 'trans_status',
            'paypal_order_id' => 'paypal_order_id',
            'capture_id' => 'capture_id',
            'payer_email' => 'payer_email',
        ] as $filter => $gatewayField) {
            if (($filters[$filter] ?? '') !== '') {
                $query->where(
                    'payment_details->gateway->'.$gatewayField,
                    'like',
                    $this->like($filters[$filter])
                );
            }
        }
        if (($filters['created_at'] ?? '') !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['created_at'])) {
            $query->whereDate('created_at', $filters['created_at']);
        }
    }

    protected function like(string $value): string
    {
        return '%'.str_replace(['%', '_'], ['\\%', '\\_'], $value).'%';
    }
}
