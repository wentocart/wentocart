<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Customer\Models\Customer;
use App\Domain\Marketing\Models\NewsletterSubscriber;
use App\Domain\Marketing\Support\NewsletterUnsubscribe;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Shop newsletter / POST /api/v1/store/newsletters.
 */
class NewsletterController extends Controller
{
    public function subscribe(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'email' => ['nullable', 'email', 'max:190'],
                'customerEmail' => ['nullable', 'email', 'max:190'],
            ]);
        } catch (ValidationException $e) {
            $flat = collect($e->errors())->flatten()->implode(' ');

            return response()->json([
                'message' => $flat !== '' ? $flat : 'Validation failed.',
                'success' => false,
                'ok' => false,
            ], 400);
        }

        $email = strtolower(trim((string) ($data['customerEmail'] ?? $data['email'] ?? '')));
        if ($email === '') {
            return response()->json([
                'message' => 'The customer email field is required.',
                'success' => false,
                'ok' => false,
            ], 400);
        }

        // Security: same answer whether or not the address is already listed, so this
        // endpoint cannot be used to probe the subscriber list. An existing row (even one
        // that unsubscribed) is only switched back on for its signed-in owner.
        $owner = Auth::guard('customer')->user();
        if ($owner instanceof Customer && NewsletterUnsubscribe::normalize((string) $owner->email) === $email) {
            NewsletterSubscriber::query()->where('email', $email)->update(['is_subscribed' => true]);
        }
        if (! NewsletterSubscriber::query()->where('email', $email)->exists()) {
            NewsletterSubscriber::query()->create([
                'email' => $email,
                'ip' => mb_substr((string) $request->ip(), 0, 45),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
        }

        $customer = Auth::guard('customer')->user();
        if ($customer instanceof Customer) {
            $customer->newsletter = true;
            $customer->save();
        }

        return response()->json([
            'ok' => true,
            'success' => true,
            'message' => 'You are subscribed.',
        ]);
    }

    /**
     * DELETE /shop/newsletters or POST /shop/unsubscribe-newsletters
     *
     * Security: only the signed-in owner of the address, or a caller holding the
     * `token` from a newsletter email, can unsubscribe it. The answer is the same
     * whether or not the address was on the list.
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $customer = Auth::guard('customer')->user();
        $customer = $customer instanceof Customer ? $customer : null;
        $email = NewsletterUnsubscribe::normalize((string) (
            $request->input('customerEmail')
            ?? $request->input('email')
            ?? ''
        ));
        if ($email === '' && $customer) {
            $email = NewsletterUnsubscribe::normalize((string) $customer->email);
        }
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'message' => 'A valid email is required.',
                'success' => false,
                'ok' => false,
            ], 400);
        }

        $token = $request->input('token');
        if (! NewsletterUnsubscribe::authorized($email, is_string($token) ? $token : null, $customer)) {
            return response()->json([
                'message' => 'Sign in, or use the unsubscribe link from a newsletter email.',
                'success' => false,
                'ok' => false,
            ], 403);
        }

        NewsletterUnsubscribe::apply($email, $customer);

        return response()->json([
            'ok' => true,
            'success' => true,
            'message' => NewsletterUnsubscribe::MESSAGE,
        ]);
    }
}
