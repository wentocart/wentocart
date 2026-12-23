<?php

namespace App\Domain\Auth;

use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Domain\Settings\CommunityFeatures;
use App\Domain\Settings\CustomerSettings;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The one password check every customer sign-in endpoint uses (session REST, token REST, GraphQL).
 *
 * Security: the token endpoints used to run their own copy and skipped the SMS second step,
 * the per-email limit across IPs, and (GraphQL) required email verification. All rules live here:
 * sign-in method toggles, extension login resolvers, per IP+account and per account limits,
 * password, enabled account, email verification, then which second step (TOTP/passkey or SMS)
 * the account still owes. The caller decides how to run that step; endpoints that cannot must
 * refuse the sign-in.
 */
final class CustomerPasswordLogin
{
    public const OK = 'ok';

    public const MFA = 'mfa';

    public const SMS = 'sms';

    /** Failures per IP + account in one minute. */
    public const IP_LIMIT = 5;

    /** Failures per account from all IPs in one minute. */
    public const ACCOUNT_LIMIT = 15;

    public const DECAY_SECONDS = 60;

    /**
     * @return array{stage: string, customer: Customer}
     *
     * @throws CustomerLoginFailed
     */
    public static function attempt(string $login, string $password, ?string $ip = null): array
    {
        $ip = (string) ($ip ?? request()->ip());
        $raw = trim($login);
        $hint = strtolower($raw);
        self::assertNotLimited($ip, $hint);

        CustomerAuthEvents::beforeLogin($raw);

        $email = ModuleBuses::resolveCustomerLogin($raw);
        $usedPhone = false;
        if ($email === null) {
            if (filter_var($raw, FILTER_VALIDATE_EMAIL)) {
                $email = $raw;
            } elseif (($canonical = CustomerSettings::canonicalPhone($raw)) && CustomerSettings::loginMobilePassword()) {
                $found = Customer::query()->inCurrentShop()->where('phone', $canonical)->first();
                if (! $found) {
                    self::fail($ip, $hint, 422, 'Invalid credentials.');
                }
                $email = (string) $found->email;
                $usedPhone = true;
            } else {
                self::fail($ip, $hint, 422, 'Invalid credentials.');
            }
        }

        if ($usedPhone && ! CustomerSettings::loginMobilePassword()) {
            throw new CustomerLoginFailed(403, 'Mobile and password sign-in is turned off.');
        }
        if (! $usedPhone && ! CustomerSettings::loginEmailPassword()) {
            throw new CustomerLoginFailed(403, 'Email and password sign-in is turned off.');
        }

        $account = strtolower($email);
        self::assertNotLimited($ip, $account);

        $customer = Customer::query()
            ->inCurrentShop()
            ->where('email', $email)
            ->first();
        // Customers imported from another shop sign in once with their old password (LegacyPasswords).
        if (! $customer || (! Hash::check($password, (string) $customer->password) && ! LegacyPasswords::upgrade($customer, $password))) {
            self::fail($ip, $account, 422, 'Invalid credentials.');
        }
        if (! $customer->is_enabled) {
            self::fail($ip, $account, 403, 'Account disabled.');
        }
        if (CustomerSettings::emailVerification() === 'required' && ! $customer->email_verified_at) {
            self::fail($ip, $account, 403, 'Please verify your email before signing in.');
        }

        self::clear($ip, $account);

        $stage = self::OK;
        if ($customer->totp_confirmed_at || $customer->hasPasskeys()) {
            $stage = self::MFA;
        } elseif (CommunityFeatures::smsOtp() && filled($customer->phone)) {
            $stage = self::SMS;
        }

        return ['stage' => $stage, 'customer' => $customer];
    }

    public static function ipKey(string $ip, string $account): string
    {
        return 'customer-login:'.$ip.'|'.$account;
    }

    public static function accountKey(string $account): string
    {
        return 'customer-login-email:'.$account;
    }

    private static function assertNotLimited(string $ip, string $account): void
    {
        if (RateLimiter::tooManyAttempts(self::ipKey($ip, $account), self::IP_LIMIT)
            || RateLimiter::tooManyAttempts(self::accountKey($account), self::ACCOUNT_LIMIT)) {
            throw new CustomerLoginFailed(429, 'Too many login attempts.');
        }
    }

    private static function fail(string $ip, string $account, int $status, string $message): never
    {
        RateLimiter::hit(self::ipKey($ip, $account), self::DECAY_SECONDS);
        RateLimiter::hit(self::accountKey($account), self::DECAY_SECONDS);

        throw new CustomerLoginFailed($status, $message);
    }

    private static function clear(string $ip, string $account): void
    {
        RateLimiter::clear(self::ipKey($ip, $account));
        RateLimiter::clear(self::accountKey($account));
    }
}
