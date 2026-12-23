<?php

namespace App\Domain\Shipping;

use App\Domain\Shipping\Models\Shipment;
use App\Support\Hooks\HookManager;

/** action.shipment.created / .dispatched / .delivered for extensions (tracking sync, customer notices). */
class ShipmentObserver
{
    public function created(Shipment $shipment): void
    {
        HookManager::fire('action.shipment.created', $this->payload($shipment));
        $this->statusHooks($shipment, true);
    }

    public function updated(Shipment $shipment): void
    {
        $this->statusHooks($shipment, false);
    }

    protected function statusHooks(Shipment $shipment, bool $new): void
    {
        if (! $new && ! $shipment->wasChanged('status')) {
            return;
        }
        $hook = match ((string) $shipment->status) {
            Shipment::STATUS_SHIPPED => 'action.shipment.dispatched',
            Shipment::STATUS_DELIVERED => 'action.shipment.delivered',
            default => null,
        };
        if ($hook !== null) {
            HookManager::fire($hook, $this->payload($shipment));
        }
    }

    /** @return array<string, mixed> */
    protected function payload(Shipment $shipment): array
    {
        return [
            'id' => (int) $shipment->id,
            'order_id' => $shipment->order_id ? (int) $shipment->order_id : null,
            'seller_order_id' => $shipment->seller_order_id ? (int) $shipment->seller_order_id : null,
            'status' => (string) $shipment->status,
            'carrier' => (string) ($shipment->carrier ?? ''),
            'tracking_number' => (string) ($shipment->tracking_number ?? ''),
            'tracking_url' => (string) ($shipment->tracking_url ?? ''),
        ];
    }
}
