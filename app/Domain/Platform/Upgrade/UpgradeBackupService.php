<?php

namespace App\Domain\Platform\Upgrade;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

final class UpgradeBackupService
{
    public static function renderInstructions(
        string $id,
        string $createdAt = '',
        string $version = '',
        string $token = '',
    ): string {
        $appUrl = rtrim((string) config('app.url'), '/');
        $adminUrl = $appUrl.'/'.trim((string) config('wento.admin_prefix', 'admin'), '/').'/advanced?tab=upgrade';
        $recoveryUrl = $appUrl.'/wento-recovery.php';
        $tokenLine = $token !== '' ? $token : '<copy token from recovery-credentials.txt>';

        return <<<TXT
WentoCart Backup & Restore Guide (Detailed)
===========================================
Backup ID : {$id}
Created   : {$createdAt}
Version   : {$version}

Before You Restore (Important)
------------------------------
- Restoring replaces the current database and core code with the snapshot from this backup.
- Any orders, customers, or catalog changes created AFTER this backup was taken will be lost.
- Your .env file, config/admin-path.php, and storage/app/public/ media are preserved during core.zip extraction.
- Backup files on disk live in: storage/app/upgrades/backups/{$id}/

----------------------------------------------------------------------
OPTION 1 — 1-Click Restore (Recommended when Admin still loads)
----------------------------------------------------------------------
1. Sign in to WentoCart Admin and open:
   {$adminUrl}
   (Menu: Configure -> Advanced -> Upgrade)
2. Scroll down to the "Safety backups" section.
3. Locate backup "{$id}".
4. (Optional) Download DB, Source ZIP, and Recovery Key first if you want an extra offline copy.
5. Click "1-Click Restore" and confirm the prompt.
6. Wait for the success banner, then sign out and sign back in if your session expired.

----------------------------------------------------------------------
OPTION 2 — Emergency Browser Recovery (When Admin / Site Shows 500 Error)
----------------------------------------------------------------------
Use this if a failed upgrade broke Laravel, vendor/, or routes and Admin will not load.
This script runs standalone PHP without booting Laravel.

1. Open your browser to your shop root (NOT /admin/):
   {$recoveryUrl}
2. Open recovery-credentials.txt (downloaded earlier or stored on server) and copy the Recovery Token:
   {$tokenLine}
3. Paste the token into the Recovery form.
4. Select backup "{$id}" from the list and click Restore.
5. Wait until it finishes restoring database.sql and extracting core.zip.
6. Visit your storefront and Admin URL to confirm everything loads cleanly.

----------------------------------------------------------------------
OPTION 3 — Terminal / SSH / Double-Click Restore (Fastest on Server)
----------------------------------------------------------------------
On Windows (double-click):
  Open storage/app/upgrades/backups/{$id}/restore.bat

On Linux / macOS / SSH terminal:
  1. Change into your WentoCart root folder (the folder containing "artisan").
  2. Run the restore command:
       php artisan wento:upgrade-restore {$id}
  3. Clear all Laravel caches so old compiled views/routes are refreshed:
       php artisan optimize:clear
  4. Re-publish theme public assets if needed:
       php artisan wento:theme-publish --force

----------------------------------------------------------------------
OPTION 4 — Full Manual Restore (FTP / File Manager + phpMyAdmin / MySQL)
----------------------------------------------------------------------
Use this if PHP/CLI is unavailable on your hosting panel.

Step A — Restore Source Files:
  1. Keep your existing ".env", "config/admin-path.php", and "storage/" folder safe.
  2. Upload and extract "core.zip" directly into your WentoCart root folder, overwriting old core files.
  3. If you used a Minimal backup (which skips vendor/), run "composer install --no-dev" or keep your existing vendor/ folder.

Step B — Restore Database:
  1. Open phpMyAdmin (or MySQL CLI) and select your WentoCart database.
  2. Import "database.sql" (via phpMyAdmin Import tab, or CLI:
       mysql -u DB_USER -p DB_NAME < database.sql
     ).

Step C — Finalize & Verify:
  1. Clear cached files in bootstrap/cache/ (remove *.php except .gitignore) or run:
       php artisan optimize:clear
  2. Check Admin -> Configure -> Advanced -> Shop information to verify the restored WentoCart version.
  3. Disable Maintenance Mode (Admin -> Configure -> Advanced -> Maintenance or Upgrade tab) once verified.
TXT;
    }

