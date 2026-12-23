<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Api\Graphql\GraphqlAdminIntegrationModule;
use App\Domain\Api\Graphql\GraphqlAdminIntegrations;
use App\Domain\Api\Graphql\IntegrationTokenRateLimit;
use App\Domain\Api\WentoApiIdentity;
use App\Http\Controllers\Controller;
use GraphQL\Error\UserError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IntegrationsController extends Controller
{
    public function index(Request $request): Response
    {
        $enabled = GraphqlAdminIntegrationModule::enabled();
        $tokens = [];
        $error = null;
        if ($enabled) {
            try {
                $tokens = GraphqlAdminIntegrations::listAll();
            } catch (UserError $e) {
                $error = $e->getMessage();
            }
        }

        $admin = $request->user('admin');

        return Inertia::render('Settings/Integrations', [
            'moduleEnabled' => $enabled,
            'tokens' => $tokens,
            'loadError' => $error,
            'newToken' => $request->session()->get('integration_plain_token'),
            // What a developer needs to call the API, as real addresses of this shop.
            'api' => [
                'graphql' => url(WentoApiIdentity::consolePath('graphql')),
                'rest_base' => url(WentoApiIdentity::CONSOLE_PREFIX),
                'docs' => url(WentoApiIdentity::consolePath('docs')),
                'playground' => url(WentoApiIdentity::consolePath('playground')),
                'postman' => url('/api/v1/collections/console'),
                'postman_environment' => url('/api/v1/collections/environment'),
                'llms' => url('/api/v1/llms.txt'),
                'per_minute' => IntegrationTokenRateLimit::DEFAULT_PER_MINUTE,
                'per_day' => IntegrationTokenRateLimit::DEFAULT_PER_DAY,
            ],
            'owner' => [
                'name' => (string) ($admin?->name ?? ''),
                'is_super' => (bool) $admin?->isSuperAdmin(),
                'permission_count' => $admin ? count($admin->permissionSlugs()) : 0,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'allowed_ips' => ['nullable', 'string', 'max:1000'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'rate_limit_per_day' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'permission_mode' => ['nullable', 'in:same_as_web,all,custom'],
            'never_expires' => ['sometimes', 'boolean'],
        ]);

        try {
            $created = GraphqlAdminIntegrations::create([
                'name' => $data['name'],
                'allowed_ips' => $data['allowed_ips'] ?? null,
                'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null,
                'rate_limit_per_day' => $data['rate_limit_per_day'] ?? null,
                'permission_mode' => $data['permission_mode'] ?? 'same_as_web',
                'never_expires' => (bool) ($data['never_expires'] ?? false),
            ]);
        } catch (UserError $e) {
            return back()->withErrors(['integration' => $e->getMessage()]);
        }

        return back()
            ->with('success', 'Integration token created. Copy the token now; it will not be shown again.')
            ->with('integration_plain_token', $created['plain_token'] ?? null);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'allowed_ips' => ['nullable', 'string', 'max:1000'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'rate_limit_per_day' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);

        try {
            GraphqlAdminIntegrations::updateAllowlist($id, [
                'allowed_ips' => $data['allowed_ips'] ?? '',
            ]);
            GraphqlAdminIntegrations::updateRateLimits($id, [
                'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null,
                'rate_limit_per_day' => $data['rate_limit_per_day'] ?? null,
            ]);
        } catch (UserError $e) {
            return back()->withErrors(['integration' => $e->getMessage()]);
        }

        return back()->with('success', 'Integration token settings updated.');
    }

    public function regenerate(int $id): RedirectResponse
    {
        try {
            $created = GraphqlAdminIntegrations::regenerate($id);
        } catch (UserError $e) {
            return back()->withErrors(['integration' => $e->getMessage()]);
        }

        return back()
            ->with('success', 'Integration token regenerated. Copy the new token now.')
            ->with('integration_plain_token', $created['plain_token'] ?? null);
    }

    public function destroy(int $id): RedirectResponse
    {
        try {
            GraphqlAdminIntegrations::revoke($id);
        } catch (UserError $e) {
            return back()->withErrors(['integration' => $e->getMessage()]);
        }

        return back()->with('success', 'Integration token revoked.');
    }
}
