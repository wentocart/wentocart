<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use App\Domain\Settings\SecretSettings;

/**
 * Security: encrypt secret shop settings (Stripe/PayPal/Razorpay fallback secrets, Twilio token,
 * object storage secret, search API keys, …) and extension credentials in plugin_settings with
 * APP_KEY. Idempotent and chunked: values that already decrypt are left alone.
 */
final class V1_1_0_EncryptSecretSettings implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Encrypt secret shop and extension settings at rest.';
    }

    public function up(): void
    {
        SecretSettings::encryptExistingRows();
    }
}
