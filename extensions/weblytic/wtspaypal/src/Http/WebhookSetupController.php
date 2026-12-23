<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Plugin;
use Modules\Weblytic\Wtspaypal\Support\PaypalApi;
use Modules\Weblytic\Wtspaypal\Support\PaypalLog;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;

/**
 * "Create webhook automatically": registers this shop's webhook URL with the PayPal Webhooks API for the current
 * mode and stores the Webhook ID used to verify signatures. Changes only happen on POST (CSRF-protected form).
 */
class WebhookSetupController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        $values = PaypalSettings::load($this->settings());
        $url = $this->webhookUrl();
        $mode = PaypalSettings::isSandbox($values) ? 'Sandbox' : 'Live';
        $current = trim((string) $values['webhook_id']);

        return $this->page([
            'title' => 'Create PayPal webhook',
            'nav' => Plugin::primaryNav('configuration'),
            'hint' => 'Turn on the confirmation and click Save to register the webhook with PayPal ('.$mode.').',
            'back' => [
                'href' => '/admin/modules/weblytic/wtspaypal/configure',
                'label' => 'Back to PayPal settings',
                'icon' => 'arrow-left',
            ],
            'values' => [
                'webhook_url_display' => $url,
                'current_webhook_id' => $current !== '' ? $current : 'Not set',
                'confirm_create' => false,
            ],
            'fields' => [
                ['name' => 'webhook_url_display', 'type' => 'readonly', 'label' => 'Webhook URL', 'value' => $url],
                ['name' => 'current_webhook_id', 'type' => 'readonly', 'label' => 'Current Webhook ID'],
                [
                    'name' => 'confirm_create',
                    'type' => 'toggle',
                    'label' => 'Register this URL with PayPal ('.$mode.')',
                    'default' => false,
                    'hint' => 'An existing PayPal webhook for this same URL is reused, or replaced when it misses events.',
                ],
            ],
            'blocks' => [
                [
                    'type' => 'section',
                    'title' => 'Events',
                    'text' => implode("\n", PaypalSettings::WEBHOOK_EVENTS),
                ],
            ],
        ]);
    }

    public function store(ModuleRequest $request): array
    {
        $input = is_array($request->all()['values'] ?? null) ? $request->all()['values'] : [];
        if (empty($input['confirm_create'])) {
            return $this->invalid($this->index($request), ['values.confirm_create' => 'Turn this on to create the webhook.'], $request);
        }

        $values = PaypalSettings::load($this->settings());
        if (! PaypalSettings::credentialsReady($values)) {
            return $this->result('Save your PayPal Client ID and Secret first.', false);
        }
        $url = $this->webhookUrl();
        if (! str_starts_with(strtolower($url), 'https://') || preg_match('#^https://(localhost|127\.|\[::1\])#i', $url) === 1) {
            return $this->result('PayPal only delivers webhooks to a public HTTPS address. This shop runs at '.$url.'. Set up webhooks once the shop is on its public HTTPS domain.', false);
        }

        $api = new PaypalApi($this->http(), $values);
        $webhookId = '';

        $list = $api->listWebhooks();
        $hooks = is_array($list['json']['webhooks'] ?? null) ? $list['json']['webhooks'] : [];
        foreach ($hooks as $hook) {
            if (! is_array($hook) || rtrim((string) ($hook['url'] ?? ''), '/') !== rtrim($url, '/')) {
                continue;
            }
            $names = array_map(static fn ($e) => is_array($e) ? (string) ($e['name'] ?? '') : '', (array) ($hook['event_types'] ?? []));
            if (in_array('*', $names, true) || array_diff(PaypalSettings::WEBHOOK_EVENTS, $names) === []) {
                $webhookId = (string) ($hook['id'] ?? '');
            } else {
                // Same URL with fewer events: replace it so every event reaches the shop.
                $api->deleteWebhook((string) ($hook['id'] ?? ''));
            }
            break;
        }

        if ($webhookId === '') {
            $created = $api->createWebhook($url, PaypalSettings::WEBHOOK_EVENTS);
            if (($created['status'] ?? 0) >= 400) {
                $message = PaypalApi::errorMessage($created, 'PayPal did not create the webhook.');
                PaypalLog::error($this->manifest(), 'webhook.create', $message);

                return $this->result('PayPal did not create the webhook: '.$message, false);
            }
            $webhookId = trim((string) ($created['json']['id'] ?? ''));
        }

        if ($webhookId === '') {
            return $this->result('PayPal did not return a webhook id. Create it in the Developer Dashboard and paste the ID in Settings.', false);
        }

        $this->settings()->set('webhook_id', $webhookId);
        $this->settings()->set('webhook_created_at', gmdate('c'));
        PaypalLog::append($this->manifest(), 'webhook.create | ok | id='.$webhookId.' | mode='.$values['paypal_mode']);

        return $this->result('Webhook ready. Webhook ID '.$webhookId.' is saved and used to verify PayPal events.', true);
    }

    protected function webhookUrl(): string
    {
        return url('/module/weblytic/wtspaypal/webhook');
    }

    /**
     * @return array<string, mixed>
     */
    protected function result(string $message, bool $ok): array
    {
        return $this->page([
            'title' => 'Create PayPal webhook',
            'nav' => Plugin::primaryNav('configuration'),
            'blocks' => [
                ['type' => 'text', 'text' => $message],
                [
                    'type' => 'button',
                    'label' => 'Back to PayPal settings',
                    'href' => '/admin/modules/weblytic/wtspaypal/configure',
                    'icon' => 'arrow-left',
                    'variant' => $ok ? 'primary' : 'secondary',
                ],
            ],
        ]);
    }
}
