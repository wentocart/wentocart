<?php

namespace App\Domain\Auth;

use App\Domain\Auth\Models\CustomerSocialIdentity;
use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Domain\Settings\CustomerSettings;
use App\Domain\Store\StoreContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Core social authentication service exposed to capability-gated extensions.
 * Keeps Customer, Auth, StoreContext, and persistence strictly inside core.
 */
final class SocialCustomerAuthenticator
{
    /**
     * @param  array<string, mixed>  $profile
     * @return array{status: 'authenticated'|'mfa_required'|'pending'|'disabled', redirect: string}
     */
    public function authenticate(array $profile): array
    {
        $clean = $this->validate($profile);
        $home = $this->customerHomeId();

        $customer = DB::transaction(fn (): Customer => $this->resolveCustomer($home, $clean));

        if (! $customer->is_enabled) {
            if ($customer->wasRecentlyCreated) {
                return [
                    'status' => 'pending',
                    'redirect' => '/register/pending',
                ];
            }

            return [
                'status' => 'disabled',
                'redirect' => '/login?social=disabled',
            ];
        }

        $request = request();

        if ($customer->totp_confirmed_at || $customer->hasPasskeys()) {
            if ($request->hasSession()) {
                $request->session()->regenerate();
                $request->session()->put('customer.mfa_pending_id', $customer->id);
                $request->session()->put('customer.mfa_remember', $clean['remember']);
            }
            $passkey = $customer->hasPasskeys() ? '&passkey=1' : '';

            return [
                'status' => 'mfa_required',
                'redirect' => '/login?social=mfa'.$passkey,
            ];
        }

        \App\Domain\Auth\CustomerAuthEvents::via((string) $clean['provider']);
        Auth::guard('customer')->login($customer, $clean['remember']);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }


