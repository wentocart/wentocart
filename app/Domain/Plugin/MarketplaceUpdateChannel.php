<?php

namespace App\Domain\Plugin;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * One-click install and version checks against the marketplace's extension distribution API
 * (/api/v1/extensions/catalog|versions|{vendor}/{name}/download).
 *
 * A download is accepted only when the catalog lists it as free, it arrives over HTTPS, stays under the
 * size cap and its SHA-256 matches the catalog. The zip then goes through the normal upload checks.
 */
final class MarketplaceUpdateChannel
{
    private const MAX_ZIP_BYTES = 50 * 1024 * 1024;

    private const CATALOG_MINUTES = 10;

    public function connected(): bool
    {
        return (bool) config('wento.marketplace.connected')
            && $this->baseUrl() !== '';
    }

    /**
     * @return array<string, string> id => latest version
     */
    public function latestVersions(): array
    {
        $versions = [];
        foreach ($this->remoteCatalog() as $row) {
            $id = strtolower((string) ($row['id'] ?? ''));
            $ver = (string) ($row['version'] ?? '');
            if ($id !== '' && $ver !== '') {
                $versions[$id] = $ver;
            }
        }

        return $versions;
    }

    /**
     * The marketplace's extension catalog (cached; empty when unreachable or not offered).
     *
     * @return list<array<string, mixed>>
     */
    public function remoteCatalog(): array
    {
        if (! $this->connected()) {
            return [];
        }

        $key = 'wento:mkt-channel:catalog:'.sha1($this->baseUrl());
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $items = [];
        $ok = false;
        try {
            $response = Http::timeout(max(1, (int) config('wento.marketplace.browse_timeout', 5)))
                ->acceptJson()
                ->get($this->baseUrl().'/api/v1/extensions/catalog');
            if ($response->successful()) {
                $data = $response->json();
                $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
                foreach ($rows as $row) {
                    $clean = $this->cleanRow($row);
                    if ($clean !== null) {
                        $items[] = $clean;
                    }
                }
                $ok = true;
            }
        } catch (Throwable) {
            $ok = false;
        }

        // Unreachable or not offered: remember briefly so the admin is not slowed down on every page.
        Cache::put($key, $items, $ok ? now()->addMinutes(self::CATALOG_MINUTES) : now()->addMinutes(2));

        return $items;
    }

