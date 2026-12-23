<?php

namespace Modules\Weblytic\Wtsstripe\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtsstripe\Plugin;
use Modules\Weblytic\Wtsstripe\Support\StripeValidationException;

class SettingsController extends ModuleController
{
    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    protected function page(array $document): array
    {
        $document['nav'] = Plugin::primaryNav('configuration');

        return parent::page($document);
    }

    public function index(ModuleRequest $request): array
    {
        return $this->page($this->document());
    }

    public function store(ModuleRequest $request): array
    {
        $payload = $request->all();
        $values = is_array($payload['values'] ?? null) ? $payload['values'] : [];

        try {
            Plugin::persistSettings($this->settings(), $values);
        } catch (StripeValidationException $e) {
            return $this->invalid($this->document(), self::fieldErrors($e->errors), $values);
        }

        session()->flash('success', 'Stripe settings saved.');

        return [
            'title' => 'Stripe',
            'redirect' => '/admin/modules/weblytic/wtsstripe/configure',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function document(): array
    {
        $doc = Plugin::settingsDocument();
        $doc['assets'] = [
            'css' => ['assets/admin-form.css'],
        ];

        return $doc;
    }

    /**
     * Host errors are keyed values.field. Module forms match the bare field name.
     *
     * @param  array<string, string>  $errors
     * @return array<string, string>
     */
    protected static function fieldErrors(array $errors): array
    {
        $out = [];
        foreach ($errors as $key => $message) {
            $name = preg_replace('/^values\./', '', (string) $key) ?? '';
            $text = is_array($message) ? (string) ($message[0] ?? '') : (string) $message;
            if ($name !== '' && $text !== '') {
                $out[$name] = $text;
            }
        }

        return $out;
    }
}
