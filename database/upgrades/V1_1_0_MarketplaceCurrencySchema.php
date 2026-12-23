<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-currency marketplace money (1.1.0): seller earnings and commission are
 * recorded in the shop's default currency, the currency payouts are made in.
 * - seller_orders.earning_currency_code names the currency of commission_total /
 *   earning_total (NULL on rows captured earlier: those used currency_code);
 * - seller_withdrawals.currency_code names the currency of amount (NULL on older
 *   rows, which were in the default currency).
 * Idempotent: every step checks the current state first.
 */
final class V1_1_0_MarketplaceCurrencySchema implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Record the currency of seller earnings and payout requests.';
    }

    public function up(): void
    {
        if (Schema::hasTable('seller_orders') && ! Schema::hasColumn('seller_orders', 'earning_currency_code')) {
            Schema::table('seller_orders', function (Blueprint $t): void {
                $t->string('earning_currency_code', 8)->nullable();
            });
        }

        if (Schema::hasTable('seller_withdrawals') && ! Schema::hasColumn('seller_withdrawals', 'currency_code')) {
            Schema::table('seller_withdrawals', function (Blueprint $t): void {
                $t->string('currency_code', 8)->nullable();
            });
        }
    }
}