    /** @return array<string, mixed>|null */
    public function entry(string $vendor, string $name): ?array
    {
        $id = strtolower($vendor).'/'.strtolower($name);
        foreach ($this->remoteCatalog() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Download a free extension zip, verified against the catalog, as a temp UploadedFile.
     */
    public function downloadZip(string $vendor, string $name): UploadedFile
    {
        $vendor = strtolower($vendor);
        $name = strtolower($name);
        if (! $this->connected()) {
            throw ValidationException::withMessages([
                'app' => 'One-click install is turned off. Download the zip from the marketplace and use Install Extension.',
            ]);
        }

        $entry = $this->entry($vendor, $name);
        if ($entry === null) {
            throw ValidationException::withMessages(['app' => 'The marketplace does not offer '.$vendor.'/'.$name.' for one-click install.']);
        }
        if (empty($entry['free'])) {
            throw ValidationException::withMessages(['app' => $entry['display_name'].' is a paid extension. Buy it on the marketplace, then upload the zip with Install Extension.']);
        }
        $expected = strtolower((string) ($entry['sha256'] ?? ''));
        if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            throw ValidationException::withMessages(['app' => 'The marketplace did not publish a checksum for this extension, so it cannot be installed automatically.']);
        }

        $url = $this->baseUrl().'/api/v1/extensions/'.rawurlencode($vendor).'/'.rawurlencode($name).'/download';
        $tmp = tempnam(sys_get_temp_dir(), 'wento-mkt-');
        if ($tmp === false) {
            throw new RuntimeException('Could not create temp file for marketplace zip.');
        }
        $zipPath = $tmp.'.zip';
        @unlink($tmp);

        try {
            $response = Http::timeout(90)
                ->withOptions([
                    // Never follow a redirect to another host: the checksum is the only other guard.
                    'allow_redirects' => false,
                    'sink' => $zipPath,
                    'progress' => function ($total, $downloaded) {
                        if ($total > self::MAX_ZIP_BYTES || $downloaded > self::MAX_ZIP_BYTES) {
                            throw new RuntimeException('The file is larger than allowed.');
                        }
                    },
                ])
                ->get($url);
        } catch (Throwable $e) {
            @unlink($zipPath);
            throw ValidationException::withMessages(['app' => 'Marketplace download failed: '.$e->getMessage()]);
        }

        if (! $response->successful()) {
            @unlink($zipPath);
            throw ValidationException::withMessages([
                'app' => 'Marketplace returned HTTP '.$response->status().' for '.$vendor.'/'.$name.'.',
            ]);
        }

        $actual = is_file($zipPath) ? (string) hash_file('sha256', $zipPath) : '';
        if ($actual === '' || ! hash_equals($expected, $actual)) {
            @unlink($zipPath);
            throw ValidationException::withMessages(['app' => 'The downloaded file does not match the marketplace checksum. Nothing was installed.']);
        }
        $head = (string) @file_get_contents($zipPath, false, null, 0, 2);
        if ($head !== 'PK') {
            @unlink($zipPath);
            throw ValidationException::withMessages(['app' => 'Marketplace response was not a zip file.']);
        }
        // The checksum only proves the file is the one the marketplace listed. Make sure the listing
        // really is the extension the admin clicked, so one listing cannot replace another extension.
        $identity = self::zipIdentity($zipPath);
        if ($identity !== strtolower($vendor.'/'.$name)) {
            @unlink($zipPath);
            throw ValidationException::withMessages(['app' => 'The marketplace file is not '.$vendor.'/'.$name.'. Nothing was installed.']);
        }

        return new UploadedFile($zipPath, $vendor.'-'.$name.'.zip', 'application/zip', null, true);
    }

    /** "vendor/name" from the zip's app.json (at the root or in one top folder), or null. */
    public static function zipIdentity(string $path): ?string
    {
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $raw = false;
        try {
            for ($i = 0; $i < min($zip->numFiles, 5000); $i++) {
                $entry = (string) $zip->getNameIndex($i);
                if ($entry === 'app.json' || preg_match('#^[^/]+/app\.json$#', $entry) === 1) {
                    $stat = $zip->statIndex($i);
                    if (! is_array($stat) || (int) ($stat['size'] ?? 0) > 256 * 1024) {
                        return null;
                    }
                    $raw = $zip->getFromIndex($i, 256 * 1024);
                    break;
                }
            }
        } finally {
            $zip->close();
        }
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($json) || ! is_string($json['vendor'] ?? null) || ! is_string($json['name'] ?? null)) {
            return null;
        }

        return strtolower($json['vendor'].'/'.$json['name']);
    }

    public function baseUrl(): string
    {
        $url = rtrim(trim((string) config('wento.marketplace.url', '')), '/');
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
        if ($host === '' || ($scheme !== 'https' && ! ($scheme === 'http' && $local))) {
            return '';
        }

        return $url;
    }

    /** @return array<string, mixed>|null */
    private function cleanRow(mixed $row): ?array
    {
        if (! is_array($row)) {
            return null;
        }
        $vendor = strtolower(trim((string) ($row['vendor'] ?? '')));
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $vendor) !== 1 || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name) !== 1) {
            return null;
        }
        $version = trim((string) ($row['version'] ?? ''));
        if (preg_match('/^\d+(\.\d+){0,3}([-+][0-9A-Za-z.-]{1,40})?$/', $version) !== 1) {
            return null;
        }

        return [
            'id' => $vendor.'/'.$name,
            'vendor' => $vendor,
            'name' => $name,
            'version' => $version,
            'display_name' => mb_substr(strip_tags((string) ($row['display_name'] ?? $name)), 0, 120),
            'sku' => mb_substr(strtolower(trim((string) ($row['sku'] ?? ''))), 0, 120),
            'free' => (bool) ($row['free'] ?? false),
            'sha256' => is_string($row['sha256'] ?? null) ? strtolower($row['sha256']) : null,
            'requires' => mb_substr((string) ($row['requires'] ?? ''), 0, 40),
            'product_id' => (int) ($row['product_id'] ?? 0),
        ];
    }
}
