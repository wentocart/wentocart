<?php

namespace App\Domain\Plugin\Distribution;

use App\Domain\Catalog\Models\Attachment;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Services\AttachmentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

/**
 * Extension distribution: a WentoCart shop that sells extensions (such as the official marketplace)
 * publishes them to other shops' "Browse marketplace" tab for one-click install.
 *
 * Any enabled, visible product with a .zip file that holds a valid app.json is an extension. Free ones
 * (the zip is a public document on the product) can be downloaded by any shop; paid ones are listed
 * with a link to buy. Nothing is published unless the merchant turns distribution on.
 */
final class ExtensionDistribution
{
    private const ID = '/^[a-z0-9][a-z0-9-]{0,63}$/';

    /** Largest zip offered (bytes). */
    public const MAX_ZIP_BYTES = 50 * 1024 * 1024;

    public static function enabled(): bool
    {
        return (bool) config('wento.marketplace.distribute', false);
    }

    /**
     * Newest version of each extension.
     *
     * @return list<array{id: string, vendor: string, name: string, version: string, display_name: string, type: string, description: string, free: bool, price: float, product_id: int, sku: string, product_url: string, sha256: ?string, size: ?int}>
     */
    public function catalog(): array
    {
        $minutes = max(1, (int) config('wento.marketplace.distribute_cache_minutes', 10));

        return Cache::remember('wento:ext-dist:catalog', now()->addMinutes($minutes), fn () => $this->build());
    }

