<?php

namespace App\Console\Commands;

use App\Domain\Catalog\Services\ResponsiveImages;
use App\Domain\Settings\ObjectStorageSettings;
use App\Domain\Settings\ShopTools;
use Illuminate\Console\Command;
use Throwable;

/**
 * Backfill srcset copies (WebP, 320/640/1280/1920 px, never upscaled) for images that
 * shops uploaded before 1.1.0. Safe to run any time: files with an up-to-date manifest
 * are skipped, originals are never changed, and pages fall back to the original until
 * a copy exists.
 */
class OptimizeImagesCommand extends Command
{
    protected $signature = 'wento:images:optimize
        {--force : Rebuild copies even when they look up to date}
        {--theme : Also process bundled theme art under public/themes}
        {--dir=* : Media folders to scan (default: catalog, theme-media, editor, cms, marketplace)}';

    protected $description = 'Create light WebP srcset copies for product, category, brand, banner and CMS images (idempotent).';

    /** @var list<string> */
    protected const DEFAULT_DIRS = ['catalog', 'theme-media', 'editor', 'cms', 'marketplace'];

    public function handle(ResponsiveImages $images): int
    {
        if (! function_exists('imagewebp')) {
            $this->error('PHP GD with WebP support is required. Pages keep using the original images.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $dirs = array_values(array_filter(array_map('strval', (array) $this->option('dir')))) ?: self::DEFAULT_DIRS;
        $disk = ObjectStorageSettings::disk();
        $skipPattern = $this->derivativePattern();

        $seen = 0;
        $ready = 0;
        $failed = 0;
        foreach ($dirs as $dir) {
            $dir = trim(str_replace('\\', '/', $dir), '/');
            if ($dir === '' || str_contains($dir, '..')) {
                continue;
            }
            try {
                $files = $disk->allFiles($dir);
            } catch (Throwable) {
                continue;
            }
            foreach ($files as $file) {
                if (! ResponsiveImages::isRaster($file) || preg_match($skipPattern, $file)) {
                    continue;
                }
                $seen++;
                if ($images->generate($file, $force) !== null) {
                    $ready++;
                } else {
                    $failed++;
                    $this->line('  skipped (not a readable image or too large): '.$file, null, 'v');
                }
            }
        }
        $this->info("Media: {$seen} images, {$ready} with srcset copies, {$failed} skipped.");

        if ($this->option('theme')) {
            $root = public_path('themes');
            $themeSeen = 0;
            $themeReady = 0;
            if (is_dir($root)) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $entry) {
                    $path = str_replace('\\', '/', (string) $entry);
                    if (! $entry->isFile() || ! ResponsiveImages::isRaster($path) || preg_match($skipPattern, $path) || $entry->getSize() < 8 * 1024) {
                        continue;
                    }
                    $themeSeen++;
                    if ($images->generateFile($path, $force) !== null) {
                        $themeReady++;
                    }
                }
            }
            $this->info("Theme files: {$themeSeen} images, {$themeReady} with srcset copies.");
        }

        return self::SUCCESS;
    }

    /** Matches files this command or the sized-image tool wrote (never treat them as sources). */
    protected function derivativePattern(): string
    {
        $types = array_map(fn (array $type) => preg_quote((string) $type['id'], '#'), ShopTools::imageTypes());
        $types = $types === [] ? 'cart|home|medium|large|category' : implode('|', $types);

        return '#(-w\d+\.webp|-('.$types.')\.(webp|jpg))$#i';
    }
}
