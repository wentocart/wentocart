<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Message safe to show a shopper for an exception caught in a storefront API.
 *
 * Validation errors and deliberate 4xx aborts (abort(422, '...')) carry text written
 * for shoppers and are returned as is. Anything else (database, driver or code errors)
 * can reveal hosts, SQL or paths: it is reported to the log and replaced by $fallback.
 */
final class ShopperError
{
    public static function message(\Throwable $e, string $fallback): string
    {
        if ($e instanceof ValidationException) {
            return $e->getMessage();
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 && $e->getMessage() !== '') {
            return $e->getMessage();
        }

        report($e);

        return $fallback;
    }
}