        return [
            'status' => 'authenticated',
            'redirect' => '/account',
        ];
    }

    /**
     * Sign in an existing customer for the current shop (used by magic-link & staff impersonation APIs).
     *
     * @return array{status: 'authenticated'|'mfa_required'|'disabled', redirect: string}
     */
    public function loginExistingCustomer(int $customerId, bool $remember = false, string $provider = 'magic', bool $bypassMfa = false): array
    {
        $customer = Customer::query()->inCurrentShop()->find($customerId);
        if (! $customer || ! $customer->is_enabled) {
            return [
                'status' => 'disabled',
                'redirect' => '/login?social=disabled',
            ];
        }

        $request = request();
        if (! $bypassMfa && ($customer->totp_confirmed_at || $customer->hasPasskeys())) {
            if ($request->hasSession()) {
                $request->session()->regenerate();
                $request->session()->put('customer.mfa_pending_id', $customer->id);
                $request->session()->put('customer.mfa_remember', $remember);
            }
            $passkey = $customer->hasPasskeys() ? '&passkey=1' : '';

            return [
                'status' => 'mfa_required',
                'redirect' => '/login?social=mfa'.$passkey,
            ];
        }

        \App\Domain\Auth\CustomerAuthEvents::via((string) $provider);
        Auth::guard('customer')->login($customer, $remember);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }


        return [
            'status' => 'authenticated',
            'redirect' => '/account',
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array{provider: string, provider_id: string, email: string, first_name: string, last_name: string, remember: bool}
     */
    protected function validate(array $profile): array
    {
        $provider = strtolower(trim((string) ($profile['provider'] ?? '')));
        if ($provider === '' || ! preg_match('/^[a-z0-9_-]{1,40}$/', $provider)) {
            throw new InvalidArgumentException('Social provider must be a 1-40 character slug.');
        }

        $providerId = trim((string) ($profile['provider_id'] ?? ''));
        if ($providerId === '' || mb_strlen($providerId) > 191) {
            throw new InvalidArgumentException('Social provider_id is required (1-191 chars).');
        }

        if (array_key_exists('email_verified', $profile) && $profile['email_verified'] === false) {
            throw new InvalidArgumentException('Social login requires a verified email address.');
        }

        $email = strtolower(trim((string) ($profile['email'] ?? '')));
        if ($email === '' || mb_strlen($email) > 190 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid email address is required for social login.');
        }

        return [
            'provider' => $provider,
            'provider_id' => $providerId,
            'email' => $email,
            'first_name' => mb_substr(trim((string) ($profile['first_name'] ?? '')), 0, 100),
            'last_name' => mb_substr(trim((string) ($profile['last_name'] ?? '')), 0, 100),
            'remember' => array_key_exists('remember', $profile) ? (bool) $profile['remember'] : true,
            // Only an explicit true counts. A provider that says nothing has not verified the address.
            'email_verified' => ($profile['email_verified'] ?? null) === true,
        ];
    }

    protected function customerHomeId(): int
    {
        $context = app(StoreContext::class);

        return $context->customerHomeId() ?: $context->requireId();
    }

    /**
     * @param  array{provider: string, provider_id: string, email: string, first_name: string, last_name: string, remember: bool}  $profile
     */
    protected function resolveCustomer(int $home, array $profile): Customer
    {
        $provider = $profile['provider'];
        $providerId = $profile['provider_id'];

        $identity = CustomerSocialIdentity::query()
            ->where('store_id', $home)
            ->where('provider', $provider)
            ->where('provider_id', $providerId)
            ->first();

        if ($identity) {
            $linked = Customer::query()->inCurrentShop()->find($identity->customer_id);
            if ($linked) {
                return $linked;
            }
            $identity->delete();
        }

        if (in_array($provider, SocialLogin::PROVIDERS, true)) {
            $column = SocialLogin::idColumn($provider);
            $legacyLinked = Customer::query()
                ->inCurrentShop()
                ->where($column, $providerId)
                ->first();
            if ($legacyLinked) {
                $this->linkIdentity($home, (int) $legacyLinked->id, $provider, $providerId);

                return $legacyLinked;
            }
        }

        $existing = Customer::query()
            ->inCurrentShop()
            ->where('email', $profile['email'])
            ->first();

        if ($existing) {
            // Linking by email hands over the account, so it needs the provider to vouch for the address.
            // Otherwise anyone who registers the victim's email at a lax provider could sign in as them.
            if (! $profile['email_verified']) {
                throw new InvalidArgumentException('An account with this email already exists. Sign in with your password, then connect this provider.');
            }
            $updates = [
                'email_verified_at' => $existing->email_verified_at ?: now(),
            ];
            if (in_array($provider, SocialLogin::PROVIDERS, true)) {
                $updates[SocialLogin::idColumn($provider)] = $providerId;
            }
            $existing->forceFill($updates)->save();
            $this->linkIdentity($home, (int) $existing->id, $provider, $providerId);

            return $existing;
        }

        $group = CustomerSettings::resolveDefaultGroup();
        $full = trim($profile['first_name'].' '.$profile['last_name']);

        $attrs = [
            'name' => $full !== '' ? $full : $profile['email'],
            'first_name' => $profile['first_name'],
            'last_name' => $profile['last_name'],
            'email' => $profile['email'],
            'password' => Str::password(40),
            'store_id' => $home,
            'is_enabled' => CustomerSettings::accountActivation() === 'automatic',
            'email_verified_at' => $profile['email_verified'] ? now() : null,
            'newsletter' => false,
            'customer_group' => $group?->code,
            'customer_group_id' => $group?->id,
        ];
        if (in_array($provider, SocialLogin::PROVIDERS, true)) {
            $attrs[SocialLogin::idColumn($provider)] = $providerId;
        }

        $customer = Customer::createTrusted($attrs);
        $this->linkIdentity($home, (int) $customer->id, $provider, $providerId);

        ModuleBuses::fireRegistered((int) $customer->id, ['provider' => $provider]);
        \App\Domain\Auth\CustomerAuthEvents::registered($customer, 'social');

        return $customer;
    }

    protected function linkIdentity(int $home, int $customerId, string $provider, string $providerId): void
    {
        CustomerSocialIdentity::query()->firstOrCreate(
            [
                'store_id' => $home,
                'provider' => $provider,
                'provider_id' => $providerId,
            ],
            [
                'customer_id' => $customerId,
            ]
        );
    }
}
