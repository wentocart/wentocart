<?php

namespace Tests\Feature;

use App\Domain\Security\Totp;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Security: POST /api/v1/console/login must enforce the admin's second factor.
 */
class ConsoleLoginMfaTest extends TestCase
{
    use RefreshDatabase;

    private function adminWithTotp(): Admin
    {
        $this->seed();
        $admin = Admin::query()->firstOrFail();
        $admin->forceFill([
            'password' => Hash::make('AdminPass1!'),
            'totp_secret' => Totp::secret(),
            'totp_confirmed_at' => now(),
        ])->save();

        return $admin->fresh();
    }

    public function test_password_alone_does_not_issue_a_token_when_totp_is_on(): void
    {
        $admin = $this->adminWithTotp();

        $this->postJson('/api/v1/console/login', [
            'email' => $admin->email,
            'password' => 'AdminPass1!',
        ])->assertStatus(401)
            ->assertJsonPath('error', 'mfa_required')
            ->assertJsonMissingPath('token');

        $this->assertSame(0, $admin->tokens()->count());
    }

    public function test_wrong_totp_code_is_refused(): void
    {
        $admin = $this->adminWithTotp();
        $step = intdiv(time(), 30);
        $valid = array_map(fn ($c) => Totp::at((string) $admin->totp_secret, $c), [$step - 1, $step, $step + 1]);
        $wrong = collect(['000000', '111111', '222222', '333333'])->first(fn ($c) => ! in_array($c, $valid, true));

        $this->postJson('/api/v1/console/login', [
            'email' => $admin->email,
            'password' => 'AdminPass1!',
            'otp' => $wrong,
        ])->assertStatus(401)->assertJsonPath('error', 'mfa_invalid');

        $this->assertSame(0, $admin->tokens()->count());
    }

    public function test_valid_totp_code_issues_a_working_token(): void
    {
        $admin = $this->adminWithTotp();
        $code = Totp::at((string) $admin->totp_secret, intdiv(time(), 30));

        $token = (string) $this->postJson('/api/v1/console/login', [
            'email' => $admin->email,
            'password' => 'AdminPass1!',
            'otp' => $code,
        ])->assertOk()->json('token');

        $this->assertNotSame('', $token);
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/console/get')
            ->assertOk();
    }

    public function test_login_is_limited_per_account(): void
    {
        $admin = $this->adminWithTotp();

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.($i + 1)])
                ->postJson('/api/v1/console/login', ['email' => $admin->email, 'password' => 'wrong-'.$i])
                ->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
            ->postJson('/api/v1/console/login', ['email' => $admin->email, 'password' => 'AdminPass1!'])
            ->assertStatus(429);
    }
}
