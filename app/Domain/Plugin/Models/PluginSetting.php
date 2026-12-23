<?php

namespace App\Domain\Plugin\Models;

use App\Domain\Settings\SecretSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Security: values of secret-looking keys (api_key, secret_key, access_token, …; see
 * SecretSettings::isSecretPluginKey) are stored encrypted with APP_KEY. `value` reads back the
 * plain JSON, so PluginSettings and extensions that load rows through this model are unchanged.
 */
#[Fillable(['plugin_id', 'key', 'value'])]
class PluginSetting extends Model
{
    protected $table = 'plugin_settings';

    protected static function booted(): void
    {
        static::saving(function (PluginSetting $setting): void {
            $raw = $setting->getAttributes()['value'] ?? null;
            $sealed = SecretSettings::sealPluginValue((string) ($setting->getAttributes()['key'] ?? ''), $raw);
            if ($sealed !== $raw) {
                $setting->setRawAttributes(array_merge($setting->getAttributes(), ['value' => $sealed]));
            }
        });
    }

    protected function value(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes) => SecretSettings::revealPluginValue((string) ($attributes['key'] ?? ''), $value),
        );
    }

    public function plugin(): BelongsTo
    {
        return $this->belongsTo(InstalledPlugin::class, 'plugin_id');
    }
}
