<?php

namespace App\Domain\Theme;

use App\Domain\Settings\Models\FileChangeLog;
use App\Domain\Store\Models\Store;
use App\Domain\Theme\Models\Theme;
use FilesystemIterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

class ThemeInstaller
{
    /** @var list<string> */
    protected array $allowed = [
        'json', 'css', 'js', 'mjs', 'html', 'htm', 'txt', 'md', 'svg',
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'ico', 'woff', 'woff2', 'ttf', 'otf',
    ];

    /** @var list<string> */
    protected array $disallowedExtensions = [
        'jsx', 'tsx', 'ts', 'scss', 'sass', 'less', 'map', 'php', 'phtml', 'phar', 'sh', 'bat', 'exe',
    ];

    /**
     * Security: files a browser renders as a document. Published files under public/themes
     * are served straight from the shop's own origin, so an uploaded theme could plant a
     * page (or a scripted SVG) there and send staff a link to it. HTML is never published
     * (dist/index.html is only read on the server to find the entry scripts); merchant
     * theme SVGs are served by ThemeAssetController with a sandbox CSP instead.
     *
     * @var list<string>
     */
    public const NEVER_PUBLISHED = ['html', 'htm', 'xhtml', 'xml'];

    /** True while publishPublic() copies a theme shipped in themes/ (trusted, in git). */
    protected bool $publishingBundled = false;

    public function __construct(protected ThemeRegistry $themes) {}

    public function maxZipBytes(): int
    {
        $mb = max(1, (int) config('wento.themes.max_zip_mb', 50));

        return $mb * 1024 * 1024;
    }

    /**
     * Inspect a theme zip before installation for compatibility reporting.
     *
     * @return array<string, mixed>
     */
    public function inspectZip(UploadedFile $zip): array
    {
        $maxMb = max(1, (int) config('wento.themes.max_zip_mb', 50));
        if ($zip->getError() !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessages(['zip' => 'The zip could not be uploaded.']);
        }
        if ($zip->getSize() && $zip->getSize() > $this->maxZipBytes()) {
            throw ValidationException::withMessages(['zip' => "Theme zip must be {$maxMb} MB or smaller."]);
        }

        $archive = new ZipArchive();
        if ($archive->open($zip->getRealPath()) !== true) {
            throw ValidationException::withMessages(['zip' => 'That file is not a readable zip.']);
        }

        $tmp = storage_path('app/theme-uploads/'.uniqid('inspect_', true));
        File::ensureDirectoryExists($tmp);

        try {
            $this->extractSafe($archive, $tmp);
            $archive->close();
            $root = $this->locateRoot($tmp);
            $manifest = $this->themes->read($root, false);
            $errors = $this->validatePackage($manifest, $root);

            return [
                'compatible' => $errors === [],
                'errors' => $errors,
                'manifest' => $manifest->toArray(),
                'checksum' => hash_file('sha256', $zip->getRealPath()) ?: null,
            ];
        } finally {
            if (is_dir($tmp)) {
                File::deleteDirectory($tmp);
            }
        }
    }

