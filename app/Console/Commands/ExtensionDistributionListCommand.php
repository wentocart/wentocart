<?php

namespace App\Console\Commands;

use App\Domain\Plugin\Distribution\ExtensionDistribution;
use Illuminate\Console\Command;

class ExtensionDistributionListCommand extends Command
{
    protected $signature = 'wento:extensions:distribution {--fresh : Rebuild instead of using the cached list}';

    protected $description = 'Show which extension products this shop publishes for one-click install (WENTO_MARKETPLACE_DISTRIBUTE).';

    public function handle(ExtensionDistribution $distribution): int
    {
        if ($this->option('fresh')) {
            $distribution->forget();
        }
        $rows = $distribution->catalog();
        $this->table(
            ['Extension', 'Version', 'Free (one-click)', 'Product', 'Size'],
            array_map(fn (array $r) => [
                $r['id'],
                $r['version'],
                $r['free'] ? 'yes' : 'no (paid)',
                '#'.$r['product_id'].' '.$r['sku'],
                $r['size'] ? round($r['size'] / 1024).' KB' : '-',
            ], $rows),
        );
        $this->line(count($rows).' extension(s) found. Publishing is '.(ExtensionDistribution::enabled() ? 'ON' : 'OFF (set WENTO_MARKETPLACE_DISTRIBUTE=true)').'.');

        return self::SUCCESS;
    }
}