    /** @return array<string, mixed>|null */
    public function find(string $vendor, string $name): ?array
    {
        $id = strtolower($vendor).'/'.strtolower($name);
        foreach ($this->catalog() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Local path of the zip for a free catalog entry (a temporary copy for remote disks; caller deletes it
     * when $temporary is true).
     *
     * @return array{path: string, temporary: bool}|null
     */
    public function zipFor(array $entry): ?array
    {
        if (empty($entry['free']) || empty($entry['attachment_id'])) {
            return null;
        }
        $attachment = Attachment::query()->find((int) $entry['attachment_id']);

        return $attachment ? $this->localCopy($attachment) : null;
    }

    public function forget(): void
    {
        Cache::forget('wento:ext-dist:catalog');
    }

    /** @return list<array<string, mixed>> */
    private function build(): array
    {
        $roles = app(AttachmentService::class);
        $best = [];

        Product::query()
            ->enabled()
            ->visibleIn('catalog')
            ->whereHas('attachments', fn ($q) => $q->where('original_filename', 'like', '%.zip'))
            ->with(['attachments' => fn ($q) => $q->where('original_filename', 'like', '%.zip')])
            ->orderBy('id')
            ->chunkById(100, function ($products) use ($roles, &$best) {
                foreach ($products as $product) {
                    foreach ($product->attachments as $attachment) {
                        $manifest = $this->manifestOf($attachment);
                        if ($manifest === null) {
                            continue;
                        }
                        $free = $roles->roleOf($attachment->pivot?->role, $product) === AttachmentService::ROLE_DOCUMENT;
                        $id = $manifest['vendor'].'/'.$manifest['name'];
                        $row = [
                            'id' => $id,
                            'vendor' => $manifest['vendor'],
                            'name' => $manifest['name'],
                            'version' => $manifest['version'],
                            'display_name' => $manifest['display_name'],
                            'type' => $manifest['type'],
                            'description' => $manifest['description'],
                            'requires' => $manifest['requires'],
                            'free' => $free,
                            'price' => round((float) $product->price, 2),
                            'product_id' => (int) $product->id,
                            'sku' => (string) $product->sku,
                            'product_url' => $this->productUrl($product),
                            // Only free zips are downloadable, so only they publish a checksum.
                            'sha256' => $free ? $manifest['sha256'] : null,
                            'size' => $free ? $manifest['size'] : null,
                            'attachment_id' => (int) $attachment->id,
                        ];
                        $current = $best[$id] ?? null;
                        if ($current === null || version_compare($row['version'], $current['version'], '>')
                            || ($row['version'] === $current['version'] && $row['free'] && ! $current['free'])) {
                            $best[$id] = $row;
                        }
                    }
                }
            });

        ksort($best);

        return array_values($best);
    }

    /**
     * app.json of a zip (cached per file revision), or null when the file is not an extension.
     *
     * @return array{vendor: string, name: string, version: string, display_name: string, type: string, description: string, requires: string, sha256: string, size: int}|null
     */
    private function manifestOf(Attachment $attachment): ?array
    {
        $key = 'wento:ext-dist:zip:'.$attachment->id.':'.($attachment->updated_at?->timestamp ?? 0).':'.(int) $attachment->file_size;

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['ok'] ? $cached['manifest'] : null;
        }

        $manifest = null;
        $copy = null;
        try {
            if ((int) $attachment->file_size > self::MAX_ZIP_BYTES) {
                throw new \RuntimeException('too large');
            }
            $copy = $this->localCopy($attachment);
            if ($copy !== null) {
                $manifest = $this->readManifest($copy['path']);
            }
        } catch (Throwable $e) {
            Log::info('Extension distribution skipped attachment '.$attachment->id.': '.$e->getMessage());
        } finally {
            if ($copy !== null && $copy['temporary']) {
                @unlink($copy['path']);
            }
        }

        Cache::put($key, ['ok' => $manifest !== null, 'manifest' => $manifest], now()->addDays(30));

        return $manifest;
    }

    /** @return array<string, mixed>|null */
    private function readManifest(string $path): ?array
    {
        $size = (int) @filesize($path);
        if ($size <= 0 || $size > self::MAX_ZIP_BYTES) {
            return null;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            // app.json at the root, or inside a single top folder ("wtsstripe/app.json").
            // Read at most 256 KB: a compressed bomb named app.json must not exhaust memory.
            $raw = false;
            for ($i = 0; $i < min($zip->numFiles, 5000); $i++) {
                $entry = (string) $zip->getNameIndex($i);
                if ($entry === 'app.json' || preg_match('#^[^/]+/app\.json$#', $entry) === 1) {
                    $stat = $zip->statIndex($i);
                    if (is_array($stat) && (int) ($stat['size'] ?? 0) <= 256 * 1024) {
                        $raw = $zip->getFromIndex($i, 256 * 1024);
                    }
                    break;
                }
            }
        } finally {
            $zip->close();
        }
        if (! is_string($raw) || strlen($raw) > 256 * 1024) {
            return null;
        }
        $json = json_decode($raw, true);
        if (! is_array($json)) {
            return null;
        }
        $vendor = strtolower(trim((string) ($json['vendor'] ?? '')));
        $name = strtolower(trim((string) ($json['name'] ?? '')));
        $version = trim((string) ($json['version'] ?? ''));
        if (preg_match(self::ID, $vendor) !== 1 || preg_match(self::ID, $name) !== 1
            || preg_match('/^\d+(\.\d+){0,3}([-+][0-9A-Za-z.-]{1,40})?$/', $version) !== 1) {
            return null;
        }

        return [
            'vendor' => $vendor,
            'name' => $name,
            'version' => $version,
            'display_name' => mb_substr(trim(strip_tags((string) ($json['display_name'] ?? $json['title'] ?? $name))), 0, 120),
            'type' => mb_substr(trim((string) ($json['type'] ?? '')), 0, 30),
            'description' => mb_substr(trim(strip_tags((string) ($json['description'] ?? ''))), 0, 500),
            'requires' => mb_substr(trim((string) ($json['requires']['wentocart'] ?? $json['requires_wentocart'] ?? '')), 0, 40),
            'sha256' => (string) hash_file('sha256', $path),
            'size' => $size,
        ];
    }

    /** @return array{path: string, temporary: bool}|null */
    private function localCopy(Attachment $attachment): ?array
    {
        $disk = Storage::disk((string) ($attachment->disk ?: 'local'));
        $path = (string) $attachment->storage_path;
        if ($path === '' || ! $disk->exists($path)) {
            return null;
        }
        try {
            $local = $disk->path($path);
            if (is_file($local)) {
                return ['path' => $local, 'temporary' => false];
            }
        } catch (Throwable) {
            // Remote disk: copy below.
        }
        $tmp = tempnam(sys_get_temp_dir(), 'wento-dist-');
        if ($tmp === false) {
            return null;
        }
        $in = $disk->readStream($path);
        $out = fopen($tmp, 'wb');
        if (! is_resource($in) || ! is_resource($out)) {
            @unlink($tmp);

            return null;
        }
        stream_copy_to_stream($in, $out, self::MAX_ZIP_BYTES + 1);
        fclose($in);
        fclose($out);

        return ['path' => $tmp, 'temporary' => true];
    }

    private function productUrl(Product $product): string
    {
        $slug = (string) ($product->translation()?->slug ?? '');

        return rtrim((string) config('app.url'), '/').'/'.(int) $product->id.($slug !== '' ? '-'.rawurlencode($slug) : '');
    }
}
