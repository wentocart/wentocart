<?php

namespace App\Console\Commands;

use App\Domain\Plugin\BundledPaymentExtensions;
use Illuminate\Console\Command;

/**
 * New shops get Stripe and PayPal during install. Existing shops (or shops that removed them)
 * can add them with this command. Neither appears at checkout until its keys are saved.
 */
class InstallBundledPaymentsCommand extends Command
{
    protected $signature = 'wento:payments:install-bundled';

    protected $description = 'Install and enable the bundled Stripe and PayPal extensions (hidden at checkout until keys are saved).';

    public function handle(BundledPaymentExtensions $bundled): int
    {
        $done = $bundled->installAll(fn (string $line) => $this->line($line));
        $this->info($done === [] ? 'Nothing to install (extensions not found on disk).' : 'Ready: '.implode(', ', $done));

        return self::SUCCESS;
    }
}