    public function install(UploadedFile $zip): ThemeManifest
    {
        $maxMb = max(1, (int) config('wento.themes.max_zip_mb', 50));
        if ($zip->getError() !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessages(['zip' => 'The zip could not be uploaded.']);
        }
        if ($zip->getSize() && $zip->getSize() > $this->maxZipBytes()) {
            throw ValidationException::withMessages(['zip' => "Theme zip must be {$maxMb} MB or smaller."]);
        }

        $archive = new ZipArchive();
        $open = $archive->open($zip->getRealPath());
        if ($open !== true) {
            throw ValidationException::withMessages(['zip' => 'That file is not a readable zip.']);
        }

        $checksum = hash_file('sha256', $zip->getRealPath()) ?: null;
        $tmp = storage_path('app/theme-uploads/'.uniqid('theme_', true));
        File::ensureDirectoryExists($tmp);
        $backupDir = null;
        $dest = null;
        $previousVersion = null;
        $manifest = null;

        try {
            $this->extractSafe($archive, $tmp);
            $archive->close();
            $root = $this->locateRoot($tmp);
            $manifest = $this->themes->read($root, false);
            $errors = $this->validatePackage($manifest, $root);
            if ($errors !== []) {
                throw ValidationException::withMessages(['zip' => $errors[0], 'errors' => $errors]);
            }

            $dest = $this->themes->installedRoot().DIRECTORY_SEPARATOR.$manifest->name;
            $existing = $this->themes->get($manifest->name);
            if ($existing) {
                $previousVersion = $existing->version;
                $backupDir = storage_path('app/theme-backups/'.$manifest->name.'/'.$existing->version.'_'.time());
                File::ensureDirectoryExists(dirname($backupDir));
                File::copyDirectory($dest, $backupDir);
            }

            $this->themes->syncRecord(
                $manifest,
                status: Theme::STATUS_INSTALLING,
                checksum: $checksum,
                installSource: 'zip',
                previousVersion: $previousVersion,
                rollbackTarget: $backupDir,
            );

            if (is_dir($dest)) {
                File::deleteDirectory($dest);
            }
            File::ensureDirectoryExists(dirname($dest));
            File::moveDirectory($root, $dest, true);
            $this->publishPublic($manifest->name, true);

            $isActive = Store::query()->where('theme', $manifest->name)->exists();
            $this->themes->syncRecord(
                $manifest,
                status: $isActive ? Theme::STATUS_ACTIVE : Theme::STATUS_DISABLED,
                checksum: $checksum,
                installSource: 'zip',
                previousVersion: $previousVersion,
                rollbackTarget: $backupDir,
                errorLog: null,
            );

            FileChangeLog::record('theme.install', 'themes/'.$manifest->name);

            return $this->themes->get($manifest->name) ?? $manifest;
        } catch (\Throwable $e) {
            if ($backupDir && is_dir($backupDir) && $dest) {
                if (is_dir($dest)) {
                    File::deleteDirectory($dest);
                }
                File::copyDirectory($backupDir, $dest);
                if ($manifest) {
                    $this->publishPublic($manifest->name, true);
                }
            }
            if ($manifest) {
                $this->themes->syncRecord(
                    $manifest,
                    status: Theme::STATUS_FAILED,
                    checksum: $checksum,
                    installSource: 'zip',
                    previousVersion: $previousVersion,
                    rollbackTarget: $backupDir,
                    errorLog: $e->getMessage(),
                );
            }
            throw $e;
        } finally {
            if (is_dir($tmp)) {
                File::deleteDirectory($tmp);
            }
        }
    }

    public function rollback(string $code): ThemeManifest
    {
        $code = $this->themes->canonical($code);
        $record = $this->themes->record($code);
        if (! $record || ! $record->rollback_target || ! is_dir($record->rollback_target)) {
            throw ValidationException::withMessages(['theme' => 'No rollback backup is available for this theme.']);
        }

        $dest = $this->themes->installedRoot().DIRECTORY_SEPARATOR.$code;
        if (is_dir($dest)) {
            File::deleteDirectory($dest);
        }
        File::copyDirectory($record->rollback_target, $dest);
        $restored = $this->themes->read($dest, false);
        $this->publishPublic($code, true);

        $isActive = Store::query()->where('theme', $code)->exists();
        $this->themes->syncRecord(
            $restored,
            status: $isActive ? Theme::STATUS_ACTIVE : Theme::STATUS_DISABLED,
            installSource: $record->install_source,
            errorLog: null,
        );
        FileChangeLog::record('theme.rollback', 'themes/'.$code);

        return $restored;
    }

    /**
     * Remove public theme folders that no longer exist in bundled or installed themes.
     */
    public function pruneOrphanPublic(): int
    {
        $publicRoot = $this->themes->publicRoot();
        if (! is_dir($publicRoot)) {
            return 0;
        }
        $removed = 0;
        foreach (File::directories($publicRoot) as $dir) {
            $code = basename($dir);
            if (! $this->themes->exists($code)) {
                File::deleteDirectory($dir);
                $removed++;
            }
        }

        return $removed;
    }

    public function uninstall(string $code): void
    {
        $code = $this->themes->canonical($code);
        if ($this->themes->isBundled($code)) {
            throw ValidationException::withMessages(['theme' => 'A bundled theme cannot be deleted.']);
        }
        $path = $this->themes->installedRoot().DIRECTORY_SEPARATOR.$code;
        if (! is_dir($path)) {
            throw ValidationException::withMessages(['theme' => 'That theme is not installed.']);
        }
        File::deleteDirectory($path);
        $public = $this->themes->publicRoot().DIRECTORY_SEPARATOR.$code;
        if (is_dir($public)) {
            File::deleteDirectory($public);
        }
        Store::query()
            ->where('theme', $code)
            ->update(['theme' => ThemeRegistry::CLASSIC, 'theme_settings' => null]);
        FileChangeLog::record('theme.uninstall', 'themes/'.$code);
    }

