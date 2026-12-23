<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Auth\Services\CustomerImpersonationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Opens the single-use "Login as customer" link from the admin on the storefront's own session.
 */
class ImpersonationHandoffController extends Controller
{
    public function __invoke(Request $request, string $token, CustomerImpersonationService $impersonation): RedirectResponse
    {
        $impersonation->redeem($token, $request);

        return redirect('/')->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }
}