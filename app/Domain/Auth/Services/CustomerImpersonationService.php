<?php

namespace App\Domain\Auth\Services;

use App\Domain\Auth\Models\AdminImpersonation;
use App\Domain\Customer\Models\Customer;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerImpersonationService
{
    /** How long an admin's "Login as customer" link stays valid. */
    public const HANDOFF_SECONDS = 120;

    /**
     * Core-enforced customer impersonation from an authenticated, enabled admin session.
     *
     * @return array{
     *   status: 'authenticated',
     *   redirect: string,
     *   impersonation_id: int,
     *   customer_id: int,
     *   customer_name: string,
     *   customer_email: string,
     *   admin_id: int,
     *   started_at: string
     * }
     */
    public function start(Customer $customer, ?Admin $admin = null, ?Request $request = null): array
    {
        $request ??= request();
        $admin ??= Auth::guard('admin')->user();
        $this->authorize($customer, $admin);

        return $this->begin($customer, $admin, $request);
    }

    /**
     * The admin panel and the storefront use different session cookies, so signing the customer in
     * from an admin request never reaches the shop. Issue a single-use link instead: the storefront
     * opens it, checks everything again, and signs the customer in on its own session.
     *
     * @return array{token: string, url: string, expires_in: int}
     */
    public function issueHandoff(Customer $customer, ?Admin $admin = null): array
    {
        $admin ??= Auth::guard('admin')->user();
        $this->authorize($customer, $admin);

        $token = Str::random(64);
        $storeId = app(StoreContext::class)->id() ?: ($customer->store_id ? (int) $customer->store_id : null);
        Cache::put(self::handoffKey($token), [
            'admin_id' => (int) $admin->id,
            'customer_id' => (int) $customer->id,
            'store_id' => $storeId,
        ], now()->addSeconds(self::HANDOFF_SECONDS));

        return [
            'token' => $token,
            'url' => $this->storefrontRoot($storeId).'/impersonate/'.$token,
            'expires_in' => self::HANDOFF_SECONDS,
        ];
    }

    /**
     * Storefront side of the link: single use, short-lived, same store, and the admin must still be allowed.
     */
    public function redeem(string $token, ?Request $request = null): array
    {
        $request ??= request();
        $data = preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1 ? Cache::pull(self::handoffKey($token)) : null;
        if (! is_array($data)) {
            abort(403, 'This sign-in link has expired or was already used. Start again from the admin.');
        }

        $admin = Admin::query()->find((int) ($data['admin_id'] ?? 0));
        $customer = Customer::query()->withoutGlobalScopes()->find((int) ($data['customer_id'] ?? 0));
        if (! $admin || ! $customer) {
            abort(403, 'This sign-in link is no longer valid.');
        }
        $storeId = app(StoreContext::class)->id();
        if ($storeId && ! empty($data['store_id']) && (int) $data['store_id'] !== (int) $storeId) {
            abort(403, 'This sign-in link belongs to another shop.');
        }

        $this->authorize($customer, $admin);

        return $this->begin($customer, $admin, $request);
    }

    private static function handoffKey(string $token): string
    {
        return 'wento.impersonation_handoff.'.hash('sha256', $token);
    }

    private function storefrontRoot(?int $storeId): string
    {
        return \App\Domain\Store\StorefrontRoot::for($storeId);
    }

    private function authorize(Customer $customer, mixed $admin): void
    {
        if (! $admin instanceof Admin || ! $admin->is_enabled) {
            abort(403, 'An authenticated, active admin session is required to impersonate a customer.');
        }
        // Same permission the admin route checks, so an extension cannot start a session staff could not start themselves.
        if (! $admin->hasPermission('customers.customers')) {
            abort(403, 'Your role cannot manage customers, so it cannot sign in as one.');
        }

        $storeId = app(StoreContext::class)->id();
        if ($storeId && $customer->store_id && (int) $customer->store_id !== (int) $storeId) {
            abort(403, 'This customer does not belong to the active store.');
        }

        if (! $customer->is_enabled) {
            throw ValidationException::withMessages([
                'customer_id' => 'Disabled customer accounts cannot be impersonated.',
            ]);
        }

        if (! empty($customer->is_guest)) {
            throw ValidationException::withMessages([
                'customer_id' => 'Guest customer records cannot be impersonated.',
            ]);
        }

        $policyDecision = ModuleBuses::checkImpersonationPolicies($admin, $customer);
        if ($policyDecision !== true) {
            $reason = is_string($policyDecision) && $policyDecision !== ''
                ? $policyDecision
                : 'Impersonation blocked by store policy.';
            abort(403, $reason);
        }
    }

    /** @return array<string, mixed> */
    private function begin(Customer $customer, Admin $admin, Request $request): array
    {
        \App\Domain\Auth\CustomerAuthEvents::via('impersonation');
        Auth::guard('customer')->login($customer);
        if ($request->hasSession()) {
            $request->session()->put('impersonator_admin_id', (int) $admin->id);
            $request->session()->regenerate();
        }

        $startedAt = now();
        $audit = AdminImpersonation::query()->create([
            'admin_id' => $admin->id,
            'customer_id' => $customer->id,
            'started_at' => $startedAt,
            'ip' => $request->ip(),
        ]);

        $name = trim((string) ($customer->name ?: trim(($customer->first_name ?? '').' '.($customer->last_name ?? ''))));
        $context = [
            'impersonation_id' => (int) $audit->id,
            'customer_id' => (int) $customer->id,
            'customer_name' => $name !== '' ? $name : (string) $customer->email,
            'customer_email' => (string) $customer->email,
            'admin_id' => (int) $admin->id,
            'started_at' => $startedAt->toIso8601String(),
        ];

        ModuleBuses::fireImpersonationStarted($context);

        return [
            'status' => 'authenticated',
            'redirect' => '/',
        ] + $context;
    }

    /**
     * Safely end the active impersonation session and close open audit records.
     */
    public function stop(?Request $request = null): void
    {
        $request ??= request();
        $adminId = $request->hasSession() ? (int) $request->session()->get('impersonator_admin_id', 0) : 0;
        if ($adminId < 1) {
            abort(403, 'Not impersonating.');
        }

        $customer = Auth::guard('customer')->user();
        $endedAt = now();

        AdminImpersonation::query()
            ->where('admin_id', $adminId)
            ->when($customer, fn ($q) => $q->where('customer_id', $customer->id))
            ->whereNull('ended_at')
            ->update(['ended_at' => $endedAt]);

        Auth::guard('customer')->logout();
        if ($request->hasSession()) {
            $request->session()->forget('impersonator_admin_id');
            $request->session()->regenerate();
        }

        $name = $customer
            ? trim((string) ($customer->name ?: trim(($customer->first_name ?? '').' '.($customer->last_name ?? ''))))
            : '';

        ModuleBuses::fireImpersonationStopped([
            'customer_id' => $customer ? (int) $customer->id : null,
            'customer_name' => $name !== '' ? $name : ($customer?->email ?? ''),
            'customer_email' => $customer?->email ?? '',
            'admin_id' => $adminId,
            'started_at' => null,
            'ended_at' => $endedAt->toIso8601String(),
        ]);
    }

    /**
     * Clear any stale impersonation session marker on normal customer login.
     */
    public function clearMarker(?Request $request = null): void
    {
        $request ??= request();
        if ($request->hasSession() && $request->session()->has('impersonator_admin_id')) {
            $request->session()->forget('impersonator_admin_id');
        }
    }
}