    /**
     * Copy bundled/installed theme files into gitignored public/themes.
     *
     * force=false is incremental: missing or newer source files are copied, existing
     * matching files are left alone (merchant zips skip the ~60MB recopy).
     *
     * @return int Number of files written
     */
    public function publishPublic(string $code, bool $force = true): int
    {
        $theme = $this->themes->get($code);
        if (! $theme) {
            return 0;
        }
        $public = $this->themes->publicRoot().DIRECTORY_SEPARATOR.$theme->name;
        if ($force && is_dir($public)) {
            File::deleteDirectory($public);
        }
        File::ensureDirectoryExists($public);
        $this->publishingBundled = $this->themes->isBundled($theme->name);
        // Earlier versions published every file; remove document files left behind.
        $this->removeUnpublishable($public);

        $copied = 0;
        foreach (['assets', 'dist'] as $item) {
            $from = $theme->path.DIRECTORY_SEPARATOR.$item;
            if (is_dir($from)) {
                $copied += $this->syncDirectory($from, $public.DIRECTORY_SEPARATOR.$item);
            }
        }
        foreach (['preview.svg', 'preview.png', 'preview.webp', 'theme.json', 'settings_schema.json'] as $file) {
            $copied += $this->syncFile(
                $theme->path.DIRECTORY_SEPARATOR.$file,
                $public.DIRECTORY_SEPARATOR.$file
            );
        }
        foreach (array_merge($theme->css, $theme->js) as $rel) {
            $copied += $this->syncFile(
                $theme->path.DIRECTORY_SEPARATOR.$rel,
                $public.DIRECTORY_SEPARATOR.$rel
            );
        }

        return $copied;
    }

    /**
     * Publish every bundled theme under themes/ (Classic today).
     *
     * @return int Number of files written
     */
    public function publishBundled(bool $force = false): int
    {
        $copied = 0;
        $root = $this->themes->bundledRoot();
        if (! is_dir($root)) {
            return 0;
        }
        foreach (File::directories($root) as $dir) {
            if (! is_file($dir.DIRECTORY_SEPARATOR.'theme.json')) {
                continue;
            }
            $copied += $this->publishPublic(basename($dir), $force);
        }

        return $copied;
    }

