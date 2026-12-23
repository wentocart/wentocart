<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Api\Graphql\IntegrationTokenPermissions;
use App\Domain\Security\CustomerPassword;
use App\Domain\Security\SecurityAuditLogger;
use App\Domain\Security\SessionRevoker;
use App\Domain\Security\TotpGuard;
use App\Domain\Settings\PrivacySettings;
use App\Domain\Settings\SessionLifetimes;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Admin REST REST auth: /api/v1/console/{login|logout|forgot-password|get|update}
 */
class AdminAuthRestController extends Controller
{
    /** Lifetime of a console login token, in minutes. */
    public const LOGIN_TOKEN_MINUTES = SessionLifetimes::ADMIN_MAX_MINUTES;

    public function login(Request $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->input('password', '');
        $device = trim((string) ($request->input('device_name') ?? $request->input('deviceName') ?? 'compat-admin'));
        if ($email === '' || $password === '') {
            return response()->json(['message' => 'Email and password are required.', 'error' => 'validation'], 422);
        }
        // Per-account limit (route throttle is per IP only).
        $limitKey = 'admin-api-login:'.$email;
        if (RateLimiter::tooManyAttempts($limitKey, 5)) {
            return response()->json([
                'message' => 'Too many sign-in tries. Wait a minute and try again.',
                'error' => 'too_many_attempts',
            ], 429);
        }
        $admin = Admin::query()->where('email', $email)->first();
        if (! $admin || ! Hash::check($password, (string) $admin->password)) {
            RateLimiter::hit($limitKey, 60);
            SecurityAuditLogger::adminLoginFailed($email, $request, 'invalid_credentials');

            return response()->json(['message' => 'Invalid credentials.', 'error' => 'credential_error'], 401);
        }
        if (! $admin->is_enabled) {
            SecurityAuditLogger::adminLoginFailed($email, $request, 'account_disabled');

            return response()->json(['message' => 'Account is disabled.', 'error' => 'disabled'], 403);
        }
        // Enforce the same second factor as the web login before minting a token.
        if ($denied = $this->secondFactorDenied($request, $admin, $limitKey)) {
            return $denied;
        }
        RateLimiter::clear($limitKey);
        SecurityAuditLogger::adminLogin($admin, $request);
        $admin->tokens()->where('name', 'compat-admin-login')->delete();
        // same_as_web: follow the admin role/profile ACL (login token parity).
        $abilities = IntegrationTokenPermissions::merge(['admin:graphql', 'role:admin'], 'same');
        // Security: a login token is a sign-in, not an integration credential, so it expires
        // like a staff working day (SessionLifetimes::ADMIN_MAX_MINUTES) instead of never.
        $token = $admin->createToken(
            mb_substr($device !== '' ? $device : 'compat-admin-login', 0, 120),
            $abilities,
            now()->addMinutes(self::LOGIN_TOKEN_MINUTES),
        );

        return response()->json([
            'message' => 'Logged in successfully.',
            'token' => $token->plainTextToken,
            'data' => $this->adminRow($admin),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof Admin) {
            return response()->json(['message' => 'Unauthenticated.', 'error' => 'unauthenticated'], 401);
        }
        $access = $admin->currentAccessToken();
        if ($access) {
            $access->delete();
        } else {
            Auth::guard('admin')->logout();
        }

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function get(): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof Admin) {
            return response()->json(['message' => 'Unauthenticated.', 'error' => 'unauthenticated'], 401);
        }

        return response()->json(['data' => $this->adminRow($admin)]);
    }

