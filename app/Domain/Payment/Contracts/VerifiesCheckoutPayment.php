<?php

namespace App\Domain\Payment\Contracts;

use App\Domain\Checkout\CheckoutSnapshot;
use App\Domain\Payment\Models\PaymentCheckout;
use App\Domain\Payment\PaymentVerificationResult;

interface VerifiesCheckoutPayment
{
    /**
     * A verified result must carry the amount and currency the provider actually
     * charged (PaymentVerificationResult::paid(..., $amount, $currency)); core refuses
     * to fulfil when they differ from the checkout's capture amount and currency.
     */
    public function verifyCheckoutPayment(
        CheckoutSnapshot $snapshot,
        PaymentCheckout $session,
        array $paymentProof,
    ): PaymentVerificationResult;
}