    protected function syncDirectory(string $from, string $to): int
    {
        $copied = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            // Sourcemaps can embed full original sources — never publish them.
            if (str_ends_with(strtolower($file->getFilename()), '.map')) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen(rtrim($from, DIRECTORY_SEPARATOR)) + 1);
            $copied += $this->syncFile($file->getPathname(), $to.DIRECTORY_SEPARATOR.$rel);
        }

        return $copied;
    }

    /** Whether a file may be copied into public/themes for the theme being published. */
    public static function publishable(string $path, bool $bundled): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, self::NEVER_PUBLISHED, true)) {
            return false;
        }

        return $bundled || $ext !== 'svg';
    }

    protected function removeUnpublishable(string $public): void
    {
        if (! is_dir($public)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($public, FilesystemIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && ! self::publishable($file->getPathname(), $this->publishingBundled)) {
                @unlink($file->getPathname());
            }
        }
    }

    protected function syncFile(string $from, string $to): int
    {
        if (! is_file($from)) {
            return 0;
        }
        if (! self::publishable($from, $this->publishingBundled)) {
            return 0;
        }
        if (is_file($to)
            && filesize($from) === filesize($to)
            && (int) filemtime($from) <= (int) filemtime($to)) {
            return 0;
        }
        File::ensureDirectoryExists(dirname($to));
        File::copy($from, $to);
        @touch($to, (int) filemtime($from));

        return 1;
    }

    protected function extractSafe(ZipArchive $zip, string $tmp): void
    {
        $tmpReal = realpath($tmp) ?: $tmp;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (str_contains($name, '..') || str_starts_with($name, '/')) {
                throw ValidationException::withMessages(['zip' => 'The zip contains an unsafe path.']);
            }
            $lower = strtolower($name);
            if (str_contains($lower, 'node_modules/')) {
                throw ValidationException::withMessages(['zip' => 'Production theme zips must not include node_modules/. Build the theme first.']);
            }
            $base = basename($lower);
            if (str_starts_with($base, '.env')) {
                throw ValidationException::withMessages(['zip' => 'Production theme zips must not include .env files.']);
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext !== '' && in_array($ext, $this->disallowedExtensions, true)) {
                throw ValidationException::withMessages(['zip' => "Production theme zips must not include .{$ext} source or executable files. Include compiled dist/ assets instead."]);
            }
            if ($ext === '' || ! in_array($ext, $this->allowed, true)) {
                throw ValidationException::withMessages(['zip' => 'Theme zips may only include compiled static assets. Remove .'.$ext.' files.']);
            }
            $target = $tmp.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);
            $parent = dirname($target);
            File::ensureDirectoryExists($parent);
            $parentReal = realpath($parent) ?: $parent;
            if (! str_starts_with($parentReal, $tmpReal)) {
                throw ValidationException::withMessages(['zip' => 'The zip contains an unsafe path.']);
            }
            $contents = $zip->getFromIndex($i);
            if ($contents === false) {
                continue;
            }
            File::put($target, $contents);
        }
    }

    protected function locateRoot(string $tmp): string
    {
        if (is_file($tmp.DIRECTORY_SEPARATOR.'theme.json')) {
            return $tmp;
        }
        $dirs = File::directories($tmp);
        if (count($dirs) === 1 && is_file($dirs[0].DIRECTORY_SEPARATOR.'theme.json')) {
            return $dirs[0];
        }

        throw ValidationException::withMessages(['zip' => 'theme.json must sit at the zip root or inside a single folder.']);
    }

    /**
     * Validate manifest compatibility, parent dependency, route conflicts, and compiled assets.
     *
     * @return list<string>
     */
    protected function validatePackage(ThemeManifest $manifest, string $root): array
    {
        $installed = [];
        foreach ($this->themes->all() as $item) {
            $installed[$item->name] = $item;
        }

        $errors = $manifest->compatibilityErrors((string) config('wento.version', '1.0.0'), $installed);
        $errors = [...$errors, ...app(ThemeRouteRegistry::class)->conflicts($manifest->routes)];

        if ($manifest->parent) {
            if ($manifest->parent === $manifest->name) {
                $errors[] = 'A theme cannot parent itself.';
            } elseif (! $this->themes->exists($manifest->parent)) {
                $errors[] = "Parent theme '{$manifest->parent}' is not installed.";
            }
        }

        if ($manifest->engine === 'spa-dist' && ! $manifest->isChild()) {
            $hasJs = $manifest->js !== [];
            $hasIndex = is_file($root.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'index.html');
            $hasManifest = $manifest->assetManifest && is_file($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $manifest->assetManifest));
            if (! $hasJs && ! $hasIndex && ! $hasManifest) {
                $errors[] = 'A compiled spa-dist theme must include dist/manifest.json, dist/index.html, or assets.js in theme.json.';
            }
        }

        foreach (array_merge($manifest->css, $manifest->js) as $rel) {
            if (! is_file($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel))) {
                $errors[] = "Declared asset '{$rel}' in theme.json is missing from the zip.";
            }
        }

        return $errors;
    }

    protected function assertParent(ThemeManifest $manifest): void
    {
        if (! $manifest->parent) {
            return;
        }
        if ($manifest->parent === $manifest->name) {
            throw ValidationException::withMessages(['zip' => 'A theme cannot parent itself.']);
        }
        if (! $this->themes->exists($manifest->parent)) {
            throw ValidationException::withMessages(['zip' => 'Parent theme '.$manifest->parent.' is not installed.']);
        }
    }

    protected function assertEngine(ThemeManifest $manifest, string $root): void
    {
        if ($manifest->engine !== 'spa-dist') {
            return;
        }
        $hasJs = $manifest->js !== [];
        $hasIndex = is_file($root.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'index.html');
        if (! $hasJs && ! $hasIndex) {
            throw ValidationException::withMessages(['zip' => 'A full override theme must include dist/index.html or assets.js in theme.json.']);
        }
    }
}
