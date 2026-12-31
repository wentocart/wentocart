<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cart may hold the same product several times: other variant, booking date, bundle choice or personalisation.
 * MySQL shops had a unique key on cart and product, so the second line ended in an error 500. Idempotent.
 */
final class V1_2_0_CartLineVariants implements UpgradePatch
{
    private const COLUMNS = ['cart_id', 'product_id'];

    public function version(): string
    {
        return '1.2.0';
    }

    public function description(): string
    {
        return 'Allow several variants of one product in the same cart.';
    }

    public function up(): void
    {
        if (! Schema::hasTable('cart_items')) {
            return;
        }

        $same = array_filter(
            Schema::getIndexes('cart_items'),
            static fn (array $index): bool => $index['columns'] === self::COLUMNS && ! $index['primary'],
        );

        // The foreign key on cart_id needs an index, so the plain one must exist before the unique one goes.
        if (array_filter($same, static fn (array $index): bool => ! $index['unique']) === []) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->index(self::COLUMNS, 'cart_items_cart_product_lookup');
            });
        }

        foreach ($same as $index) {
            if ($index['unique']) {
                Schema::table('cart_items', function (Blueprint $table) use ($index): void {
                    $table->dropUnique($index['name']);
                });
            }
        }
    }
}
