<?php

namespace Database\Upgrades;

use App\Casts\EncryptedSecret;
use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema for the 1.1.0 security fixes on shops that upgrade instead of
 * installing fresh (release ZIPs do not ship database/migrations):
 * - two-factor seeds are encrypted at rest, so the column must hold ciphertext;
 * - TOTP codes are single-use (last accepted time step per account);
 * - automations run with their author's rights.
 * Idempotent: every step checks the current state first.
 */
final class V1_1_0_SecurityHardeningSchema implements UpgradePatch
{
    private const TOTP_TABLES = ['admins', 'customers'];

    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Encrypt two-factor secrets, make TOTP codes single-use and record automation authors.';
    }

    public function up(): void
    {
        foreach (self::TOTP_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (Schema::hasColumn($table, 'totp_secret')) {
                Schema::table($table, function (Blueprint $t): void {
                    $t->text('totp_secret')->nullable()->change();
                });
                $this->encryptTotpSecrets($table);
            }
            if (! Schema::hasColumn($table, 'totp_last_step')) {
                Schema::table($table, function (Blueprint $t): void {
                    $t->unsignedBigInteger('totp_last_step')->nullable();
                });
            }
        }

        if (Schema::hasTable('automations') && ! Schema::hasColumn('automations', 'author_admin_id')) {
            Schema::table('automations', function (Blueprint $t): void {
                $t->unsignedBigInteger('author_admin_id')->nullable()->index();
            });
        }
    }

    private function encryptTotpSecrets(string $table): void
    {
        DB::table($table)
            ->whereNotNull('totp_secret')
            ->where('totp_secret', '!=', '')
            ->orderBy('id')
            ->select(['id', 'totp_secret'])
            ->chunkById(500, function ($rows) use ($table): void {
                foreach ($rows as $row) {
                    $stored = (string) $row->totp_secret;
                    if (EncryptedSecret::decryptOrPlain($stored) !== $stored) {
                        continue; // already encrypted
                    }
                    DB::table($table)->where('id', $row->id)
                        ->update(['totp_secret' => Crypt::encryptString($stored)]);
                }
            });
    }
}
