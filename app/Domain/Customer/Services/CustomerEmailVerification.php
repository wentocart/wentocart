<?php

namespace App\Domain\Customer\Services;

use App\Domain\Customer\Models\Customer;
use App\Domain\Settings\CustomerSettings;
use App\Domain\Settings\MailEvents;
use App\Domain\Settings\ShopMailer;
use App\Domain\Store\StorefrontRoot;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Email verification for storefront customers.
 *
 * The link is signed (HMAC with the app key) over the customer id, the current email and an expiry,
 * so it stops working once it expires or the email changes. Nothing is stored server-side.
 */
final class CustomerEmailVerification
{
    public const LINK_HOURS = 24;

    /** Resends allowed per email address per RESEND_DECAY_SECONDS. */
    public const RESEND_LIMIT = 3;

    public const RESEND_DECAY_SECONDS = 600;

    public function isVerified(Customer $customer): bool
    {
        return $customer->email_verified_at !== null;
    }

    public function url(Customer $customer): string
    {
        $expires = now()->addHours(self::LINK_HOURS)->getTimestamp();

        return StorefrontRoot::for($customer->store_id ? (int) $customer->store_id : null)
            .'/email/verify/'.$customer->id.'/'.$expires.'/'.$this->signature($customer, $expires);
    }

    /**
     * Send the verification email. Returns false when there is nothing to send
     * (already verified, guest record or no usable email).
     */
    public function send(Customer $customer): bool
    {
        $email = trim((string) $customer->email);
        if ($this->isVerified($customer) || ! empty($customer->is_guest) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        MailEvents::ensure($customer->store_id ? (int) $customer->store_id : null);
        $mailer = app(ShopMailer::class);
        $mailer->sendRecipient(
            MailEvents::CUSTOMER_VERIFY_EMAIL,
            'customer',
            array_merge($mailer->customerVars($customer), [
                'verify_url' => $this->url($customer),
                'verify_hours' => (string) self::LINK_HOURS,
            ]),
            $email,
        );

        return true;
    }

    /** Called after every registration: send the link when the shop requires verification. */
    public function sendAfterRegistration(Customer $customer): void
    {
        if (CustomerSettings::emailVerification() !== 'required') {
            return;
        }
        $this->send($customer);
    }

    /**
     * Storefront "resend" by email address. Silent for unknown or verified addresses so it cannot be used
     * to find out who has an account.
     */
    public function resendTo(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || CustomerSettings::emailVerification() === 'disabled') {
            return;
        }
        $key = 'customer-verify-resend:'.sha1($email);
        if (RateLimiter::tooManyAttempts($key, self::RESEND_LIMIT)) {
            return;
        }
        RateLimiter::hit($key, self::RESEND_DECAY_SECONDS);

        $customer = Customer::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($customer instanceof Customer) {
            $this->send($customer);
        }
    }

    /**
     * Check a link and mark the customer verified. Returns the customer, or null for a bad,
     * expired or foreign-shop link. Customer::query() is shop-scoped, so a link only works on its own shop.
     */
    public function verifyLink(int $customerId, int $expires, string $signature): ?Customer
    {
        if ($customerId < 1 || $expires < now()->getTimestamp() || ! preg_match('/^[a-f0-9]{64}$/', $signature)) {
            return null;
        }
        $customer = Customer::query()->find($customerId);
        if (! $customer instanceof Customer || ! empty($customer->is_guest)) {
            return null;
        }
        if (! hash_equals($this->signature($customer, $expires), $signature)) {
            return null;
        }
        $this->markVerified($customer, 'link');

        return $customer;
    }

    /** Mark the email verified (no-op if it already is) and fire action.customer.email.verified.after. */
    public function markVerified(Customer $customer, string $source): void
    {
        if ($this->isVerified($customer)) {
            return;
        }
        // email_verified_at is not mass-assignable; this is the one path that sets it after sign-up.
        $customer->forceFill(['email_verified_at' => now()])->save();
        wento_action('customer.email.verified', 'after', [
            'id' => (int) $customer->id,
            'email' => (string) $customer->email,
            'source' => $source,
        ]);
    }

    private function signature(Customer $customer, int $expires): string
    {
        $key = (string) config('app.key');
        $payload = 'customer-email-verify|'.$customer->id.'|'.strtolower(trim((string) $customer->email)).'|'.$expires;

        return hash_hmac('sha256', $payload, $key);
    }
}
