<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Schema for the second-review checkout fixes on shops that upgrade instead of
 * installing fresh (release ZIPs do not ship database/migrations).
 *
 * R27: customer_subscriptions.renewal_unit_price holds the price after a plan change,
 * so the paid signup order line is never edited.
 *
 * R7: one provider payment may fulfil one checkout session.
 * payment_checkouts.provider_reference becomes a (nullable) unique key and
 * payment_checkouts.order_id stays unique, so two racing finalize calls cannot
 * both record the same payment or link one order twice.
 *
 * Existing duplicates never fail the upgrade: for each duplicated reference the
 * session that owns an order (else the oldest) keeps it; the others get NULL and
 * their old value is kept in meta.duplicate_provider_reference for audit. Empty
 * strings become NULL. Idempotent.
 */
final class V1_1_0_CheckoutIntegritySchema implements UpgradePatch
{
    private const TABLE = 'payment_checkouts';

    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Make payment-first provider references unique and store subscription renewal prices on the subscription.';
    }

    public function up(): void
    {
        if (Schema::hasTable('customer_subscriptions') && ! Schema::hasColumn('customer_subscriptions', 'renewal_unit_price')) {
            Schema::table('customer_subscriptions', function (Blueprint $t): void {
                $t->decimal('renewal_unit_price', 14, 2)->nullable();
            });
        }

        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'provider_reference')) {
            return;
        }

        $this->releaseDuplicateReferences();
        $this->ensureUnique('provider_reference', 'payment_checkouts_provider_reference_unique', 'payment_checkouts_provider_reference_index');

        if (Schema::hasColumn(self::TABLE, 'order_id')) {
            $this->releaseDuplicateOrderLinks();
            $this->ensureUnique('order_id', 'payment_checkouts_order_id_unique');
        }
    }

    private function releaseDuplicateReferences(): void
    {
        DB::table(self::TABLE)->where('provider_reference', '')->update(['provider_reference' => null]);

        $duplicated = DB::table(self::TABLE)
            ->whereNotNull('provider_reference')
            ->groupBy('provider_reference')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('provider_reference');

        foreach ($duplicated as $reference) {
            $rows = DB::table(self::TABLE)
                ->where('provider_reference', $reference)
                ->orderByRaw('CASE WHEN order_id IS NULL THEN 1 ELSE 0 END')
                ->orderBy('id')
                ->get(['id', 'meta']);

            foreach ($rows->slice(1) as $row) {
                DB::table(self::TABLE)->where('id', $row->id)->update([
                    'provider_reference' => null,
                    'meta' => $this->withMeta($row->meta, 'duplicate_provider_reference', (string) $reference),
                ]);
            }
        }
    }

    private function releaseDuplicateOrderLinks(): void
    {
        $duplicated = DB::table(self::TABLE)
            ->whereNotNull('order_id')
            ->groupBy('order_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('order_id');

        foreach ($duplicated as $orderId) {
            $rows = DB::table(self::TABLE)->where('order_id', $orderId)->orderBy('id')->get(['id', 'meta']);
            foreach ($rows->slice(1) as $row) {
                DB::table(self::TABLE)->where('id', $row->id)->update([
                    'order_id' => null,
                    'meta' => $this->withMeta($row->meta, 'duplicate_order_id', (int) $orderId),
                ]);
            }
        }
    }

    private function ensureUnique(string $column, string $unique, ?string $plainIndex = null): void
    {
        $indexes = collect(Schema::getIndexes(self::TABLE));
        $hasUnique = $indexes->contains(fn (array $i) => ($i['unique'] ?? false) && ($i['columns'] ?? []) === [$column]);
        if ($hasUnique) {
            return;
        }

        try {
            Schema::table(self::TABLE, function (Blueprint $t) use ($indexes, $column, $unique, $plainIndex): void {
                if ($plainIndex !== null && $indexes->contains(fn (array $i) => ($i['name'] ?? '') === $plainIndex)) {
                    $t->dropIndex($plainIndex);
                }
                $t->unique($column, $unique);
            });
        } catch (\Throwable $e) {
            // Never block an upgrade: checkout still refuses reused references in code.
            Log::warning('Upgrade 1.1.0: could not add unique index on payment_checkouts.'.$column, ['error' => $e->getMessage()]);
        }
    }

    private function withMeta(mixed $meta, string $key, mixed $value): string
    {
        $decoded = is_string($meta) ? json_decode($meta, true) : null;
        $decoded = is_array($decoded) ? $decoded : [];
        $decoded[$key] = $value;

        return (string) json_encode($decoded);
    }
}
