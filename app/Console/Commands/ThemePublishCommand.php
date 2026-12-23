<?php

namespace App\Console\Commands;

use App\Domain\Theme\ThemeInstaller;
use App\Domain\Theme\ThemeRegistry;
use Illuminate\Console\Command;

class ThemePublishCommand extends Command
{
    protected $signature = 'wento:theme-publish
                            {theme? : Theme folder name (default: all bundled themes)}
                            {--force : Delete public/themes/{name} and copy everything again}
                            {--prune : Remove orphan directories in public/themes}';

    protected $description = 'Validate and publish themes into public/themes so the storefront can serve compiled assets';

    public function handle(ThemeInstaller $installer, ThemeRegistry $registry): int
    {
        $force = (bool) $this->option('force');
        $name = $this->argument('theme');

        if (is_string($name) && $name !== '') {
            $errors = $registry->healthCheck($name);
            if ($errors !== []) {
                foreach ($errors as $error) {
                    $this->error($error);
                }

                return self::FAILURE;
            }
            $copied = $installer->publishPublic($name, $force);
        } else {
            $copied = $installer->publishBundled($force);
        }

        if ($this->option('prune')) {
            $pruned = $installer->pruneOrphanPublic();
            if ($pruned > 0) {
                $this->info("Pruned {$pruned} orphan public theme director".($pruned === 1 ? 'y' : 'ies').'.');
            }
        }

        if ($copied === 0) {
            $this->line('Theme public copy is already up to date.');
        } else {
            $this->info('Copied '.$copied.' theme file'.($copied === 1 ? '' : 's').' into public/themes.');
        }

        return self::SUCCESS;
    }
}
