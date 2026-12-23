<?php

namespace App\Domain\Api\Graphql;

use App\Domain\Auth\CustomerLoginFailed;
use App\Domain\Auth\CustomerPasswordLogin;
use GraphQL\Error\UserError;
use Illuminate\Support\Facades\Auth;

/**
 * Headless customer login for GraphQL (Shop REST API login parity).
 */
final class GraphqlCustomerLogin
{
    private const ATTEMPTED = 'wento.graphql_login_attempted';

    /**
     * @param  array<string, mixed>  $args
     * @return array{access_token: string, token_type: string, customer: array<string, mixed>}
     */
    public static function run(array $args): array
    {
        $email = strtolower(trim((string) ($args['email'] ?? '')));
        $password = (string) ($args['password'] ?? '');
        $device = trim((string) ($args['deviceName'] ?? 'graphql'));
        if ($device === '') {
            $device = 'graphql';
        }

        // Security: one sign-in attempt per HTTP request. A document may hold up to 20
        // aliased login fields, which multiplied the per-request guess budget.
        $request = request();
        if ($request->attributes->get(self::ATTEMPTED)) {
            throw new UserError('Only one sign-in is allowed per request.');
        }
        $request->attributes->set(self::ATTEMPTED, true);

        // Same checks as POST /api/v1/auth/login (shared limits, email verification,
        // SMS and TOTP/passkey second steps). GraphQL cannot run a second step.
        try {
            $result = CustomerPasswordLogin::attempt($email, $password, (string) $request->ip());
        } catch (CustomerLoginFailed $e) {
            throw new UserError($e->getMessage());
        } catch (\Illuminate\Validation\ValidationException $e) {
            // An extension's customer.login.before hook refused the sign-in.
            throw new UserError((string) (collect($e->errors())->flatten()->first() ?: 'Sign-in was refused.'));
        }
        $customer = $result['customer'];
        if ($result['stage'] === CustomerPasswordLogin::MFA) {
            throw new UserError('MFA is required for this account. Use the REST login flow.');
        }
        if ($result['stage'] === CustomerPasswordLogin::SMS) {
            throw new UserError('SMS verification is required for this account. Use the REST login flow.');
        }

        Auth::guard('customer')->login($customer);
        $token = $customer->createToken(mb_substr($device, 0, 80));

        $plain = $token->plainTextToken;

        return [
            'id' => (string) $customer->id,

            'access_token' => $plain,
            'accessToken' => $plain,
            'token' => $plain,
            'apiToken' => $plain,
            'token_type' => 'Bearer',
            'success' => true,
            'message' => 'Logged in successfully.',
            'customer' => [
                'id' => (string) $customer->id,
                'email' => $customer->email,
                'name' => $customer->displayName(),
                'firstName' => $customer->first_name,
                'lastName' => $customer->last_name,
                'phone' => $customer->phone,
            ],
        ];
    }
}
