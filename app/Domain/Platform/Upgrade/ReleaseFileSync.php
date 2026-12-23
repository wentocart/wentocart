<?php

namespace App\Domain\Platform\Upgrade;

use Illuminate\Support\Facades\File;

/**
 * Puts an unpacked release over a live shop.
 *
 * Code folders are mirrored: new and changed files are copied and files the release no longer has are
 * removed, so a class or script deleted upstream does not linger. That includes vendor/, because a release
 * may update libraries for security fixes. Shop data is never touched: .env, storage/, bootstrap/cache/,
 * config/admin-path.php, public/storage, installed extensions (except the bundled Stripe and PayPal, which the
 * release ships), child themes and plugin packs.
 */
final class ReleaseFileSync
{
    /** Mirrored: copy everything, then delete what the release does not have. */
    public const MIRROR = [
        'app',
        'bootstrap',
        'database',
        'resources',
        'routes',
        'setup',
        'storefront',
        'vendor',
        'public/build',
        'themes/classic',
        'extensions/weblytic/wtsstripe',
        'extensions/weblytic/wtspaypal',
    ];

    /** Copied without deleting anything: these folders also hold files the shop or other releases made. */
    public const COPY = ['public', 'config', 'scripts'];

    /** Never written or deleted, wherever they appear. */
    public const KEEP = [
        '.env',
        'storage',
        'bootstrap/cache',
        'config/admin-path.php',
        'public/storage',
        'plugin-packs',
    ];

    /** Release folders whose top-level files (index.php guards, README) are copied too. */
    private const TOP_FILES_OF = ['extensions', 'extensions/weblytic', 'themes'];

    /**
     * @return array{copied: int, deleted: int}
     */
    public function sync(string $releaseRoot, string $shopRoot): array
    {
        $releaseRoot = rtrim(str_replace('\\', '/', $releaseRoot), '/');
        $shopRoot = rtrim(str_replace('\\', '/', $shopRoot), '/');
        $report = ['copied' => 0, 'deleted' => 0];

        foreach (self::MIRROR as $dir) {
            if (is_dir($releaseRoot.'/'.$dir)) {
                $this->copyTree($releaseRoot, $shopRoot, $dir, $report);
                $this->deleteMissing($releaseRoot, $shopRoot, $dir, $report);
            }
        }
        foreach (self::COPY as $dir) {
            if (is_dir($releaseRoot.'/'.$dir)) {
                $this->copyTree($releaseRoot, $shopRoot, $dir, $report);
            }
        }
        foreach (array_merge([''], self::TOP_FILES_OF) as $dir) {
            if (! is_dir($releaseRoot.($dir === '' ? '' : '/'.$dir))) {
                continue;
            }
            foreach (File::files($releaseRoot.($dir === '' ? '' : '/'.$dir)) as $file) {
                $relative = ltrim($dir.'/'.$file->getFilename(), '/');
                if (! $this->kept($relative) && ! str_starts_with($file->getFilename(), '.env') && $file->getFilename() !== '.gitignore') {
                    $this->copyFile($file->getPathname(), $shopRoot.'/'.$relative, $report);
                }
            }
        }

        return $report;
    }

    public function kept(string $relative): bool
    {
        $relative = trim(str_replace('\\', '/', $relative), '/');
        // A SQLite shop keeps its database file under database/.
        if (str_starts_with($relative, 'database/') && preg_match('/\.sqlite(-journal|-wal|-shm)?$/', $relative)) {
            return true;
        }
        foreach (self::KEEP as $keep) {
            if ($relative === $keep || str_starts_with($relative, $keep.'/')) {
                return true;
            }
        }

        return false;
    }

    /** Mirrored folders nested inside $dir are handled on their own, so a COPY folder never deletes from them. */
    private function copyTree(string $releaseRoot, string $shopRoot, string $dir, array &$report): void
    {
        foreach (File::allFiles($releaseRoot.'/'.$dir, true) as $file) {
            $relative = $dir.'/'.str_replace('\\', '/', $file->getRelativePathname());
            if (! $this->kept($relative)) {
                $this->copyFile($file->getPathname(), $shopRoot.'/'.$relative, $report);
            }
        }
    }

    private function deleteMissing(string $releaseRoot, string $shopRoot, string $dir, array &$report): void
    {
        if (! is_dir($shopRoot.'/'.$dir)) {
            return;
        }
        foreach (File::allFiles($shopRoot.'/'.$dir, true) as $file) {
            $relative = $dir.'/'.str_replace('\\', '/', $file->getRelativePathname());
            if (! $this->kept($relative) && ! is_file($releaseRoot.'/'.$relative)) {
                File::delete($file->getPathname());
                $report['deleted']++;
            }
        }
    }

    private function copyFile(string $from, string $to, array &$report): void
    {
        if (is_file($to) && filesize($to) === filesize($from) && hash_file('sha256', $to) === hash_file('sha256', $from)) {
            return;
        }
        File::ensureDirectoryExists(dirname($to));
        File::copy($from, $to);
        $report['copied']++;
    }
}
