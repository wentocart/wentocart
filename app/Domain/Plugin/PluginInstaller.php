<?php

namespace App\Domain\Plugin;

use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Settings\Models\FileChangeLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

class PluginInstaller
{
    public function __construct(
        protected PluginRegistry $registry,
        protected SecurityScanner $scanner,
        protected StructureValidator $structure,
        protected CompatibilityChecker $compatibility,
        protected DependencyResolver $dependencies,
    ) {}

    /**
     * Register an on-disk extension under extensions/{vendor}/{name} (no second copy).
     */
    public function installFromSource(string $vendor, string $name): PluginManifest
    {
        $src = app(LocalExtensionCatalog::class)->sourcePath($vendor, $name);
        $manifest = $this->registry->read($src, false);
        if ($manifest->type !== 'safe' && ! CertifiedApps::mayInstall($manifest)) {
            throw ValidationException::withMessages([
                'app' => 'Only Safe extensions, scanned payment/shipping driver zips, or APP_KEY-signed certified zips can be installed from the catalog.',
            ]);
        }

        if (InstalledPlugin::query()->where('vendor', $manifest->vendor)->where('name', $manifest->name)->exists()) {
            throw ValidationException::withMessages([
                'app' => $manifest->displayName.' is already installed.',
            ]);
        }

        $this->compatibility->assertCompatible($manifest);
        $this->dependencies->assertInstallable($manifest);
        $this->structure->assertStandardTree($src, $manifest);
        $this->scanner->assertSafeTree($src, $manifest);
        $this->assertActorMayInstallCode($manifest, $src, upload: false);

        $this->persistNew($manifest, null);
        FileChangeLog::record('app.install', 'extensions/'.$manifest->id());

        return $this->registry->find($manifest->vendor, $manifest->name) ?? $manifest;
    }

    public function install(UploadedFile $zip): PluginManifest
    {
        [$manifest, $extractedRoot, $cleanup] = $this->unpackAndValidate($zip, forUpdate: false);

        try {
            $this->assertActorMayInstallCode($manifest, $extractedRoot, upload: true);
            $this->compatibility->assertCompatible($manifest);
            $this->dependencies->assertInstallable($manifest);

            $dest = $this->destPath($manifest->vendor, $manifest->name);
            if (is_dir($dest)) {
                File::deleteDirectory($dest);
            }
            File::ensureDirectoryExists(dirname($dest));
            File::moveDirectory($extractedRoot, $dest, true);

            $final = $this->persistNew($this->registry->read($dest, false), $dest);
            FileChangeLog::record('app.install', 'extensions/'.$final->id());

            return $this->registry->find($final->vendor, $final->name) ?? $final;
        } finally {
            $cleanup();
        }
    }

    /**
     * Install Extension upload flow:
     * - not installed → install (enabled)
     * - same/older → friendly no-op
     * - newer → stage zip; admin clicks Upgrade to apply
     *
     * @return array{action: 'install'|'staged'|'noop', manifest: PluginManifest, pending_version?: string}
     */
    public function receiveUpload(UploadedFile $zip): array
    {
        [$manifest, $extractedRoot, $cleanup] = $this->unpackAndValidate($zip, forUpdate: true);
        try {
            // Covers new installs and staged upgrades: a staged zip is applied later by anyone with apps.manage.
            $this->assertActorMayInstallCode($manifest, $extractedRoot, upload: true);
        } finally {
            $cleanup();
        }

        $existing = InstalledPlugin::query()
            ->where('vendor', $manifest->vendor)
            ->where('name', $manifest->name)
            ->first();

        if (! $existing) {
            return ['action' => 'install', 'manifest' => $this->install($zip)];
        }

        if (version_compare((string) $manifest->version, (string) $existing->version, '<=')) {
            return ['action' => 'noop', 'manifest' => $this->registry->find($existing->vendor, $existing->name) ?? $manifest];
        }

        $this->stageZip($zip, $manifest);

        return [
            'action' => 'staged',
            'manifest' => $this->registry->find($existing->vendor, $existing->name) ?? $manifest,
            'pending_version' => (string) $manifest->version,
        ];
    }

