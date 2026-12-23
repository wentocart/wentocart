<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Platform\Upgrade\PlatformUpgradeService;
use App\Domain\Platform\Upgrade\UpgradeBackupService;
use App\Domain\Platform\Upgrade\UpgradeRestoreService;
use App\Domain\Platform\Upgrade\UpgradeSignatureVerifier;
use App\Domain\Settings\ShopSetting;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

class PlatformUpgradeController extends Controller
{
    public function status(PlatformUpgradeService $upgrades): \Illuminate\Http\JsonResponse
    {
        return response()->json($upgrades->status());
    }

    public function backup(Request $request, UpgradeBackupService $backups): RedirectResponse
    {
        $data = $request->validate([
            'source_mode' => ['nullable', 'in:minimal,full,none'],
            'db_mode' => ['nullable', 'in:full,selected,none'],
            'tables' => ['nullable', 'array'],
            'tables.*' => ['string', 'max:120'],
        ]);

        try {
            $result = $backups->create(
                sourceMode: (string) ($data['source_mode'] ?? 'minimal'),
                dbMode: (string) ($data['db_mode'] ?? 'full'),
                selectedTables: array_values((array) ($data['tables'] ?? [])),
            );
            session()->flash('upgrade_recovery_token', $result['recovery_token']);

            return back()->with('success', 'Safety backup created ('.$result['id'].'). You can download it below or restore via /wento-recovery.php');
        } catch (Throwable $e) {
            return back()->with('error', 'Backup failed: '.$e->getMessage());
        }
    }

    public function download(Request $request, UpgradeBackupService $backups, string $backup, string $file): BinaryFileResponse|RedirectResponse|\Illuminate\Http\Response
    {
        $dir = $backups->backupDir($backup);
        if ($dir === null) {
            return back()->with('error', 'Backup not found.');
        }
        $aliases = [
            'database' => 'database.sql',
            'core' => 'core.zip',
            'recovery-key' => 'recovery-credentials.txt',
            'instructions' => 'RESTORE-INSTRUCTIONS.txt',
            'restore-bat' => 'restore.bat',
        ];
        $file = $aliases[$file] ?? basename($file);
        $allowed = ['database.sql', 'database.sqlite', 'core.zip', 'recovery-credentials.txt', 'RESTORE-INSTRUCTIONS.txt', 'restore.bat', 'restore.sh', 'manifest.json'];
        if (! in_array($file, $allowed, true)) {
            abort(404);
        }
        $path = $dir.DIRECTORY_SEPARATOR.$file;
        if (! is_file($path)) {
            if ($file === 'RESTORE-INSTRUCTIONS.txt') {
                $id = basename($dir);
                $manifest = is_file($dir.DIRECTORY_SEPARATOR.'manifest.json')
                    ? json_decode((string) File::get($dir.DIRECTORY_SEPARATOR.'manifest.json'), true)
                    : [];
                $text = UpgradeBackupService::renderInstructions(
                    id: $id,
                    createdAt: is_array($manifest) ? (string) ($manifest['created_at'] ?? '') : '',
                    version: is_array($manifest) ? (string) ($manifest['installed_version'] ?? '') : '',
                );

                return response($text, 200, [
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="RESTORE-INSTRUCTIONS.txt"',
                ]);
            }
            // database may be sqlite
            if ($file === 'database.sql' && is_file($dir.DIRECTORY_SEPARATOR.'database.sqlite')) {
                $path = $dir.DIRECTORY_SEPARATOR.'database.sqlite';
                $file = 'database.sqlite';
            } else {
                abort(404);
            }
        }

        return response()->download($path, $file);
    }

    public function toggleMaintenance(Request $request): RedirectResponse
    {
        $enabled = $request->boolean('enabled');
        ShopSetting::put('advanced.maintenance', $enabled);

        return back()->with('success', $enabled
            ? 'Maintenance mode enabled. You may now proceed with backup and upgrade.'
            : 'Maintenance mode disabled. Your storefront is live again.');
    }

