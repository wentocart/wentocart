<?php

namespace App\Domain\Auth;

use App\Domain\Customer\Models\Customer;
use Illuminate\Auth\Events\Login;
use Illuminate\Validation\ValidationException;

/**
 * Customer sign-in and sign-up actions for extensions.
 *
 * Every customer sign-in (password, code, passkey, social, after checkout) goes through Auth::login(), so
 * action.customer.login.after is fired from Laravel's Login event. Admin impersonation is not a customer sign-in.
 * Before hooks may return ['abort' => 'message'] to stop the sign-in or registration.
 */
final class CustomerAuthEvents
{
    private static ?string $via = null;

    /** Name how the next sign-in happens (a social provider, or "impersonation" to stay silent). */
    public static function via(string $method): void
    {
        self::$via = $method;
    }

    public static function onLogin(Login $event): void
    {
        if ($event->guard !== 'customer') {
            return;
        }
        $via = self::$via;
        self::$via = null;
        if ($via === 'impersonation') {
            return;
        }
        wento_action('customer.login', 'after', array_filter([
            'id' => (int) $event->user->getAuthIdentifier(),
            'remember' => (bool) $event->remember,
            'provider' => $via,
        ], fn ($value) => $value !== null));
    }

    public static function beforeLogin(string $login, string $field = 'email'): void
    {
        self::abortIfAsked(wento_action('customer.login', 'before', ['login' => $login]), $field);
    }

    public static function beforeRegister(string $email, string $source, string $field = 'email'): void
    {
        self::abortIfAsked(wento_action('customer.register', 'before', ['email' => $email, 'source' => $source]), $field);
    }

    public static function registered(Customer $customer, string $source): void
    {
        wento_action('customer.register', 'after', ['id' => (int) $customer->id, 'source' => $source]);
        // Every sign-up path ends here, so this is where the verification link goes out.
        app(\App\Domain\Customer\Services\CustomerEmailVerification::class)->sendAfterRegistration($customer);
    }

    /** @param  array<string, mixed>  $hook */
    private static function abortIfAsked(array $hook, string $field): void
    {
        if (! empty($hook['abort']) && is_string($hook['abort'])) {
            throw ValidationException::withMessages([$field => $hook['abort']]);
        }
    }
}
