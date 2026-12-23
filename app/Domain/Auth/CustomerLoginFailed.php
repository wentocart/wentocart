<?php

namespace App\Domain\Auth;

use RuntimeException;

/** A refused customer password sign-in. The message is safe to show to the shopper. */
final class CustomerLoginFailed extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
