<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Plugin;
use Modules\Weblytic\Wtsstripe\Support\StripeApi;
use Modules\Weblytic\Wtsstripe\Support\StripeLog;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;

/**
 * "Set up webhook automatically": creates (or updates) the Stripe webhook endpoint for this shop in the current mode
 * and stores its signing secret. Runs only on a confirmed POST from the admin.
 */
class WebhookSetupController extends ModuleController
{
    protected function page(array $document): array
    {
        $document['nav'] = Plugin::primaryNav('configuration');

        return parent::page($document);
    }

    public function index(ModuleRequest $request): array
    {
        $values = Plugin::settingsValues($this->settings());
        $mode = StripeSettings::inferMode($values);
        $hasSecret = trim((string) $this->settings()->get('webhook_secret', '')) !== '';

        return $this->page([
            'title' => 'Set up Stripe webhook',
            'hint' => 'Creates the webhook endpoint in your Stripe account ('.($mode === StripeSettings::MODE_PRODUCTION ? 'live' : 'test').' mode) with every event this extension uses, and saves the signing secret here.',
            'back' => [
                'href' => '/admin/modules/weblytic/wtsstripe/configure',
                'label' => 'Back to settings',
                'icon' => 'arrow-left',
            ],
            'values' => [
                'webhook_url' => $this->webhookUrl(),
                'confirm_setup' => false,
            ],
            'fields' => [
                [
                    'name' => 'webhook_url',
                    'type' => 'readonly',
                    'label' => 'Webhook URL',
                    'hint' => 'Stripe must reach this address over HTTPS. A shop on localhost cannot receive webhooks; use the Stripe CLI to forward them while testing.',
                ],
                [
                    'name' => 'confirm_setup',
                    'type' => 'toggle',
                    'label' => 'Create or update the endpoint in Stripe',
                    'default' => false,
                    'hint' => $hasSecret
                        ? 'A signing secret is already saved. An existing endpoint for this URL is updated with the event list and keeps its secret.'
                        : 'If Stripe already has an endpoint for this URL, it is replaced so a new signing secret can be saved.',
                ],
            ],
        ]);
    }

    public function store(ModuleRequest $request): array
    {
        $values = is_array($request->all()['values'] ?? null) ? $request->all()['values'] : [];
        if (empty($values['confirm_setup'])) {
            return $this->invalid($this->index($request), ['values.confirm_setup' => 'Turn this on to confirm.'], $request);
        }

        $secret = StripeSettings::secretKey(Plugin::settingsValues($this->settings()));
        if ($secret === '') {
            return $this->result('Save your Stripe secret key first.', false);
        }

        $url = $this->webhookUrl();
        if (! str_starts_with($url, 'https://')) {
            return $this->result('Stripe only sends webhooks to HTTPS addresses. This shop runs at '.$url.'.', false);
        }

        $api = new StripeApi($this->http(), $secret);
        $existing = null;
        $list = $api->get('webhook_endpoints', ['limit' => 100]);
        if (($list['status'] ?? 0) === StripeApi::TRANSPORT_STATUS) {
            return $this->result('Could not reach Stripe. Try again.', false);
        }
        foreach ((array) (StripeApi::json($list)['data'] ?? []) as $row) {
            if (is_array($row) && rtrim((string) ($row['url'] ?? ''), '/') === rtrim($url, '/')) {
                $existing = $row;
                break;
            }
        }

        $events = [];
        foreach (StripeSettings::WEBHOOK_EVENTS as $i => $event) {
            $events['enabled_events['.$i.']'] = $event;
        }
        $hasSecret = StripeSettings::isWebhookSecret(trim((string) $this->settings()->get('webhook_secret', '')));

        if ($existing && $hasSecret) {
            $response = $api->post('webhook_endpoints/'.$existing['id'], $events + ['disabled' => 'false']);
            if (! StripeApi::ok($response)) {
                return $this->failed($api, $response);
            }

            return $this->result('The Stripe webhook endpoint was updated with all events. Your saved signing secret is unchanged.', true);
        }

        if ($existing) {
            // Stripe shows a signing secret only when an endpoint is created.
            $api->delete('webhook_endpoints/'.$existing['id']);
        }

        $response = $api->post('webhook_endpoints', $events + [
            'url' => $url,
            'description' => 'WentoCart shop ('.parse_url($url, PHP_URL_HOST).')',
        ]);
        $json = StripeApi::json($response);
        if (! StripeApi::ok($response) || ! StripeSettings::isWebhookSecret((string) ($json['secret'] ?? ''))) {
            return $this->failed($api, $response);
        }

        $this->settings()->set('webhook_secret', (string) $json['secret']);

        return $this->result('Webhook endpoint created in Stripe and its signing secret saved (whsec_…'.substr((string) $json['secret'], -4).').', true);
    }

    protected function webhookUrl(): string
    {
        return url('/api/v1/payments/stripe/webhook');
    }

    protected function failed(StripeApi $api, array $response): array
    {
        $message = $api->errorMessage($response, 'Stripe did not accept the webhook endpoint.');
        StripeLog::error($this->manifest(), 'webhook.setup', $message);

        return $this->result($message, false);
    }

    protected function result(string $message, bool $ok): array
    {
        return $this->page([
            'title' => 'Set up Stripe webhook',
            'blocks' => [
                ['type' => $ok ? 'section' : 'alert', 'title' => $ok ? 'Done' : 'Not set up', 'text' => $message],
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
