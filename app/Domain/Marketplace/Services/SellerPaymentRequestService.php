<?php

namespace App\Domain\Marketplace\Services;

use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerEarning;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\SellerPaymentRequestSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * admin records external payout.
 */
class SellerPaymentRequestService
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_PAID = 'paid';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_CANCELED = 'canceled';

    /** Payout statuses whose order earnings are claimed by this channel (not withdrawable). */
    public const CLAIMING_STATUSES = [self::STATUS_REQUESTED, self::STATUS_PAID];

    public function request(Seller $seller, SellerOrder $order): SellerOrder
    {
        SellerPaymentRequestSchema::ensure();
        if ((int) $order->seller_id !== (int) $seller->id) {
            abort(404);
        }

        // Security: the seller row lock is shared with SellerPayoutService::request(), so a
        // withdrawal and a payment request (or two payment requests) can't both pass the
        // balance check in parallel.
        return DB::transaction(function () use ($seller, $order) {
            Seller::query()->whereKey($seller->id)->lockForUpdate()->firstOrFail();
            $order = SellerOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (in_array((string) $order->seller_payout_status, self::CLAIMING_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment has already been requested or paid for this order.',
                ]);
            }
            if ((string) $order->seller_payout_status === self::STATUS_REFUNDED
                || (string) $order->payment_status === 'refunded') {
                throw ValidationException::withMessages([
                    'payment' => 'Refunded orders cannot request payment.',
                ]);
            }
            // Security: only paid orders that are not cancelled/refunded can be paid out.
            if ((string) $order->payment_status !== 'paid'
                || ! in_array((string) $order->status, ['processing', 'completed', 'delivered', 'shipped'], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Order is not ready for a payment request.',
                ]);
            }

            // Earnings must have been released (past any hold) and not touched by a withdrawal.
            $earnings = SellerEarning::query()
                ->where('seller_id', $seller->id)
                ->where('seller_order_id', $order->id)
                ->lockForUpdate()
                ->get();
            $payable = $earnings->every(fn (SellerEarning $e) => $e->status === SellerEarning::STATUS_AVAILABLE
                    || $e->status === SellerEarning::STATUS_REFUNDED)
                && $earnings->every(fn (SellerEarning $e) => (float) $e->paid_net <= 0.0)
                && $earnings->contains(fn (SellerEarning $e) => $e->status === SellerEarning::STATUS_AVAILABLE && $e->remainingNet() > 0);
            if (! $payable) {
                throw ValidationException::withMessages([
                    'payment' => 'Earnings for this order are not available for payout yet, or were already paid out.',
                ]);
            }
            $amount = round((float) $earnings
                ->where('status', SellerEarning::STATUS_AVAILABLE)
                ->sum(fn (SellerEarning $e) => $e->remainingNet()), 2);

            // The same funds may not already be held by a pending withdrawal or another request.
            $available = app(SellerPayoutService::class)->availablePayoutAmount($seller);
            if ($amount > $available + 0.001) {
                throw ValidationException::withMessages([
                    'payment' => 'These earnings are already covered by a pending or paid payout.',
                ]);
            }

            $order->forceFill([
                'seller_payout_status' => self::STATUS_REQUESTED,
                'seller_payout_requested_at' => now(),
            ])->save();

            return $order->fresh();
        });
    }

    public function pay(SellerOrder $order, ?string $comment = null): SellerOrder
    {
        SellerPaymentRequestSchema::ensure();

        return DB::transaction(function () use ($order, $comment) {
            $order = SellerOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ((string) $order->seller_payout_status !== self::STATUS_REQUESTED) {
                throw ValidationException::withMessages([
                    'payment' => 'Only requested payment orders can be paid.',
                ]);
            }
            $order->forceFill([
                'seller_payout_status' => self::STATUS_PAID,
                'seller_payout_paid_at' => now(),
                'seller_payout_comment' => $comment !== null && trim($comment) !== '' ? trim($comment) : 'Paid Out of system',
            ])->save();

            return $order->fresh();
        });
    }
}
