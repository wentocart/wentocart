<?php

namespace App\Domain\Marketplace\Payouts;

use App\Domain\Marketplace\Contracts\PayoutDriver;
use InvalidArgumentException;

class PayoutGatewayRegistry
{
    /** @var array<string, PayoutDriver> */
    protected array $drivers = [];

    public function __construct()
    {
        $this->register(new StripeConnectPayoutDriver);
        $this->register(new PayPalPayoutsDriver);
        $this->register(new RazorpayRoutePayoutDriver);
    }

    public function register(PayoutDriver $driver): void
    {
        $this->drivers[$driver->code()] = $driver;
    }

    public function get(string $code): PayoutDriver
    {
        if (! isset($this->drivers[$code])) {
            throw new InvalidArgumentException("Unknown payout gateway driver [{$code}].");
        }

        return $this->drivers[$code];
    }

    /** @return array<string, PayoutDriver> */
    public function all(): array
    {
        return $this->drivers;
    }
}
