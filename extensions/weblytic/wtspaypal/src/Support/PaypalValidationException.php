<?php

namespace Modules\Weblytic\Wtspaypal\Support;

final class PaypalValidationException extends \RuntimeException
{
    /** @param  array<string, string>  $errors */
    public function __construct(public array $errors)
    {
        parent::__construct('PayPal settings validation failed.');
    }
}
