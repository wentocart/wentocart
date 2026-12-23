<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Plugin;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;
use Modules\Weblytic\Wtspaypal\Support\PaypalValidationException;

class ConfigureController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        return $this->page($this->document());
    }

    public function store(ModuleRequest $request): array
    {
        $payload = $request->all();
        $values = is_array($payload['values'] ?? null) ? $payload['values'] : [];

        try {
            $plugin = app(PluginKernel::class)->instance($this->manifest()->vendor, $this->manifest()->name);
            if ($plugin instanceof Plugin) {
                $plugin->saveSettings($values);
            } else {
                PaypalSettings::persist(
                    $this->settings(),
                    $values,
                    $this->http(),
                    $this->manifest(),
                );
            }
        } catch (PaypalValidationException $e) {
            $safeValues = $values;
            foreach (PaypalSettings::SECRET_KEYS as $key) {
                $safeValues[$key] = '';
            }

            return $this->invalid($this->document($safeValues), self::fieldErrors($e->errors), $safeValues);
        }

        session()->flash('success', 'PayPal settings saved.');

        return [
            'title' => 'PayPal',
            'redirect' => '/admin/modules/weblytic/wtspaypal/configure',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function document(array $overrides = []): array
    {
        $values = PaypalSettings::load($this->settings());
        $status = $values;
        unset($values['vault_unavailable_at'], $values['vault_unavailable_message'], $values['webhook_created_at'], $values['credentials_checked_at']);
        $values = array_replace($values, $overrides);

        return array_replace(Plugin::settingsDocument(values: $status), [
            'nav' => Plugin::primaryNav('configuration'),
            'values' => $values,
        ]);
    }

    /**
     * @param  array<string, string>  $errors
     * @return array<string, string>
     */
    protected static function fieldErrors(array $errors): array
    {
        $out = [];
        foreach ($errors as $key => $message) {
            $name = preg_replace('/^values\./', '', (string) $key) ?? '';
            if ($name !== '' && $message !== '') {
                $out[$name] = $message;
            }
        }

        return $out;
    }
}
