<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Services\CustomerEmailVerification;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Opens the link from the verification email, then sends the shopper to sign in (or their account). */
class EmailVerificationController extends Controller
{
    public function __invoke(Request $request, CustomerEmailVerification $verification, string $id, string $expires, string $signature): RedirectResponse
    {
        $customer = $verification->verifyLink((int) $id, (int) $expires, $signature);
        $signedIn = $request->user('customer');
        $target = $customer === null
            ? '/login?verified=invalid'
            : ($signedIn instanceof Customer && (int) $signedIn->id === (int) $customer->id ? '/account?verified=1' : '/login?verified=1');

        return redirect($target)->withHeaders([
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
        ]);
    }
}
