<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Plugin;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripeLog;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;

/**
 * Registers the shop's domain with Stripe (payment method domains) so Apple Pay, Google Pay and Link can show in the
 * on-page Payment element. Hosted Stripe Checkout needs no registration.
 */
class WalletDomainController extends ModuleController
{
    protected function page(array $document): array
    {
        $document['nav'] = Plugin::primaryNav('configuration');

        return parent::page($document);
    }

    public function index(ModuleRequest $request): array
    {
        $domain = $this->domain();
        $statusText = 'Not checked yet.';
        $api = $this->api();
        if ($api && $domain !== '') {
            $found = $this->find($api, $domain);
            $statusText = $found ? self::describe($found) : 'This domain is not registered with Stripe yet.';
        }

        return $this->page([
            'title' => 'Wallet domain',
            'hint' => 'Apple Pay, Google Pay and Link only appear in the Payment element on domains registered with Stripe, in each mode. If Stripe asks for the Apple Pay domain file, paste it on Admin → Payments (Apple Pay domain file).',
            'back' => [
                'href' => '/admin/modules/weblytic/wtsstripe/configure',
                'label' => 'Back to settings',
                'icon' => 'arrow-left',
            ],
            'values' => [
                'domain' => $domain,
                'domain_status' => $statusText,
                'confirm_register' => false,
            ],
            'fields' => [
                ['name' => 'domain', 'type' => 'readonly', 'label' => 'Shop domain'],
                ['name' => 'domain_status', 'type' => 'readonly', 'label' => 'Status at Stripe'],
                [
                    'name' => 'confirm_register',
                    'type' => 'toggle',
                    'label' => 'Register (or re-check) this domain with Stripe',
                    'default' => false,
                    'hint' => 'Stripe verifies the domain for each wallet. Run it again after switching between Sandbox and Production.',
                ],
            ],
        ]);
    }

    public function store(ModuleRequest $request): array
    {
        $values = is_array($request->all()['values'] ?? null) ? $request->all()['values'] : [];
        if (empty($values['confirm_register'])) {
            return $this->invalid($this->index($request), ['values.confirm_register' => 'Turn this on to confirm.'], $request);
        }
        $api = $this->api();
        $domain = $this->domain();
        if (! $api || $domain === '') {
            return $this->result('Save your Stripe secret key first.', false);
        }
        if ($domain === 'localhost' || filter_var($domain, FILTER_VALIDATE_IP) || str_ends_with($domain, '.localhost') || str_ends_with($domain, '.test')) {
            return $this->result('Wallets need a public domain served over HTTPS. '.$domain.' cannot be registered.', false);
        }

        $found = $this->find($api, $domain);
        if ($found) {
            $response = $api->post('payment_method_domains/'.$found['id'].'/validate', []);
        } else {
            $response = $api->post('payment_method_domains', ['domain_name' => $domain, 'enabled' => 'true']);
        }
        if (! StripeApi::ok($response)) {
            $message = $api->errorMessage($response, 'Stripe did not accept the domain.');
            StripeLog::error($this->manifest(), 'wallet.domain', $message);

            return $this->result($message, false);
        }

        return $this->result('Stripe status for '.$domain.': '.self::describe(StripeApi::json($response)), true);
    }

    /** @param  array<string, mixed>  $row */
    protected static function describe(array $row): string
    {
        $parts = [];
        foreach (['apple_pay' => 'Apple Pay', 'google_pay' => 'Google Pay', 'link' => 'Link'] as $key => $label) {
            $status = (string) ($row[$key]['status'] ?? '');
            if ($status !== '') {
                $parts[] = $label.': '.$status;
            }
        }

        return $parts !== [] ? implode(', ', $parts) : 'registered';
    }

    /** @return array<string, mixed>|null */
    protected function find(StripeApi $api, string $domain): ?array
    {
        $response = $api->get('payment_method_domains', ['domain_name' => $domain, 'limit' => 10]);
        foreach ((array) (StripeApi::json($response)['data'] ?? []) as $row) {
            if (is_array($row) && strtolower((string) ($row['domain_name'] ?? '')) === $domain) {
                return $row;
            }
        }

        return null;
    }

    protected function domain(): string
    {
        return strtolower((string) parse_url(url('/'), PHP_URL_HOST));
    }

    protected function api(): ?StripeApi
    {
        $secret = StripeSettings::secretKey(Plugin::settingsValues($this->settings()));

        return $secret !== '' ? new StripeApi($this->http(), $secret) : null;
    }

    protected function result(string $message, bool $ok): array
    {
        return $this->page([
            'title' => 'Wallet domain',
            'blocks' => [
                ['type' => $ok ? 'section' : 'alert', 'title' => $ok ? 'Done' : 'Not registered', 'text' => $message],
                [
                    'type' => 'button',
                    'label' => 'Back to settings',
                    'href' => '/admin/modules/weblytic/wtsstripe/configure',
                    'icon' => 'arrow-left',
                    'variant' => $ok ? 'primary' : 'secondary',
                ],
            ],
        ]);
    }
}