    public function apply(Request $request, UpgradeBackupService $backups, PlatformUpgradeService $upgrades): RedirectResponse
    {
        if ($error = $this->assertReadyForUpgrade($request, $backups)) {
            return back()->with('error', $error);
        }
        try {
            $result = $upgrades->apply();
            try {
                Artisan::call('wento:theme-publish');
            } catch (Throwable) {
            }
            $msg = 'Platform upgraded '.$result['from'].' → '.$result['to'];
            if ($result['applied'] !== []) {
                $msg .= ' ('.implode(', ', $result['applied']).')';
            }

            return redirect()->route('admin.advanced.edit', ['tab' => 'upgrade'])->with('success', $msg);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage().' Restore via platform-upgrade restore or /wento-recovery.php');
        }
    }

    /**
     * Check remote WentoCart release feed for available updates.
     */
    public function checkRemote(PlatformUpgradeService $upgrades): JsonResponse
    {
        $url = (string) config('wento.marketplace.releases_url', '');
        if ($url === '') {
            return response()->json(['message' => 'Release feed URL is not configured.'], 422);
        }

        try {
            $res = Http::timeout(10)->acceptJson()->get($url);
            if (! $res->successful()) {
                return response()->json(['message' => 'Release server returned HTTP '.$res->status().'.'], 502);
            }
            $data = $res->json();
            $releases = is_array($data['releases'] ?? null) ? $data['releases'] : [];
            $installed = (string) ($upgrades->status()['installed'] ?? config('wento.version', '1.0.0'));

            $newer = array_values(array_filter($releases, function ($row) use ($installed) {
                $ver = is_array($row) ? (string) ($row['version'] ?? '') : '';

                return $ver !== '' && version_compare($ver, $installed, '>');
            }));
            usort($newer, fn ($a, $b) => version_compare((string) ($b['version'] ?? ''), (string) ($a['version'] ?? '')));

            $enriched = array_map(function ($row) {
                $check = $this->compatibilityChecklist($row);
                $row['compatible'] = $check['compatible'];
                $row['checklist'] = $check['items'];

                return $row;
            }, $newer);

            $best = null;
            foreach ($enriched as $row) {
                if (! empty($row['compatible'])) {
                    $best = $row;
                    break;
                }
            }

            return response()->json([
                'installed' => $installed,
                'latest' => $best ?? ($enriched[0] ?? null),
                'available' => $enriched,
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Could not reach release server: '.$e->getMessage()], 502);
        }
    }

    /**
     * Download a release ZIP from the configured release server, verify SHA-256, and apply.
     */
    public function installRemote(Request $request, UpgradeBackupService $backups, PlatformUpgradeService $upgrades): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'confirm_backups' => ['accepted'],
        ]);
        if ($error = $this->assertReadyForUpgrade($request, $backups)) {
            return back()->with('error', $error);
        }

        $url = (string) config('wento.marketplace.releases_url', '');
        if ($url === '') {
            return back()->with('error', 'Release feed URL is not configured.');
        }

        $tmpZip = storage_path('app/upgrade-staging/remote_'.uniqid('', true).'.zip');
        File::ensureDirectoryExists(dirname($tmpZip));

        try {
            $feedRes = Http::timeout(10)->acceptJson()->get($url);
            if (! $feedRes->successful()) {
                return back()->with('error', 'Could not fetch release catalog (HTTP '.$feedRes->status().').');
            }
            $releases = (array) ($feedRes->json()['releases'] ?? []);
            $target = null;
            foreach ($releases as $row) {
                if (is_array($row) && (string) ($row['version'] ?? '') === $data['version']) {
                    $target = $row;
                    break;
                }
            }
            if (! $target || empty($target['download_url'])) {
                return back()->with('error', 'Requested release '.$data['version'].' was not found on the release server.');
            }

            $downloadUrl = (string) $target['download_url'];
            $parsed = parse_url($downloadUrl);
            $scheme = is_array($parsed) ? strtolower((string) ($parsed['scheme'] ?? '')) : '';
            $host = is_array($parsed) ? strtolower((string) ($parsed['host'] ?? '')) : '';
            $isLocal = in_array($host, ['localhost', '127.0.0.1'], true);
            if ($scheme !== 'https' && ! ($isLocal && $scheme === 'http')) {
                return back()->with('error', 'Remote release download URL must use https://.');
            }

            $zipRes = Http::timeout(120)->sink($tmpZip)->get($downloadUrl);
            if (! $zipRes->successful() || ! is_file($tmpZip)) {
                return back()->with('error', 'Failed to download release ZIP (HTTP '.$zipRes->status().').');
            }

            $expectedSha = strtolower(trim((string) ($target['sha256'] ?? '')));
            if ($expectedSha !== '') {
                $actualSha = strtolower((string) hash_file('sha256', $tmpZip));
                if (! hash_equals($expectedSha, $actualSha)) {
                    return back()->with('error', 'Release ZIP SHA-256 checksum mismatch. Upgrade aborted.');
                }
            }

            $signature = $this->remoteSignature($target, $downloadUrl);
            $result = $this->applyZipFile($tmpZip, $backups, $upgrades, $signature);

            return redirect()->route('admin.advanced.edit', ['tab' => 'upgrade'])
                ->with('success', 'Downloaded & upgraded '.$result['from'].' → '.$result['to'].'.'.$this->signatureNote($result['signature']))
                ->with('upgrade_signature', $result['signature']);
        } catch (Throwable $e) {
            return back()->with('error', 'Remote upgrade failed: '.$e->getMessage().' Use Restore or /wento-recovery.php if needed.');
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }

    /**
     * Upload a WentoCart release ZIP, replace core files safely (preserving .env,
     * config/admin-path.php, storage/, extensions/, and custom themes), then apply DB patches.
     */
    public function uploadPackage(Request $request, UpgradeBackupService $backups, PlatformUpgradeService $upgrades): RedirectResponse
    {
        $request->validate([
            'package' => ['required', 'file', 'mimes:zip', 'max:204800'],
            // Optional detached signature: the `<zip>.sig` file, or its base64 text.
            'signature' => ['nullable'],
            'confirm_backups' => ['accepted'],
        ]);
        if ($error = $this->assertReadyForUpgrade($request, $backups)) {
            return back()->with('error', $error);
        }

        try {
            $result = $this->applyZipFile($request->file('package')->getRealPath(), $backups, $upgrades, $this->uploadedSignature($request));

            return redirect()->route('admin.advanced.edit', ['tab' => 'upgrade'])
                ->with('success', 'Release package applied and upgraded '.$result['from'].' → '.$result['to'].'.'.$this->signatureNote($result['signature']))
                ->with('upgrade_signature', $result['signature']);
        } catch (Throwable $e) {
            return back()->with('error', 'Package upgrade failed: '.$e->getMessage().' Use Restore or /wento-recovery.php if needed.');
        }
    }

    /**
     * @return array{applied: list<string>, from: string, to: string, signature: string}
     */
    protected function applyZipFile(string $zipPath, UpgradeBackupService $backups, PlatformUpgradeService $upgrades, ?string $signature = null): array
    {
        // Security: check the release signature before anything is extracted or copied.
        $check = app(UpgradeSignatureVerifier::class)->verify($zipPath, $signature);

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('The release file is not a readable ZIP archive.');
        }

        $staging = storage_path('app/upgrade-staging/'.uniqid('pkg_', true));
        File::ensureDirectoryExists($staging);

        try {
            $stagingReal = realpath($staging) ?: $staging;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }
                if (str_contains($name, '..') || str_starts_with($name, '/')) {
                    throw new \RuntimeException('Unsafe path detected in release ZIP.');
                }
                $target = $staging.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);
                File::ensureDirectoryExists(dirname($target));
                $parentReal = realpath(dirname($target)) ?: dirname($target);
                if (! str_starts_with($parentReal, $stagingReal)) {
                    throw new \RuntimeException('Unsafe path detected in release ZIP.');
                }
                $contents = $zip->getFromIndex($i);
                if ($contents !== false) {
                    File::put($target, $contents);
                }
            }
            $zip->close();

            $root = $staging;
            if (! is_file($root.DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'wento.php')) {
                $dirs = File::directories($staging);
                if (count($dirs) === 1 && is_file($dirs[0].DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'wento.php')) {
                    $root = $dirs[0];
                } else {
                    throw new \RuntimeException('Release ZIP must contain WentoCart core (config/wento.php not found).');
                }
            }

            // Mirror the release over the shop: libraries, public scripts and bundled payment apps included,
            // and files the release removed are deleted. Shop data stays (see ReleaseFileSync::KEEP).
            app(\App\Domain\Platform\Upgrade\ReleaseFileSync::class)->sync($root, base_path());

            if (is_file(config_path('wento.php'))) {
                config(['wento' => require config_path('wento.php')]);
            }

            $result = $upgrades->apply();
            try {
                Artisan::call('wento:theme-publish', ['--force' => true]);
                Artisan::call('optimize:clear');
            } catch (Throwable) {
            }
            $result['signature'] = $check['status'];

            return $result;
        } finally {
            if (is_dir($staging)) {
                File::deleteDirectory($staging);
            }
        }
    }

    protected function uploadedSignature(Request $request): ?string
    {
        $file = $request->file('signature');
        if ($file instanceof \Illuminate\Http\UploadedFile) {
            if (! $file->isValid() || $file->getSize() > 4096) {
                throw new \RuntimeException('The signature file is not a valid .sig file.');
            }

            return (string) file_get_contents($file->getRealPath());
        }
        $text = $request->input('signature');

        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    /**
     * Signature for a remote release: the feed's `signature` field, else the `<download_url>.sig` sidecar.
     *
     * @param  array<string, mixed>  $target
     */
    protected function remoteSignature(array $target, string $downloadUrl): ?string
    {
        $inline = trim((string) ($target['signature'] ?? ''));
        if ($inline !== '') {
            return $inline;
        }
        try {
            $res = Http::timeout(10)->get($downloadUrl.'.sig');
            if ($res->successful()) {
                $body = trim((string) $res->body());
                // Only a body shaped like a signature counts: some hosts answer a missing file
                // with an HTML page and 200, which must read as "no signature", not a bad one.
                $raw = strlen($body) <= 200 ? base64_decode($body, true) : false;
                if ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_BYTES) {
                    return $body;
                }
            }
        } catch (Throwable) {
        }

        return null;
    }

    protected function signatureNote(string $status): string
    {
        return $status === 'verified'
            ? ' Package signature verified.'
            : ' Warning: the package was unsigned (signature checks are not required on this shop).';
    }

    public function restore(Request $request, UpgradeRestoreService $restore): RedirectResponse
    {
        $data = $request->validate([
            'backup_id' => ['required', 'string', 'max:80'],
        ]);
        try {
            $restore->restore($data['backup_id']);

            return redirect()->route('admin.advanced.edit', ['tab' => 'upgrade'])->with('success', 'Backup restored. Sign out and sign in again if needed.');
        } catch (Throwable $e) {
            return back()->with('error', 'Restore failed: '.$e->getMessage());
        }
    }

    public function destroyBackup(UpgradeBackupService $backups, string $backup): RedirectResponse
    {
        $dir = $backups->backupDir($backup);
        if ($dir === null) {
            return back()->with('error', 'Backup not found.');
        }
        File::deleteDirectory($dir);

        return back()->with('success', 'Backup deleted.');
    }

    /**
     * Evaluate server PHP version, extensions, disk space, and write permissions for a release.
     *
     * @param  array<string, mixed>  $release
     * @return array{compatible: bool, items: list<array{label: string, ok: bool, detail: string}>}
     */
    protected function compatibilityChecklist(array $release): array
    {
        $minPhp = (string) ($release['min_php'] ?? config('wento.requires.php', '8.3.0'));
        $phpOk = version_compare(PHP_VERSION, $minPhp, '>=');

        $reqExts = is_array($release['required_extensions'] ?? null)
            ? $release['required_extensions']
            : (array) config('wento.requires.extensions', ['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'json', 'fileinfo', 'curl', 'gd', 'zip']);
        $missingExts = array_values(array_filter($reqExts, fn ($ext) => is_string($ext) && ! extension_loaded($ext)));
        $extsOk = $missingExts === [];

        $writableTargets = ['app', 'config', 'database', 'resources', 'routes', 'storage'];
        $unwritable = array_values(array_filter($writableTargets, fn ($dir) => is_dir(base_path($dir)) && ! is_writable(base_path($dir))));
        $writableOk = $unwritable === [];

        $bytes = (int) ($release['bytes'] ?? 0);
        $minFreeBytes = max(250 * 1024 * 1024, $bytes * 3);
        $freeBytes = @disk_free_space(base_path());
        $diskOk = $freeBytes === false || $freeBytes >= $minFreeBytes;
        $freeLabel = $freeBytes !== false ? round($freeBytes / (1024 * 1024), 1).' MB' : 'Unknown';

        $zipOk = class_exists(ZipArchive::class) && extension_loaded('openssl');

        $items = [
            [
                'label' => 'PHP version',
                'ok' => $phpOk,
                'detail' => 'Server: '.PHP_VERSION.' (Required: '.$minPhp.'+)',
            ],
            [
                'label' => 'Required PHP extensions',
                'ok' => $extsOk,
                'detail' => $extsOk ? 'All '.count($reqExts).' extensions loaded' : 'Missing: '.implode(', ', $missingExts),
            ],
            [
                'label' => 'Writable core & storage folders',
                'ok' => $writableOk,
                'detail' => $writableOk ? 'All core directories writable' : 'Not writable: '.implode(', ', $unwritable),
            ],
            [
                'label' => 'Free disk space',
                'ok' => $diskOk,
                'detail' => $freeLabel.' available (Need: '.round($minFreeBytes / (1024 * 1024)).' MB)',
            ],
            [
                'label' => 'ZIP & HTTPS support',
                'ok' => $zipOk,
                'detail' => $zipOk ? 'ZipArchive & OpenSSL ready' : 'ZipArchive or OpenSSL missing',
            ],
        ];

        $compatible = ! in_array(false, array_column($items, 'ok'), true);

        return [
            'compatible' => $compatible,
            'items' => $items,
        ];
    }

    /**
     * The newest backup must be from the last 24 hours and hold a database dump that is still on disk and not
     * empty. Upgrades that replace files also need the core-files backup. An old or failed backup used to pass.
     *
     * @param  list<array<string, mixed>>  $list
     */
    protected function backupProblem(array $list, bool $replacesFiles): ?string
    {
        $latest = $list[0] ?? null;
        if ($latest === null) {
            return 'Create a safety backup first. Upgrades are blocked until a backup exists.';
        }
        $created = strtotime((string) ($latest['created_at'] ?? '')) ?: 0;
        if ($created < now()->subDay()->getTimestamp()) {
            return 'Your newest backup is more than a day old. Create a fresh safety backup before upgrading.';
        }
        $dir = (string) ($latest['path'] ?? '');
        $usable = function (string $key) use ($latest, $dir): bool {
            $file = (string) ($latest[$key.'_file'] ?? '');

            return $file !== '' && (int) ($latest[$key.'_bytes'] ?? 0) > 0 && is_file($dir.DIRECTORY_SEPARATOR.basename($file));
        };
        if (! $usable('database')) {
            return 'Your newest backup has no database copy. Create a backup that includes the database before upgrading.';
        }
        if ($replacesFiles && ! $usable('core')) {
            return 'Your newest backup has no copy of the shop files. Create a backup that includes core files before upgrading.';
        }

        return null;
    }

    protected function assertReadyForUpgrade(Request $request, UpgradeBackupService $backups): ?string
    {
        if (! ShopSetting::bool('advanced.maintenance', false)) {
            return 'Enable Maintenance Mode first before starting an upgrade.';
        }
        if ($error = $this->backupProblem($backups->listBackups(), $request->hasFile('package') || $request->routeIs('*install-remote*', '*installRemote*', '*remote*'))) {
            return $error;
        }
        if (! $request->boolean('confirm_backups')) {
            return 'You must confirm that you have created/downloaded a safety backup before upgrading.';
        }

        return null;
    }
}