    /**
     * @deprecated Use receiveUpload()
     *
     * @return array{manifest: PluginManifest, action: 'install'|'upgrade'|'staged'|'noop'}
     */
    public function installOrUpgrade(UploadedFile $zip): array
    {
        $result = $this->receiveUpload($zip);

        return ['manifest' => $result['manifest'], 'action' => $result['action']];
    }

    /**
     * @return array{version: string, display_name: string, staged_at: string, new_capabilities: list<string>}|null
     */
    public function pendingStage(string $vendor, string $name): ?array
    {
        $metaPath = $this->stageDir($vendor, $name).DIRECTORY_SEPARATOR.'meta.json';
        $zipPath = $this->stageDir($vendor, $name).DIRECTORY_SEPARATOR.'package.zip';
        if (! is_file($metaPath) || ! is_file($zipPath)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (! is_array($meta) || empty($meta['version'])) {
            return null;
        }

        $installed = InstalledPlugin::query()->where('vendor', strtolower($vendor))->where('name', strtolower($name))->value('capabilities');
        $staged = array_values(array_filter((array) ($meta['capabilities'] ?? []), 'is_string'));

        return [
            'version' => (string) $meta['version'],
            'display_name' => (string) ($meta['display_name'] ?? $vendor.'/'.$name),
            'staged_at' => (string) ($meta['staged_at'] ?? ''),
            // Older stages have no capability list: the upgrade then re-reads the zip and still asks.
            'new_capabilities' => array_values(array_diff($staged, is_array($installed) ? $installed : [])),
        ];
    }

    /**
     * @param  list<string>  $approvedCapabilities  New capabilities the admin agreed to when clicking Upgrade
     */
    public function applyStagedUpgrade(string $vendor, string $name, array $approvedCapabilities = []): PluginManifest
    {
        $zip = $this->stagedUploadedFile($vendor, $name);
        try {
            $manifest = $this->update($zip, $vendor, $name, $approvedCapabilities);
            $this->clearStage($vendor, $name);

            return $manifest;
        } finally {
            // staged copy stays until clearStage; temp UploadedFile path is the staged zip itself — do not unlink
        }
    }

    /**
     * Wipe settings (uninstall) then reinstall from staged zip if present, else from on-disk files. Enabled after.
     */
    public function reset(string $vendor, string $name): PluginManifest
    {
        $vendor = strtolower($vendor);
        $name = strtolower($name);
        $staged = $this->pendingStage($vendor, $name);
        $zip = $staged ? $this->stagedUploadedFile($vendor, $name) : null;

        $this->uninstall($vendor, $name);

        if ($zip) {
            try {
                // Treat as fresh install from staged package
                [$manifest, $extractedRoot, $cleanup] = $this->unpackAndValidate($zip, forUpdate: false);
                try {
                    $this->compatibility->assertCompatible($manifest);
                    $this->dependencies->assertInstallable($manifest);
                    $dest = $this->destPath($manifest->vendor, $manifest->name);
                    if (is_dir($dest)) {
                        File::deleteDirectory($dest);
                    }
                    File::ensureDirectoryExists(dirname($dest));
                    File::moveDirectory($extractedRoot, $dest, true);
                    $final = $this->persistNew($this->registry->read($dest, false), $dest);
                    FileChangeLog::record('app.reset', 'extensions/'.$final->id());
                    $this->clearStage($vendor, $name);

                    return $this->registry->find($final->vendor, $final->name) ?? $final;
                } finally {
                    $cleanup();
                }
            } catch (Throwable $e) {
                throw $e;
            }
        }

        $manifest = $this->installFromSource($vendor, $name);
        FileChangeLog::record('app.reset', 'extensions/'.$manifest->id());

        return $manifest;
    }

    protected function stageDir(string $vendor, string $name): string
    {
        return storage_path('app/extension-stages/'.strtolower($vendor).'/'.strtolower($name));
    }

    protected function stageZip(UploadedFile $zip, PluginManifest $manifest): void
    {
        $dir = $this->stageDir($manifest->vendor, $manifest->name);
        File::ensureDirectoryExists($dir);
        $dest = $dir.DIRECTORY_SEPARATOR.'package.zip';
        if (is_file($dest)) {
            @unlink($dest);
        }
        // Prefer copy — UploadedFile may be cleaned by PHP after the request.
        if (! @copy((string) $zip->getRealPath(), $dest)) {
            File::put($dest, (string) file_get_contents((string) $zip->getRealPath()));
        }
        File::put($dir.DIRECTORY_SEPARATOR.'meta.json', json_encode([
            'vendor' => $manifest->vendor,
            'name' => $manifest->name,
            'version' => $manifest->version,
            'display_name' => $manifest->displayName,
            'capabilities' => $manifest->capabilities,
            'staged_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));
    }

    protected function stagedUploadedFile(string $vendor, string $name): UploadedFile
    {
        $path = $this->stageDir($vendor, $name).DIRECTORY_SEPARATOR.'package.zip';
        if (! is_file($path)) {
            throw ValidationException::withMessages([
                'app' => 'No staged upgrade package. Upload a newer zip via Install Extension first.',
            ]);
        }

        return new UploadedFile($path, basename($path), 'application/zip', null, true);
    }

    public function clearStage(string $vendor, string $name): void
    {
        $dir = $this->stageDir($vendor, $name);
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }
    }

    /**
     * @param  list<string>  $approvedCapabilities  Capabilities the update adds that the admin approved
     */
    public function update(UploadedFile $zip, ?string $expectedVendor = null, ?string $expectedName = null, array $approvedCapabilities = []): PluginManifest
    {
        [$manifest, $extractedRoot, $cleanup] = $this->unpackAndValidate($zip, forUpdate: true);

        if ($expectedVendor !== null && $expectedName !== null) {
            if ($manifest->vendor !== strtolower($expectedVendor) || $manifest->name !== strtolower($expectedName)) {
                $cleanup();
                throw ValidationException::withMessages([
                    'zip' => 'Zip identity '.$manifest->id().' does not match '.$expectedVendor.'/'.$expectedName.'.',
                ]);
            }
        }

        $existing = InstalledPlugin::query()
            ->where('vendor', $manifest->vendor)
            ->where('name', $manifest->name)
            ->first();
        if (! $existing) {
            $cleanup();
            throw ValidationException::withMessages([
                'zip' => 'Extension '.$manifest->id().' is not installed. Install it first.',
            ]);
        }

        // An update may not quietly gain powers: every new capability needs the admin's approval.
        $added = array_values(array_diff($manifest->capabilities, (array) ($existing->capabilities ?? [])));
        $unapproved = array_values(array_diff($added, $approvedCapabilities));
        if ($unapproved !== []) {
            $cleanup();
            throw ValidationException::withMessages([
                'zip' => 'This update asks for new permissions: '.implode(', ', $unapproved).'. Approve them to upgrade.',
                'capabilities' => $unapproved,
            ]);
        }

        $dest = $this->destPath($manifest->vendor, $manifest->name);
        $backup = null;
        $previousEnabled = (bool) $existing->is_enabled;
        $previousMeta = $existing->only([
            'display_name', 'version', 'author', 'description', 'type',
            'capabilities', 'hooks', 'path', 'checksum', 'health_status', 'last_error',
        ]);

        try {
            $this->compatibility->assertCompatible($manifest);
            $map = $this->dependencies->installedMap();
            $map[$manifest->id()] = [
                'version' => $manifest->version,
                'enabled' => $previousEnabled,
            ];
            $errors = $this->dependencies->validateForInstallOrUpdate($manifest, $map);
            if ($errors !== []) {
                throw ValidationException::withMessages(['zip' => $errors[0], 'dependencies' => $errors]);
            }

            $backup = $this->backup($manifest->vendor, $manifest->name, (string) $existing->version);
            if (is_dir($dest)) {
                File::deleteDirectory($dest);
            }
            File::ensureDirectoryExists(dirname($dest));
            File::moveDirectory($extractedRoot, $dest, true);

            try {
                // Reading the new manifest and syncing its tables can fail too, so they sit inside the rollback.
                $final = $this->registry->read($dest, false);
                $row = $this->persist($final, false, enabled: $previousEnabled);
                $this->setHealth($row, 'ok', null);
                PluginKernel::reset();
                app(PluginKernel::class)->boot();
                if ($previousEnabled) {
                    $row->refresh();
                    if (($row->health_status ?? null) === 'error') {
                        throw new \RuntimeException($row->last_error ?: 'Extension failed to boot after update.');
                    }
                }
            } catch (Throwable $e) {
                $this->restore($backup, $dest);
                try {
                    $restored = $this->registry->read($dest, false);
                    $this->persist($restored, false, enabled: $previousEnabled);
                } catch (Throwable) {
                    $existing->fill($previousMeta)->save();
                }
                PluginKernel::reset();
                $reason = $e instanceof ValidationException
                    ? (string) (collect($e->errors())->flatten()->first() ?: $e->getMessage())
                    : $e->getMessage();
                $failed = InstalledPlugin::query()
                    ->where('vendor', $manifest->vendor)
                    ->where('name', $manifest->name)
                    ->first();
                if ($failed) {
                    $this->setHealth($failed, 'error', 'Update failed and was rolled back: '.$reason);
                }
                throw ValidationException::withMessages([
                    'zip' => 'Update failed. Previous version was restored. '.$reason,
                ]);
            }

            FileChangeLog::record('app.update', 'extensions/'.$final->id());
            if (version_compare((string) ($previousMeta['version'] ?? ''), $final->version, '!=')) {
                \App\Domain\Plugin\Support\ExtensionLifecycle::scheduleUpgraded($final, (string) ($previousMeta['version'] ?? ''));
            }

            return $this->registry->find($final->vendor, $final->name) ?? $final;
        } finally {
            $cleanup();
        }
    }

    /**
     * Refresh an installed extension that ships inside WentoCart itself (Stripe, PayPal) after the platform
     * upgrade replaced its files: record the new version, permissions and hooks. The platform upgrade is the
     * merchant's approval, but the tree still passes every check a fresh install does.
     * Returns true when the record changed.
     */
    public function refreshShippedFromSource(string $vendor, string $name): bool
    {
        $existing = InstalledPlugin::query()->where('vendor', strtolower($vendor))->where('name', strtolower($name))->first();
        if (! $existing) {
            return false;
        }
        $src = app(LocalExtensionCatalog::class)->sourcePath($vendor, $name);
        $manifest = $this->registry->read($src, false);
        $same = (string) $existing->version === $manifest->version
            && array_values((array) $existing->capabilities) === array_values($manifest->capabilities)
            && array_values((array) $existing->hooks) === array_values($manifest->hooks);
        if ($same) {
            return false;
        }
        if ($manifest->type !== 'safe' && ! CertifiedApps::mayInstall($manifest)) {
            throw ValidationException::withMessages(['app' => $manifest->displayName.' could not be verified.']);
        }
        $this->compatibility->assertCompatible($manifest);
        $this->structure->assertStandardTree($src, $manifest);
        $this->scanner->assertSafeTree($src, $manifest);

        $this->persist($manifest, false, (bool) $existing->is_enabled);
        FileChangeLog::record('app.update', 'extensions/'.$manifest->id());

        return true;
    }

    public function persist(PluginManifest $manifest, bool $bundled, bool $enabled): InstalledPlugin
    {
        try {
            ExtensionTables::assertNoCollision($manifest);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['zip' => $e->getMessage()]);
        }
        ExtensionTables::sync($manifest);

        return InstalledPlugin::query()->updateOrCreate(
            ['vendor' => $manifest->vendor, 'name' => $manifest->name],
            [
                'display_name' => $manifest->displayName,
                'version' => $manifest->version,
                'author' => $manifest->author,
                'description' => $manifest->description,
                'type' => $manifest->type,
                'capabilities' => $manifest->capabilities,
                'hooks' => $manifest->hooks,
                'is_bundled' => false,
                'is_enabled' => $enabled,
                'path' => $manifest->path,
                'checksum' => is_file($manifest->path.'/app.json') ? hash_file('sha256', $manifest->path.'/app.json') : null,
            ]
        );
    }

    /**
     * Unregister from the shop; keep files on disk so Install can run again.
     */
    public function uninstall(string $vendor, string $name): void
    {
        $this->dependencies->assertRemovable($vendor, $name);

        $row = InstalledPlugin::query()->where('vendor', $vendor)->where('name', $name)->first();
        if ($row) {
            \App\Domain\Plugin\Support\ExtensionRuntime::forgetMethods($row);
        }

        if ($row && ($lifecycleManifest = $this->registry->find($vendor, $name))) {
            \App\Domain\Plugin\Support\ExtensionLifecycle::uninstalling($lifecycleManifest);
        }
        if ($row) {
            ExtensionTables::drop($vendor, $name, ExtensionTables::suffixesFromPath((string) $row->path));
        }
        $row?->settings()->delete();
        $row?->delete();
        $this->forgetStoredData($vendor, $name);
        FileChangeLog::record('app.uninstall', 'extensions/'.$vendor.'/'.$name);
    }

    /**
     * Register a newly placed extension. If its tables or row cannot be created, undo what this attempt made:
     * tables it created, the row, and (for an uploaded zip) the files moved into $placedDir.
     */
    protected function persistNew(PluginManifest $manifest, ?string $placedDir): PluginManifest
    {
        $tablesBefore = array_filter(
            array_keys($manifest->tables),
            fn (string $suffix) => Schema::hasTable(ExtensionTables::physicalName($manifest->vendor, $manifest->name, $suffix))
        );
        try {
            $this->persist($manifest, false, enabled: true);
            \App\Domain\Plugin\Support\ExtensionLifecycle::installed($manifest);

            return $manifest;
        } catch (Throwable $e) {
            ExtensionTables::drop($manifest->vendor, $manifest->name, array_values(array_diff(array_keys($manifest->tables), $tablesBefore)));
            InstalledPlugin::query()->where('vendor', $manifest->vendor)->where('name', $manifest->name)->delete();
            if ($placedDir !== null && is_dir($placedDir)) {
                File::deleteDirectory($placedDir);
                $this->pruneEmptyVendorDirectory($manifest->vendor);
            }
            if ($e instanceof ValidationException) {
                throw $e;
            }
            throw ValidationException::withMessages(['zip' => 'Install failed and was undone: '.$e->getMessage()]);
        }
    }

    /** Meta rows, migration records, uploaded files and any staged upgrade the extension left behind. */
    protected function forgetStoredData(string $vendor, string $name): void
    {
        $id = strtolower($vendor).'/'.strtolower($name);
        foreach (['extension_meta', 'extension_migrations'] as $table) {
            if (Schema::hasTable($table)) {
                \Illuminate\Support\Facades\DB::table($table)->where('extension', $id)->delete();
            }
        }
        $folder = \App\Domain\Plugin\Support\ExtensionUpload::directory($vendor, $name);
        foreach (['public', 'local'] as $disk) {
            try {
                \Illuminate\Support\Facades\Storage::disk($disk)->deleteDirectory($folder);
            } catch (Throwable) {
                // A missing or read-only disk must not block the uninstall.
            }
        }
        $this->clearStage($vendor, $name);
    }

    /**
     * Uninstall if needed, then remove extensions/{vendor}/{name} from disk.
     */
    public function deleteFromDisk(string $vendor, string $name): void
    {
        $vendor = strtolower($vendor);
        $name = strtolower($name);
        if (! ExtensionSlug::isValid($vendor) || ! ExtensionSlug::isValid($name)) {
            throw ValidationException::withMessages(['app' => 'Use vendor/name letter/hyphen slugs.']);
        }

        if (InstalledPlugin::query()->where('vendor', $vendor)->where('name', $name)->exists()) {
            $this->uninstall($vendor, $name);
        }

        $path = $this->destPath($vendor, $name);
        $root = realpath($this->registry->root());
        $real = realpath($path);
        if ($real && $root && str_starts_with($real, $root) && is_dir($real)) {
            File::deleteDirectory($real);
            FileChangeLog::record('app.delete', 'extensions/'.$vendor.'/'.$name);
        }

        $this->pruneEmptyVendorDirectory($vendor);
    }

    /**
     * Remove extensions/{vendor} when no extensions remain under that vendor.
     */
    protected function pruneEmptyVendorDirectory(string $vendor): void
    {
        $vendor = strtolower($vendor);
        if (! ExtensionSlug::isValid($vendor)) {
            return;
        }

        $root = realpath($this->registry->root());
        $vendorPath = $this->registry->root().DIRECTORY_SEPARATOR.$vendor;
        $realVendor = realpath($vendorPath);
        if (! $root || ! $realVendor || ! str_starts_with($realVendor, $root.DIRECTORY_SEPARATOR) || ! is_dir($realVendor)) {
            return;
        }

        // Never remove the extensions root itself.
        if ($realVendor === $root) {
            return;
        }

        $leftover = array_values(array_filter(
            scandir($realVendor) ?: [],
            fn (string $entry) => $entry !== '.' && $entry !== '..'
        ));
        if ($leftover !== []) {
            return;
        }

        File::deleteDirectory($realVendor);
        FileChangeLog::record('app.delete.vendor', 'extensions/'.$vendor);
    }

    public function backup(string $vendor, string $name, string $version): string
    {
        $src = $this->destPath($vendor, $name);
        if (! is_dir($src)) {
            throw ValidationException::withMessages(['zip' => 'Cannot backup missing extension files.']);
        }
        $stamp = date('YmdHis');
        $dest = storage_path('app/plugin-backups/'.$vendor.'/'.$name.'/'.$version.'-'.$stamp);
        File::ensureDirectoryExists(dirname($dest));
        if (is_dir($dest)) {
            File::deleteDirectory($dest);
        }
        File::copyDirectory($src, $dest);

        return $dest;
    }

    public function restore(string $backupPath, string $dest): void
    {
        if (! is_dir($backupPath)) {
            throw ValidationException::withMessages(['zip' => 'Backup missing; cannot restore.']);
        }
        if (is_dir($dest)) {
            File::deleteDirectory($dest);
        }
        File::ensureDirectoryExists(dirname($dest));
        File::copyDirectory($backupPath, $dest);
    }

    /**
     * @return array{0: PluginManifest, 1: string, 2: callable(): void}
     */
    protected function unpackAndValidate(UploadedFile $zip, bool $forUpdate): array
    {
        if ($zip->getError() !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessages(['zip' => 'The zip could not be uploaded.']);
        }
        $max = (int) config('wento.apps.max_zip_kb', 10240) * 1024;
        if ($zip->getSize() && $zip->getSize() > $max) {
            throw ValidationException::withMessages(['zip' => 'Extension zip is too large.']);
        }

        $archive = new ZipArchive;
        if ($archive->open($zip->getRealPath()) !== true) {
            throw ValidationException::withMessages(['zip' => 'That file is not a readable zip.']);
        }

        $tmp = storage_path('app/plugin-uploads/'.uniqid('app_', true));
        File::ensureDirectoryExists($tmp);

        $cleanup = function () use ($tmp): void {
            if (is_dir($tmp)) {
                File::deleteDirectory($tmp);
            }
        };

        try {
            $this->extractSafe($archive, $tmp);
            $archive->close();
            $root = $this->locateRoot($tmp);
            $manifest = $this->registry->read($root, false);
            if ($manifest->type === 'certified'
                && ! config('wento.apps.allow_certified_unsigned', false)
                && ! config('wento.apps.allow_unsigned', false)
                && ! CertifiedApps::mayInstall($manifest)
            ) {
                throw ValidationException::withMessages([
                    'zip' => 'Certified extensions can only be installed from the marketplace after review, except scanned payment/shipping driver zips or packs signed with this shop APP_KEY.',
                ]);
            }
            if (! $forUpdate && InstalledPlugin::query()
                ->where('vendor', $manifest->vendor)
                ->where('name', $manifest->name)
                ->exists()) {
                throw ValidationException::withMessages([
                    'zip' => 'Extension '.$manifest->id().' is already installed. Upload a newer zip via Install Extension, then click Upgrade.',
                ]);
            }
            $this->structure->assertStandardTree($root, $manifest);
            $this->scanner->assertSafeTree($root, $manifest);

            return [$manifest, $root, $cleanup];
        } catch (Throwable $e) {
            $cleanup();
            throw $e;
        }
    }

    /**
     * Who may put an app's PHP on the server.
     *
     * The Safe app scanner reads PHP token by token against a blocklist. That cannot prove the code harmless: PHP has
     * too many ways to call a function whose name is only known at run time (a variable handed to any method that takes
     * a callable, strings built at run time, ...). So installing PHP that nobody reviewed is treated as what it can be,
     * running code on the server, and needs a super admin when a staff member is signed in:
     * - any uploaded zip (Safe or certified) that ships PHP, unless it is signed with this shop's APP_KEY
     *   (php artisan wento:app-sign), which only someone with server access can do;
     * - a Safe app from the on-disk catalog that ships PHP and is not signed.
     * Certified apps from the on-disk catalog keep their existing rules (CertifiedApps::mayInstall). Console commands
     * and installer runs have no signed-in admin and are not affected.
     */
    public function assertActorMayInstallCode(PluginManifest $manifest, string $root, bool $upload): void
    {
        $actor = auth('admin')->user();
        if (! $actor instanceof \App\Models\Admin || $actor->isSuperAdmin()) {
            return;
        }
        if (! $upload && $manifest->type !== 'safe') {
            return;
        }
        if (PluginSigner::verify($manifest) || ! $this->shipsPhp($root)) {
            return;
        }

        throw ValidationException::withMessages([
            'zip' => $manifest->displayName.' contains PHP code, which runs on the server. Only a super admin can install it, unless it is signed with this shop key (php artisan wento:app-sign).',
        ]);
    }

    protected function shipsPhp(string $root): bool
    {
        if (! is_dir($root)) {
            return false;
        }
        foreach (File::allFiles($root) as $file) {
            if (strtolower($file->getExtension()) === 'php') {
                return true;
            }
        }

        return false;
    }

    protected function destPath(string $vendor, string $name): string
    {
        return $this->registry->pathFor($vendor, $name);
    }

    protected function setHealth(InstalledPlugin $row, string $status, ?string $error): void
    {
        if (! Schema::hasColumn('plugins', 'health_status')) {
            return;
        }
        $row->forceFill([
            'health_status' => $status,
            'last_error' => $error,
        ])->save();
    }

    protected function extractSafe(ZipArchive $zip, string $tmp): void
    {
        $allowed = ['json', 'php', 'css', 'js', 'mjs', 'txt', 'md', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'woff', 'woff2'];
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
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext === '' || ! in_array($ext, $allowed, true)) {
                throw ValidationException::withMessages(['zip' => 'Extension zips may not include .'.$ext.' files.']);
            }
            $target = $tmp.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);
            File::ensureDirectoryExists(dirname($target));
            $parentReal = realpath(dirname($target)) ?: dirname($target);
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
        if (is_file($tmp.DIRECTORY_SEPARATOR.'app.json')) {
            return $tmp;
        }
        $dirs = File::directories($tmp);
        if (count($dirs) === 1 && is_file($dirs[0].DIRECTORY_SEPARATOR.'app.json')) {
            return $dirs[0];
        }

        throw ValidationException::withMessages(['zip' => 'app.json must sit at the zip root or inside a single folder.']);
    }
}
