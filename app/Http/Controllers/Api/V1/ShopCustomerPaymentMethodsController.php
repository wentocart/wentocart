<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Payment\Models\SavedPaymentMethod;
use App\Domain\Payment\Support\SavedMethodView;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Account → Payment methods: the reusable cards / wallets payment extensions saved for
 * subscription renewals. A customer only ever sees and changes their own rows; nothing here
 * talks to a gateway (removing is a soft revoke, so renewals stop using it at once).
 */
class ShopCustomerPaymentMethodsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $customerId = (int) $request->user('customer')->id;

        return response()->json([
            'payment_methods' => SavedMethodView::present($customerId),
        ]);
    }

    public function makeDefault(Request $request, int $id): JsonResponse
    {
        $method = $this->owned($request, $id);
        if (! $method->isUsable()) {
            return response()->json([
                'message' => 'This payment method can no longer be charged. Remove it and pay with a new one at your next checkout.',
            ], 422);
        }
        SavedMethodView::makeDefault($method);

        return response()->json([
            'ok' => true,
            'payment_methods' => SavedMethodView::present((int) $method->customer_id),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $method = $this->owned($request, $id);
        $losing = SavedMethodView::subscriptionsLosingAutoRenew($method);
        if ($losing > 0 && ! $request->boolean('confirm')) {
            return response()->json([
                'needs_confirmation' => true,
                'subscriptions' => $losing,
                'message' => 'This is the only payment method for an active subscription. If you remove it, we will email you a payment link at each renewal instead.',
            ], 409);
        }
        SavedMethodView::remove($method);

        return response()->json([
            'ok' => true,
            'payment_methods' => SavedMethodView::present((int) $method->customer_id),
        ]);
    }

    private function owned(Request $request, int $id): SavedPaymentMethod
    {
        return SavedPaymentMethod::query()
            ->where('customer_id', (int) $request->user('customer')->id)
            ->whereNull('revoked_at')
            ->whereKey($id)
            ->firstOrFail();
    }
}
