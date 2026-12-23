<?php

namespace App\Domain\Payment\Services;

/**
 * Internal marker: the provider confirmed the payment but the order could not be
 * created. PaymentCheckoutService returns it from inside its transaction so the
 * session's PaidUnfulfilled state is committed, then rethrows $cause.
 *
 * @internal
 */
final class PaidButUnfulfilled
{
    public function __construct(public readonly \Throwable $cause) {}
}