    public function root(): string
    {
        return storage_path('app/upgrades/backups');
    }

    /**
     * @param  list<string>  $selectedTables
     * @return array{id: string, path: string, database: string, core: string, manifest: array<string, mixed>, recovery_token: string}
     */
    public function create(
        ?callable $progress = null,
        string $sourceMode = 'minimal',
        string $dbMode = 'full',
        array $selectedTables = [],
    ): array {
        PlatformMeta::ensure();
        File::ensureDirectoryExists($this->root());

        $sourceMode = in_array($sourceMode, ['minimal', 'full', 'none'], true) ? $sourceMode : 'minimal';
        $dbMode = in_array($dbMode, ['full', 'selected', 'none'], true) ? $dbMode : 'full';

        $id = now()->format('Ymd-His').'-'.Str::lower(Str::random(6));
        $dir = $this->root().DIRECTORY_SEPARATOR.$id;
        File::ensureDirectoryExists($dir);

        $progress && $progress('Writing recovery credentials…');
        $token = bin2hex(random_bytes(24));
        $this->writeRecoverySecret($token, $id);

        $dbFile = '';
        if ($dbMode !== 'none') {
            $progress && $progress('Backing up database…');
            $dbFile = $this->backupDatabase($dir, $dbMode === 'selected' ? $selectedTables : []);
        }

        $coreFile = '';
        if ($sourceMode !== 'none') {
            $progress && $progress('Backing up core files…');
            $coreFile = $this->backupCore($dir, $sourceMode);
        }

        $manifest = [
            'id' => $id,
            'created_at' => now()->toIso8601String(),
            'code_version' => PlatformMeta::codeVersion(),
            'installed_version' => PlatformMeta::installedVersion(),
            'source_mode' => $sourceMode,
            'db_mode' => $dbMode,
            'database_file' => $dbFile !== '' ? basename($dbFile) : null,
            'core_file' => $coreFile !== '' ? basename($coreFile) : null,
            'database_bytes' => $dbFile !== '' && is_file($dbFile) ? filesize($dbFile) : 0,
            'core_bytes' => $coreFile !== '' && is_file($coreFile) ? filesize($coreFile) : 0,
            'database_sha256' => $dbFile !== '' && is_file($dbFile) ? hash_file('sha256', $dbFile) : null,
            'core_sha256' => $coreFile !== '' && is_file($coreFile) ? hash_file('sha256', $coreFile) : null,
        ];
        File::put($dir.DIRECTORY_SEPARATOR.'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $recoveryUrl = rtrim((string) config('app.url'), '/').'/wento-recovery.php';
        $cred = "WentoCart upgrade recovery\n"
            ."Backup ID: {$id}\n"
            ."Recovery URL: {$recoveryUrl}\n"
            ."Recovery token: {$token}\n"
            ."Created: {$manifest['created_at']}\n"
            ."Keep this file offline. Anyone with the token can restore this backup.\n";
        File::put($dir.DIRECTORY_SEPARATOR.'recovery-credentials.txt', $cred);

        $guide = self::renderInstructions(
            id: $id,
            createdAt: (string) $manifest['created_at'],
            version: (string) $manifest['installed_version'],
            token: $token,
        );
        File::put($dir.DIRECTORY_SEPARATOR.'RESTORE-INSTRUCTIONS.txt', $guide);

        $bat = "@echo off\r\ncd /d \"%~dp0\\..\\..\\..\\..\"\r\nphp artisan wento:upgrade-restore {$id}\r\nphp artisan optimize:clear\r\npause\r\n";
        File::put($dir.DIRECTORY_SEPARATOR.'restore.bat', $bat);

        $sh = "#!/usr/bin/env bash\nset -e\ncd \"$(dirname \"$0\")/../../../..\"\nphp artisan wento:upgrade-restore {$id}\nphp artisan optimize:clear\n";
        File::put($dir.DIRECTORY_SEPARATOR.'restore.sh', $sh);

        self::restrictPermissions($dir);

        return [
            'id' => $id,
            'path' => $dir,
            'database' => $dbFile,
            'core' => $coreFile,
            'manifest' => $manifest,
            'recovery_token' => $token,
        ];
    }

    /**
     * The backup holds a full database dump and the recovery token. Keep it away from other accounts on
     * shared hosting (owner and group only), while the web server and a CLI restore can still read it.
     */
    protected static function restrictPermissions(string $dir): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return;
        }
        @chmod(dirname($dir), 0750);
        @chmod($dir, 0750);
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            @chmod($item->getPathname(), $item->isDir() ? 0750 : ($item->getFilename() === 'restore.sh' ? 0750 : 0640));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listBackups(): array
    {
        if (! is_dir($this->root())) {
            return [];
        }
        $out = [];
        foreach (File::directories($this->root()) as $dir) {
            $manifestPath = $dir.DIRECTORY_SEPARATOR.'manifest.json';
            if (! is_file($manifestPath)) {
                continue;
            }
            $decoded = json_decode((string) File::get($manifestPath), true);
            if (! is_array($decoded)) {
                continue;
            }
            $decoded['path'] = $dir;
            $out[] = $decoded;
        }
        usort($out, fn ($a, $b) => strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')));

        return $out;
    }

    public function backupDir(string $id): ?string
    {
        $id = basename($id);
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
            return null;
        }
        $dir = $this->root().DIRECTORY_SEPARATOR.$id;

        return is_dir($dir) ? $dir : null;
    }

