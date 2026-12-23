<?php

namespace App\Domain\Checkout\Services;

use App\Domain\Checkout\CheckoutContext;
use App\Domain\Checkout\Models\Cart;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Services\NetTerms;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\Support\ExtensionRuntime;
use App\Domain\Plugin\Support\ModuleBuses;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The one answer to "which payment methods may this cart use" (second review R20).
 *
 * Listing (REST checkout options, Shop REST, GraphQL steps) and placing an order
 * (CheckoutService::place, used by every shopper channel) both go through here, so a
 * method hidden from the list can never be used by posting its id directly.
 *
 * A method is eligible when it is enabled, belongs to the shop or to a seller with
 * products in the cart, matches its rules (customer, group, country, currency,
 * language, shipping method, category), passes the B2B net-terms check, is not hidden
 * by a module payment filter and its extension (if any) is active.
 */
class PaymentMethodEligibility
{
    /**
     * @param  array<string, mixed>  $context  from CheckoutContext::fromCart() / contextForPayload()
     * @return Collection<int, PaymentMethod>
     */
    public function eligible(Cart $cart, ?Customer $customer, array $context): Collection
    {
        $cart->loadMissing('items.product');
        $sellerIds = $cart->items
            ->map(fn ($item) => (int) ($item->product?->seller_id ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $methods = PaymentMethod::query()
            ->where('is_enabled', true)
            ->where(function ($query) use ($sellerIds) {
                $query->whereNull('seller_id');
                if ($sellerIds !== []) {
                    $query->orWhereIn('seller_id', $sellerIds);
                }
            })
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->filter(fn (PaymentMethod $m) => $m->matchesContext($context))
            ->filter(fn (PaymentMethod $m) => ! NetTerms::isInvoice($m) || NetTerms::eligible($customer))
            ->values();

        $methods = ModuleBuses::applyPaymentFilters($methods, $context);

        return $methods
            ->filter(fn (PaymentMethod $m) => ExtensionRuntime::isActive(data_get($m->config, 'extension')))
            ->values();
    }

    /**
     * Throws a 422 validation error unless $methodId is eligible for this checkout.
     *
     * @param  array<string, mixed>  $context
     */
    public function assertEligible(int $methodId, Cart $cart, ?Customer $customer, array $context): PaymentMethod
    {
        $method = $methodId > 0
            ? $this->eligible($cart, $customer, $context)->first(fn (PaymentMethod $m) => (int) $m->id === $methodId)
            : null;

        if (! $method) {
            throw ValidationException::withMessages([
                'payment_method_id' => 'Payment method is unavailable.',
            ]);
        }

        return $method;
    }

    /**
     * Context for placing an order: the same keys the listing uses, read from the
     * checkout payload (addresses, shipping method, currency) instead of the request.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function contextForPayload(Cart $cart, ?Customer $customer, array $payload): array
    {
        // Only the addresses and shipping method the order is placed with: a loose
        // top-level country_code must not satisfy a country rule for another address.
        // Currency: the payload's currency_code (as CartShippingSplitter prices the
        // order), else the shop session currency.
        $input = array_intersect_key($payload, array_flip([
            'shipping_method_id', 'shipping_address', 'billing_address', 'currency_code',
        ]));

        return CheckoutContext::fromCart($cart, $customer, Request::create('/', 'POST', $input));
    }
}
