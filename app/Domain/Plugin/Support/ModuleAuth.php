<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Auth\Services\CustomerImpersonationService;
use App\Domain\Auth\SocialCustomerAuthenticator;
use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Models\Admin;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class ModuleAuth
{
    public function __construct(protected PluginManifest $manifest) {}

    /**
     * Resolve username (or other identifier) to a customer email.
     * Callback: function (string $identifier): ?string
     */
    public function resolveLogin(callable $callback): void
    {
        ModuleBuses::resolveLogin($this->manifest, $callback);
    }

    /**
     * Verify imported customer password hashes of a format core does not know (migration
     * extensions). Callback: function (string $hash, string $password): bool.
     * Needs the certified capability auth.password.legacy.
     */
    public function passwordScheme(string $scheme, callable $verify): void
    {
        ModuleBuses::passwordScheme($this->manifest, $scheme, $verify);
    }

    /**
     * Configure registration defaults. Return ['is_enabled' => false, 'auto_login' => false]
     * for admin-approval flows.
     */
    public function configureRegister(callable $callback): void
    {
        ModuleBuses::configureRegister($this->manifest, $callback);
    }

    /**
     * After a customer is created. Callback: function (int $customerId, array $extra): void
     */
    public function onRegistered(callable $callback): void
    {
        ModuleBuses::onRegistered($this->manifest, $callback);
    }

    /**
     * Authenticate or register a customer from a verified social OAuth profile.
     *
     * @param  array<string, mixed>  $profile
     * @return array{status: 'authenticated'|'mfa_required'|'pending'|'disabled', redirect: string}
     */
    public function socialLogin(array $profile): array
    {
        if (! $this->manifest->can(Capabilities::AUTH_SOCIAL_LOGIN)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_SOCIAL_LOGIN.'.');
        }

        return app(SocialCustomerAuthenticator::class)->authenticate($profile);
    }

    /**
     * Sign in an active customer by ID (for verified magic-link / passwordless extensions).
     *
     * @return array{status: 'authenticated'|'mfa_required'|'disabled', redirect: string}
     */
    public function loginCustomerById(int $customerId, bool $remember = false): array
    {
        if (! $this->manifest->can(Capabilities::AUTH_MAGIC_LOGIN)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_MAGIC_LOGIN.'.');
        }

        return app(SocialCustomerAuthenticator::class)->loginExistingCustomer($customerId, $remember, 'magic');
    }

    /**
     * Return safe context for the currently signed-in admin staff user.
     *
     * @return array{admin_id: ?int, is_enabled: bool, role_ids: list<int>, permissions: list<string>}
     */
    public function currentStaffContext(): array
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof Admin) {
            return [
                'admin_id' => null,
                'is_enabled' => false,
                'role_ids' => [],
                'permissions' => [],
            ];
        }

        return [
            'admin_id' => (int) $admin->id,
            'is_enabled' => (bool) $admin->is_enabled,
            'role_ids' => $admin->roles()->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'permissions' => $admin->permissionSlugs(),
        ];
    }

    public function guardCustomerImpersonation(callable $policy): void
    {
        ModuleBuses::guardCustomerImpersonation($this->manifest, $policy);
    }

    public function onCustomerImpersonationStarted(callable $listener): void
    {
        ModuleBuses::onCustomerImpersonationStarted($this->manifest, $listener);
    }

    public function onCustomerImpersonationStopped(callable $listener): void
    {
        ModuleBuses::onCustomerImpersonationStopped($this->manifest, $listener);
    }

    public function registerImpersonationBanner(callable $presenter): void
    {
        ModuleBuses::registerImpersonationBanner($this->manifest, $presenter);
    }

    /**
     * Impersonate a customer from an authenticated admin session via core CustomerImpersonationService.
     *
     * @return array<string, mixed>
     */
    public function impersonateCustomer(int $customerId): array
    {
        if (! $this->manifest->can(Capabilities::AUTH_IMPERSONATE)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_IMPERSONATE.'.');
        }

        $customer = Customer::query()->findOrFail($customerId);

        return app(CustomerImpersonationService::class)->start($customer);
    }

    public function stopImpersonation(): void
    {
        if (! $this->manifest->can(Capabilities::AUTH_IMPERSONATE)) {
            throw new InvalidArgumentException('This app did not declare '.Capabilities::AUTH_IMPERSONATE.'.');
        }

        app(CustomerImpersonationService::class)->stop();
    }
}