    public function update(Request $request): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof Admin) {
            return response()->json(['message' => 'Unauthenticated.', 'error' => 'unauthenticated'], 401);
        }
        $payload = [];
        if ($request->filled('name')) {
            $payload['name'] = trim((string) $request->input('name'));
        }
        if ($request->filled('first_name') || $request->filled('firstName')) {
            $payload['first_name'] = trim((string) ($request->input('first_name') ?? $request->input('firstName')));
        }
        if ($request->filled('last_name') || $request->filled('lastName')) {
            $payload['last_name'] = trim((string) ($request->input('last_name') ?? $request->input('lastName')));
        }
        $emailChanged = false;
        if ($request->filled('email')) {
            $email = strtolower(trim((string) $request->input('email')));
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['message' => 'A valid email is required.', 'error' => 'validation'], 422);
            }
            if (Admin::query()->where('email', $email)->where('id', '!=', $admin->id)->exists()) {
                return response()->json(['message' => 'Email already in use.', 'error' => 'validation'], 422);
            }
            $emailChanged = $email !== strtolower((string) $admin->email);
            $payload['email'] = $email;
        }
        $passwordChanged = $request->filled('password');
        // Security: a stolen token or session must not be enough to take over the
        // account, so changing the sign-in email or password needs the current password.
        if ($emailChanged || $passwordChanged) {
            $current = (string) ($request->input('current_password') ?? $request->input('currentPassword') ?? '');
            if ($current === '' || ! Hash::check($current, (string) $admin->password)) {
                return response()->json(['message' => 'Current password is incorrect.', 'error' => 'current_password'], 422);
            }
        }
        if ($passwordChanged) {
            $validator = validator(
                ['password' => (string) $request->input('password')],
                ['password' => CustomerPassword::rules(required: true, confirmed: false)],
                CustomerPassword::messages(),
            );
            if ($validator->fails()) {
                return response()->json([
                    'message' => (string) $validator->errors()->first('password'),
                    'error' => 'validation',
                ], 422);
            }
            $payload['password'] = (string) $request->input('password');
        }
        if ($payload !== []) {
            $admin->fill($payload);
            if ($passwordChanged) {
                $admin->remember_token = Str::random(60);
            }
            $admin->save();
        }
        if ($passwordChanged) {
            // Kills the admin's other browser sessions and other login tokens (keeps this one).
            SessionRevoker::revokeOthers('admin', $admin->id);
        }

        return response()->json([
            'message' => 'Account updated successfully.',
            'data' => $this->adminRow($admin->fresh() ?? $admin),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->input('email', '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'A valid email is required.', 'error' => 'validation'], 422);
        }
        $status = Password::broker('admins')->sendResetLink(['email' => $email]);
        // Always 200 when link would be sent OR user unknown (no email enumeration).
        if ($status === Password::RESET_LINK_SENT || $status === Password::INVALID_USER) {
            return response()->json(['message' => 'If the account exists, a reset link has been sent.']);
        }

        return response()->json(['message' => __($status)], 400);
    }

    /**
     * @return array<string, mixed>
     */
    private function adminRow(Admin $admin): array
    {
        return [
            'id' => (int) $admin->id,
            'name' => (string) ($admin->name ?? ''),
            'firstName' => (string) ($admin->first_name ?? ''),
            'lastName' => (string) ($admin->last_name ?? ''),
            'email' => (string) $admin->email,
            'status' => $admin->is_enabled ? 1 : 0,
            'createdAt' => optional($admin->created_at)?->toIso8601String(),
        ];
    }

    /**
     * Null when the admin may receive a token; otherwise the refusal.
     * TOTP accounts must send `otp` (or `code`). Passkey-only accounts cannot finish
     * a WebAuthn ceremony over this endpoint and must use an Integration token.
     */
    private function secondFactorDenied(Request $request, Admin $admin, string $limitKey): ?JsonResponse
    {
        if ($admin->totp_confirmed_at && $admin->totp_secret) {
            $code = trim((string) ($request->input('otp') ?? $request->input('code') ?? ''));
            if ($code === '') {
                return response()->json([
                    'message' => 'Two-factor code required. Send the authenticator code as "otp".',
                    'error' => 'mfa_required',
                    'mfa' => ['totp'],
                ], 401);
            }
            $result = TotpGuard::attempt($admin, $code);
            if ($result === TotpGuard::LOCKED) {
                SecurityAuditLogger::adminLoginFailed((string) $admin->email, $request, 'mfa_locked');

                return response()->json([
                    'message' => 'Too many sign-in tries. Wait a few minutes and try again.',
                    'error' => 'too_many_attempts',
                ], 429);
            }
            if ($result !== TotpGuard::OK) {
                RateLimiter::hit($limitKey, 60);
                SecurityAuditLogger::adminLoginFailed((string) $admin->email, $request, 'mfa_invalid');

                return response()->json(['message' => 'Invalid two-factor code.', 'error' => 'mfa_invalid'], 401);
            }

            return null;
        }
        if ($admin->totp_confirmed_at || $admin->hasPasskeys()) {
            SecurityAuditLogger::adminLoginFailed((string) $admin->email, $request, 'mfa_unsupported');

            return response()->json([
                'message' => 'This account signs in with a passkey. Use an Integration token for API access.',
                'error' => 'mfa_unsupported',
            ], 403);
        }
        if (PrivacySettings::adminMfaRequired()) {
            return response()->json([
                'message' => 'Two-factor authentication must be set up in the admin before API sign-in.',
                'error' => 'mfa_enrollment_required',
            ], 403);
        }

        return null;
    }
}
