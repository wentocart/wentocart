<?php

namespace App\Domain\Security;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Stateful TOTP check for admins and customers.
 *
 * - Per-account attempt limits (on top of the per-IP route throttles): a short
 *   window and a longer lockout, so rotating IPs cannot brute-force one account.
 * - Replay protection: the accepted time step is stored in `totp_last_step` with a
 *   conditional UPDATE, so a code (or an older one) is accepted at most once even
 *   when two requests race.
 */
final class TotpGuard
{
    public const OK = 'ok';

    public const INVALID = 'invalid';

    public const LOCKED = 'locked';

    public const SHORT_MAX = 5;

    public const SHORT_DECAY = 60;

    public const LONG_MAX = 20;

    public const LONG_DECAY = 900;

    /**
     * @return self::OK|self::INVALID|self::LOCKED
     */
    public static function attempt(Model $account, string $code): string
    {
        if (self::locked($account)) {
            return self::LOCKED;
        }

        $secret = (string) ($account->getAttribute('totp_secret') ?? '');
        $step = $secret !== '' ? Totp::matchStep($secret, $code) : null;
        if ($step === null || ! self::consumeStep($account, $step)) {
            self::failed($account);

            return self::INVALID;
        }

        self::clear($account);

        return self::OK;
    }

    public static function passes(Model $account, string $code): bool
    {
        return self::attempt($account, $code) === self::OK;
    }

    public static function locked(Model $account): bool
    {
        return RateLimiter::tooManyAttempts(self::key($account, 'short'), self::SHORT_MAX)
            || RateLimiter::tooManyAttempts(self::key($account, 'long'), self::LONG_MAX);
    }

    public static function failed(Model $account): void
    {
        RateLimiter::hit(self::key($account, 'short'), self::SHORT_DECAY);
        RateLimiter::hit(self::key($account, 'long'), self::LONG_DECAY);
    }

    public static function clear(Model $account): void
    {
        RateLimiter::clear(self::key($account, 'short'));
        RateLimiter::clear(self::key($account, 'long'));
    }

    /**
     * Atomically move totp_last_step forward. False when this step (or a later one)
     * was already used.
     */
    private static function consumeStep(Model $account, int $step): bool
    {
        $affected = DB::table($account->getTable())
            ->where($account->getKeyName(), $account->getKey())
            ->where(function ($q) use ($step) {
                $q->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step);
            })
            ->update(['totp_last_step' => $step]);

        if ($affected !== 1) {
            return false;
        }
        $account->setAttribute('totp_last_step', $step);
        $account->syncOriginalAttribute('totp_last_step');

        return true;
    }

    private static function key(Model $account, string $window): string
    {
        return 'mfa-account:'.$window.':'.$account->getTable().':'.$account->getKey();
    }
}