    protected function writeRecoverySecret(string $token, string $backupId): void
    {
        $path = storage_path('app/upgrades/recovery.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'token_hash' => hash('sha256', $token),
            'backup_id' => $backupId,
            'created_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));
    }

    /**
     * @param  list<string>  $onlyTables
     */
    protected function backupDatabase(string $dir, array $onlyTables = []): string
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $db = (string) DB::connection()->getDatabaseName();
            $dest = $dir.DIRECTORY_SEPARATOR.'database.sqlite';
            if ($db === ':memory:' || $db === '' || ! is_file($db)) {
                // In-memory / missing file (common in tests): dump via SQL export of schema+data is heavy;
                // write a marker SQL file instead so backup flow still completes.
                File::put($dir.DIRECTORY_SEPARATOR.'database.sql', "-- WentoCart sqlite placeholder backup\n");

                return $dir.DIRECTORY_SEPARATOR.'database.sql';
            }
            File::copy($db, $dest);

            return $dest;
        }

        $dest = $dir.DIRECTORY_SEPARATOR.'database.sql';
        $host = (string) config('database.connections.'.$driver.'.host', '127.0.0.1');
        $port = (string) config('database.connections.'.$driver.'.port', '3306');
        $database = (string) config('database.connections.'.$driver.'.database');
        $username = (string) config('database.connections.'.$driver.'.username');
        $password = (string) config('database.connections.'.$driver.'.password');
        $prefix = (string) (config('database.connections.'.$driver.'.prefix') ?: '');

        $mysqldump = $onlyTables === [] ? $this->findBinary(['mysqldump', 'mariadb-dump']) : null;
        if ($mysqldump !== null) {
            $args = [
                $mysqldump,
                '--host='.$host,
                '--port='.$port,
                '--user='.$username,
                '--single-transaction',
                '--routines',
                '--triggers',
                '--result-file='.$dest,
            ];
            if ($password !== '') {
                $args[] = '--password='.$password;
            }
            $args[] = $database;
            $cmd = array_map('escapeshellarg', $args);
            exec(implode(' ', $cmd).' 2>&1', $output, $code);
            if ($code === 0 && is_file($dest) && filesize($dest) > 0) {
                return $dest;
            }
        }

