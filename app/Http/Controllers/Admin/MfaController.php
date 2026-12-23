<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Security\Totp;
use App\Domain\Security\TotpGuard;
use App\Domain\Security\WebAuthn;
use App\Domain\Settings\PrivacySettings;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class MfaController extends Controller
{
    public function __construct(protected WebAuthn $webauthn) {}

    public function challenge(): Response|RedirectResponse
    {
        if (! session('admin.mfa_pending_id')) {
            return redirect()->route('admin.login');
        }
        $admin = Admin::query()->find((int) session('admin.mfa_pending_id'));

        return Inertia::render('Auth/MfaChallenge', [
            'has_passkeys' => (bool) $admin?->hasPasskeys(),
            'has_totp' => (bool) $admin?->totp_confirmed_at,
        ]);
    }

    public function verifyChallenge(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string']]);
        $id = (int) session('admin.mfa_pending_id');
        $admin = Admin::query()->find($id);
        if (! $admin || ! $admin->totp_confirmed_at) {
            return back()->withErrors(['code' => 'Invalid authenticator code.']);
        }
        $result = TotpGuard::attempt($admin, $request->string('code')->toString());
        if ($result !== TotpGuard::OK) {
            return back()->withErrors(['code' => self::codeError($result)]);
        }

        return $this->complete($request, $admin);
    }

    public function enroll(): Response|RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin) {
            return redirect()->route('admin.login');
        }
        if (($admin->totp_confirmed_at || $admin->hasPasskeys()) && ! PrivacySettings::adminMfaRequired()) {
            return redirect()->route('admin.dashboards.index');
        }
        // Security: a confirmed secret is never shown again (a hijacked session must
        // not be able to copy the authenticator). The page still offers passkeys.
        if ($admin->totp_confirmed_at) {
            return Inertia::render('Auth/MfaEnroll', [
                'otpauth' => null,
                'secret' => null,
                'totp_confirmed' => true,
                'has_passkeys' => $admin->hasPasskeys(),
            ]);
        }
        if (! $admin->totp_secret) {
            $admin->forceFill(['totp_secret' => Totp::secret(), 'totp_last_step' => null])->save();
        }
        $issuer = (string) config('wento.name', config('app.name'));

        return Inertia::render('Auth/MfaEnroll', [
            'otpauth' => Totp::provisioningUri((string) $admin->totp_secret, (string) $admin->email, $issuer),
            'secret' => $admin->totp_secret,
            'totp_confirmed' => false,
            'has_passkeys' => $admin->hasPasskeys(),
        ]);
    }

    public function confirmEnroll(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string']]);
        $admin = Auth::guard('admin')->user();
        if (! $admin || ! $admin->totp_secret) {
            return back()->withErrors(['code' => 'Invalid authenticator code.']);
        }
        if ($admin->totp_confirmed_at) {
            return redirect()->route('admin.dashboards.index');
        }
        $result = TotpGuard::attempt($admin, $request->string('code')->toString());
        if ($result !== TotpGuard::OK) {
            return back()->withErrors(['code' => self::codeError($result)]);
        }
        $admin->forceFill(['totp_confirmed_at' => now()])->save();

        return redirect()->route('admin.dashboards.index')->with('success', 'Authenticator app connected.');
    }

    public function passkeyOptions(Request $request): JsonResponse
    {
        $admin = $this->pendingAdmin() ?: Auth::guard('admin')->user();
        if (! $admin) {
            abort(401);
        }

        return response()->json($this->webauthn->assertionOptions($admin));
    }

    public function passkeyAssert(Request $request): JsonResponse
    {
        $admin = $this->pendingAdmin();
        if (! $admin) {
            abort(401);
        }
        $this->webauthn->assert($admin, $request->all());
        Auth::guard('admin')->login($admin, (bool) session('admin.mfa_remember'));
        $request->session()->forget(['admin.mfa_pending_id', 'admin.mfa_remember']);
        $request->session()->regenerate();

        return response()->json(['ok' => true, 'redirect' => route('admin.dashboards.index')]);
    }

    public function passkeyRegisterOptions(): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        abort_unless($admin, 401);

        return response()->json($this->webauthn->registerOptions($admin));
    }

    public function passkeyRegister(Request $request): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        abort_unless($admin, 401);
        $this->webauthn->register($admin, $request->all());

        return back()->with('success', 'Passkey saved.');
    }

    private static function codeError(string $result): string
    {
        return $result === TotpGuard::LOCKED
            ? 'Too many attempts. Wait a few minutes and try again.'
            : 'Invalid authenticator code.';
    }

    protected function pendingAdmin(): ?Admin
    {
        $id = (int) session('admin.mfa_pending_id');

        return $id > 0 ? Admin::query()->find($id) : null;
    }

    protected function complete(Request $request, Admin $admin): RedirectResponse
    {
        Auth::guard('admin')->login($admin, (bool) session('admin.mfa_remember'));
        $request->session()->forget(['admin.mfa_pending_id', 'admin.mfa_remember']);
        $request->session()->regenerate();

        return redirect()->route('admin.dashboards.index');
    }
}
