<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Settings\ShopSetting;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * /.well-known/apple-developer-merchantid-domain-association
 *
 * Apple Pay checks this file before it shows on a domain. Payment providers give merchants the
 * file; they paste it on Admin → Payments and the shop serves it here (public, plain text).
 */
class ApplePayDomainController extends Controller
{
    public const SETTING = 'payments.apple_pay_domain_association';

    public function __invoke(): Response
    {
        $body = (string) ShopSetting::get(self::SETTING, '');
        if (trim($body) === '') {
            abort(404);
        }

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