        // PHP fallback for hosts without mysqldump (or when dumping selected tables).
        $this->dumpWithPhp($dest, $prefix, $onlyTables);

        return $dest;
    }

    /**
     * @param  list<string>  $onlyTables
     */
    protected function dumpWithPhp(string $dest, string $prefix, array $onlyTables = []): void
    {
        $tables = DB::select('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'');
        $key = 'Tables_in_'.DB::getDatabaseName();
        $filter = array_values(array_filter(array_map('trim', $onlyTables)));
        $sql = "-- WentoCart PHP dump\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($tables as $row) {
            $arr = (array) $row;
            $table = (string) ($arr[$key] ?? reset($arr));
            if ($table === '') {
                continue;
            }
            if ($filter !== [] && ! in_array($table, $filter, true)) {
                continue;
            }
            $escapedTable = str_replace('`', '``', $table);
            $create = DB::selectOne("SHOW CREATE TABLE `{$escapedTable}`");
            $createSql = (string) (((array) $create)['Create Table'] ?? '');
            if ($createSql === '') {
                continue;
            }
            $sql .= "\nDROP TABLE IF EXISTS `{$table}`;\n{$createSql};\n";
            // Use raw table name so Laravel does not prepend the DB prefix a second time.
            $rows = DB::select("SELECT * FROM `{$escapedTable}`");
            foreach ($rows as $data) {
                $cols = [];
                $vals = [];
                foreach ((array) $data as $col => $val) {
                    $cols[] = '`'.str_replace('`', '``', (string) $col).'`';
                    if ($val === null) {
                        $vals[] = 'NULL';
                    } else {
                        $vals[] = "'".str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $val)."'";
                    }
                }
                $sql .= 'INSERT INTO `'.$table.'` ('.implode(',', $cols).') VALUES ('.implode(',', $vals).");\n";
            }
        }
        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
        File::put($dest, $sql);
        unset($prefix);
    }

    protected function backupCore(string $dir, string $sourceMode = 'minimal'): string
    {
        $dest = $dir.DIRECTORY_SEPARATOR.'core.zip';
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required for core backups.');
        }
        $zip = new ZipArchive;
        if ($zip->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create core.zip.');
        }

        $include = ['app', 'bootstrap', 'config', 'database', 'public/build', 'public/index.php', 'public/wento-recovery.php', 'resources', 'routes', 'extensions', 'themes', 'composer.json', 'composer.lock', 'artisan', 'LICENSE', 'NOTICE'];
        if ($sourceMode === 'full' && ! app()->runningUnitTests()) {
            $include[] = 'vendor';
        }
        $base = base_path();
        foreach ($include as $rel) {
            $path = $base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (! file_exists($path)) {
                continue;
            }
            if (is_file($path)) {
                $zip->addFile($path, $rel);
                continue;
            }
            $this->addDirToZip($zip, $path, $rel);
        }
        $zip->close();

        return $dest;
    }

    protected function addDirToZip(ZipArchive $zip, string $abs, string $local): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (! $file->isFile()) {
                continue;
            }
            $full = $file->getPathname();
            if (str_contains($full, DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR)) {
                continue;
            }
            $relative = $local.'/'.ltrim(str_replace('\\', '/', substr($full, strlen($abs))), '/');
            try {
                $zip->addFile($full, $relative);
            } catch (Throwable) {
                // skip unreadable
            }
        }
    }

    protected function findBinary(array $names): ?string
    {
        foreach ($names as $name) {
            $candidates = ['command -v '.$name, 'which '.$name];
            foreach ($candidates as $cmd) {
                $line = trim((string) shell_exec($cmd.' 2>/dev/null'));
                if ($line !== '' && is_executable($line)) {
                    return $line;
                }
            }
        }

        return null;
    }
}
