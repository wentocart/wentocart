<?php

namespace App\Console\Commands;

use App\Domain\Customer\Models\Customer;
use App\Domain\Security\SessionRevoker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Before 1.1.0, customers created by CSV import or by "new customer" on an admin
 * order were given the password "password". Anyone who knew such a customer's
 * email could sign in as them. This finds those accounts and replaces the
 * password with a random one (the customer uses "Forgot password" to choose one),
 * signs them out everywhere and revokes their API tokens.
 */
class ResetDefaultCustomerPasswordsCommand extends Command
{
    protected $signature = 'wento:security:reset-default-passwords {--dry-run : Only count affected customers}';

    protected $description = 'Replace the default "password" password given to imported customers before 1.1.0.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $found = 0;

        Customer::query()
            ->select(['id', 'password'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($dry, &$found): void {
                foreach ($rows as $row) {
                    $hash = (string) $row->getRawOriginal('password');
                    if ($hash === '' || ! Hash::check('password', $hash)) {
                        continue;
                    }
                    $found++;
                    if ($dry) {
                        continue;
                    }
                    DB::table('customers')->where('id', $row->id)->update([
                        'password' => Hash::make(Str::password(32)),
                        'remember_token' => Str::random(60),
                    ]);
                    SessionRevoker::revokeOthers('customer', $row->id);
                }
            });

        $this->info($dry
            ? "{$found} customer(s) still have the default password."
            : "Reset {$found} customer password(s). Affected customers sign in again with \"Forgot password\".");

        return self::SUCCESS;
    }
}
