<?php

namespace Database\Upgrades;

use App\Casts\EncryptedSecretsJson;
use App\Domain\Platform\Upgrade\UpgradePatch;

/**
 * Security: encrypt payment gateway secrets stored in payment_methods.config with APP_KEY.
 * Idempotent (already-encrypted values are skipped), so it is safe to run more than once.
 */
final class V1_1_0_EncryptPaymentMethodSecrets implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Encrypt payment gateway secrets (payment_methods.config) at rest.';
    }

    public function up(): void
    {
        EncryptedSecretsJson::rewriteColumn('payment_methods', 'config', true);
    }
}
