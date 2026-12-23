<?php

namespace App\Domain\Catalog\Services;

use App\Domain\Catalog\Support\CatalogMediaUrl;
use App\Domain\Settings\ObjectStorageSettings;
use App\Support\WebBase;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Width-based WebP copies of shop images for srcset (320 / 640 / 1280 / 1920 px).
 *
 * For "dir/name.ext" this writes "dir/name-w{W}.webp" next to the original plus a small
 * "dir/name.variants.json" manifest with the source size and the widths on disk. The
 * original file is never changed: it stays the zoom / download copy and the fallback
 * whenever a copy is missing. Copies are never wider than the source.
 *
 * Works on the shop media disk (uploads under /storage) and on files under public/
 * (bundled theme art under /themes). Missing copies are made after the response is
 * sent, so a page never waits for image work and never breaks while it is pending.
 */
class ResponsiveImages
{
    /** @var list<int> */
    public const WIDTHS = [320, 640, 1280, 1920];

    public const QUALITY = 82;

    public const MANIFEST_VERSION = 1;

    protected const MAX_BYTES = 20 * 1024 * 1024;

    protected const MAX_SIDE_PX = 8000;

    protected const MAX_PIXELS = 25000000;

    protected const RASTER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Lazy copies scheduled per PHP process (bounds post-response work on big pages). */
    protected const LAZY_LIMIT = 24;

    /** @var array<string, array<string, mixed>|false> */
    protected static array $memo = [];

    protected static int $scheduled = 0;

    // ------------------------------------------------------------------ naming

    public static function variantPath(string $path, int $width): string
    {
        return self::stem($path).'-w'.$width.'.webp';
    }

    public static function manifestPath(string $path): string
    {
        return self::stem($path).'.variants.json';
    }

    protected static function stem(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $dot = strrpos($path, '.');
        $slash = strrpos($path, '/');
        if ($dot === false || ($slash !== false && $dot < $slash)) {
            return $path;
        }

        return substr($path, 0, $dot);
    }

    public static function isRaster(string $path): bool
    {
        $ext = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));

        return in_array($ext, self::RASTER_EXTENSIONS, true);
    }

    // -------------------------------------------------------------- generation

    /**
     * Make the copies for a file on the shop media disk. Idempotent: an up-to-date
     * manifest means nothing is written unless $force is true.
     *
     * @return array<string, mixed>|null manifest, or null when the file cannot be read as an image
     */
    public function generate(?string $path, bool $force = false): ?array
    {
        $path = $this->diskRelative($path);
        if ($path === null || ! $this->gdReady()) {
            return null;
        }
        $disk = $this->disk();
        try {
            if (! $disk->exists($path)) {
                return null;
            }
            $size = (int) $disk->size($path);
        } catch (Throwable) {
            return null;
        }
        if ($this->manifestOwnedBySibling($disk, $path)) {
            return null;
        }
        if (! $force) {
            $current = $this->readManifest($disk, $path);
            if ($current !== null && (int) ($current['bytes'] ?? -1) === $size && $this->variantsPresent($disk, $path, $current)) {
                return $current;
            }
        }
        try {
            $bytes = $disk->get($path);
        } catch (Throwable) {
            return null;
        }
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $result = $this->encode($bytes, basename($path));
        if ($result === null) {
            return null;
        }
        try {
            foreach ($result['files'] as $width => $data) {
                $disk->put(self::variantPath($path, (int) $width), $data);
            }
            $this->removeStale($disk, $path, $result['manifest']);
            $disk->put(self::manifestPath($path), json_encode($result['manifest'], JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            return null;
        }
        self::$memo['disk:'.$path] = $result['manifest'];

        return $result['manifest'];
    }

    /**
     * Same as generate() for a file under public/ (bundled theme art).
     *
     * @return array<string, mixed>|null
     */
    public function generatePublic(string $relative, bool $force = false): ?array
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || str_contains($relative, '..') || ! self::isRaster($relative)) {
            return null;
        }

        return $this->generateFile(public_path($relative), $force);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function generateFile(string $absolute, bool $force = false): ?array
    {
        if (! is_file($absolute) || ! self::isRaster($absolute) || ! $this->gdReady()) {
            return null;
        }
        $size = (int) @filesize($absolute);
        $manifestFile = self::manifestPath($absolute);
        if (is_file($manifestFile)) {
            $current = json_decode((string) @file_get_contents($manifestFile), true);
            $owner = is_array($current) ? (string) ($current['source'] ?? '') : '';
            if ($owner !== '' && $owner !== basename($absolute) && is_file(dirname($absolute).'/'.$owner)) {
                // "logo.png" and "logo.jpeg" share a stem: the first one keeps the copies.
                return null;
            }
        }
        if (! $force && is_file($manifestFile)) {
            $current = json_decode((string) @file_get_contents($manifestFile), true);
            if (is_array($current) && (int) ($current['bytes'] ?? -1) === $size && $this->localVariantsPresent($absolute, $current)) {
                return $current;
            }
        }
        $bytes = @file_get_contents($absolute);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }
        $result = $this->encode($bytes, basename($absolute));
        if ($result === null) {
            return null;
        }
        foreach ($result['files'] as $width => $data) {
            if (@file_put_contents(self::variantPath($absolute, (int) $width), $data) === false) {
                return null;
            }
        }
        foreach (self::WIDTHS as $width) {
            if (! in_array($width, $result['manifest']['widths'], true) && is_file(self::variantPath($absolute, $width))) {
                @unlink(self::variantPath($absolute, $width));
            }
        }
        @file_put_contents($manifestFile, json_encode($result['manifest'], JSON_UNESCAPED_SLASHES));
        self::$memo = [];

        return $result['manifest'];
    }

    /**
     * Copy an image (and its ready-made copies, when they sit next to it) onto the media
     * disk. Used by the demo installer so a fresh shop needs no image work at all.
     */
    public function copyWithVariants(string $absoluteSource, string $diskPath): bool
    {
        if (! is_file($absoluteSource)) {
            return false;
        }
        $disk = $this->disk();
        try {
            $disk->put($diskPath, (string) file_get_contents($absoluteSource));
            $manifestFile = self::manifestPath($absoluteSource);
            $manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
            if (is_array($manifest) && $this->localVariantsPresent($absoluteSource, $manifest)) {
                foreach ((array) ($manifest['widths'] ?? []) as $width) {
                    $disk->put(self::variantPath($diskPath, (int) $width), (string) file_get_contents(self::variantPath($absoluteSource, (int) $width)));
                }
                $manifest['source'] = basename($diskPath);
                $disk->put(self::manifestPath($diskPath), json_encode($manifest, JSON_UNESCAPED_SLASHES));
                self::$memo['disk:'.$diskPath] = $manifest;

                return true;
            }
        } catch (Throwable) {
            return false;
        }
        // The master is in place; copies are optional (made now, or lazily later).
        $this->generate($diskPath);

        return true;
    }

    /** Local-folder version of copyWithVariants() (theme pack aliases such as home/hero-1). */
    public function copyFileWithVariants(string $absoluteSource, string $absoluteDest): bool
    {
        if (! is_file($absoluteSource) || ! @copy($absoluteSource, $absoluteDest)) {
            return false;
        }
        $manifestFile = self::manifestPath($absoluteSource);
        $manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
        if (is_array($manifest) && $this->localVariantsPresent($absoluteSource, $manifest)) {
            foreach ((array) ($manifest['widths'] ?? []) as $width) {
                @copy(self::variantPath($absoluteSource, (int) $width), self::variantPath($absoluteDest, (int) $width));
            }
            $manifest['source'] = basename($absoluteDest);
            @file_put_contents(self::manifestPath($absoluteDest), json_encode($manifest, JSON_UNESCAPED_SLASHES));
            self::$memo = [];

            return true;
        }
        $this->generateFile($absoluteDest);

        return true;
    }

    /**
     * Replace a PNG/JPEG photo with a same-name WebP master (alpha kept). Returns the new
     * path, or null when the file could not be converted (the original is then kept).
     */
    public function convertToWebpMaster(string $absolute, int $quality = self::QUALITY): ?string
    {
        if (! is_file($absolute) || ! $this->gdReady()) {
            return null;
        }
        $bytes = (string) @file_get_contents($absolute);
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || strlen($bytes) > self::MAX_BYTES || ($info[0] * $info[1]) > self::MAX_PIXELS) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        if (($info['mime'] ?? '') === 'image/jpeg') {
            $image = self::orient($image, $bytes);
        }
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $target = self::stem($absolute).'.webp';
        $ok = @imagewebp($image, $target, $quality);
        imagedestroy($image);
        if (! $ok || ! is_file($target) || filesize($target) === 0) {
            @unlink($target);

            return null;
        }
        @unlink($absolute);

        return $target;
    }

    public function deleteVariants(?string $path): void
    {
        $path = $this->diskRelative($path);
        if ($path === null) {
            return;
        }
        $disk = $this->disk();
        $files = [self::manifestPath($path)];
        foreach (self::WIDTHS as $width) {
            $files[] = self::variantPath($path, $width);
        }
        $manifest = $this->readManifest($disk, $path);
        foreach ((array) ($manifest['widths'] ?? []) as $width) {
            $files[] = self::variantPath($path, (int) $width);
        }
        try {
            $disk->delete(array_values(array_unique($files)));
        } catch (Throwable) {
        }
        unset(self::$memo['disk:'.$path]);
    }

    // ------------------------------------------------------------ presentation

    /**
     * srcset data for an image stored on the media disk (e.g. "catalog/products/1/a.jpg").
     * Returns null while copies do not exist yet (they are made after the response),
     * so callers keep using the original URL.
     *
     * @return array{src: string, srcset: string, width: int, height: int, type: string}|null
     */
    public function present(?string $path): ?array
    {
        if (! is_string($path) || $path === '') {
            return null;
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '//')) {
            return null;
        }
        if (str_starts_with($path, '/')) {
            return $this->presentUrl($path);
        }
        $path = $this->diskRelative($path);
        if ($path === null) {
            return null;
        }
        $manifest = $this->cachedDiskManifest($path);
        if ($manifest === null) {
            $this->scheduleDisk($path);

            return null;
        }

        return $this->build($manifest, $path, fn (string $relative) => CatalogMediaUrl::url($relative));
    }

    /**
     * srcset data for a site URL such as "/themes/classic/assets/merchant/banners/9.webp"
     * or "/storage/theme-media/1/hero.jpg". A legacy ".png" theme URL whose file was
     * replaced by a ".webp" master resolves to the WebP copy.
     *
     * @return array{src: string, srcset: string, width: int, height: int, type: string}|null
     */
    public function presentUrl(?string $url): ?array
    {
        $relative = $this->siteRelative($url);
        if ($relative === null) {
            return null;
        }
        if (str_starts_with($relative, 'storage/')) {
            return $this->present(substr($relative, strlen('storage/')));
        }
        if (! str_starts_with($relative, 'themes/') && ! str_starts_with($relative, 'images/')) {
            return null;
        }
        $relative = self::publicReplacement($relative) ?? $relative;
        $absolute = public_path($relative);
        $key = 'public:'.$relative;
        if (! array_key_exists($key, self::$memo)) {
            $manifest = null;
            $file = self::manifestPath($absolute);
            if (is_file($file)) {
                $decoded = json_decode((string) @file_get_contents($file), true);
                $manifest = is_array($decoded) && ($decoded['source'] ?? null) === basename($relative) ? $decoded : null;
            }
            $this->remember($key, $manifest ?? false);
        }
        $manifest = self::$memo[$key] ?: null;
        if ($manifest === null) {
            if (is_file($absolute)) {
                $this->schedulePublic($relative);
            }

            return null;
        }

        return $this->build($manifest, $relative, fn (string $rel) => WebBase::url($rel));
    }

    /**
     * Media-disk path of the widest copy no wider than $maxWidth (for og:image / JSON-LD,
     * where one URL is needed). Null when no copy exists yet. Never schedules work.
     */
    public function variantFor(?string $path, int $maxWidth = 1280): ?string
    {
        $path = $this->diskRelative($path);
        if ($path === null) {
            return null;
        }
        $manifest = $this->cachedDiskManifest($path);
        if ($manifest === null) {
            return null;
        }
        $best = null;
        foreach ((array) ($manifest['widths'] ?? []) as $width) {
            if ((int) $width <= $maxWidth && ($best === null || (int) $width > $best)) {
                $best = (int) $width;
            }
        }
        if (! empty($manifest['source_in_srcset']) && (int) ($manifest['width'] ?? 0) <= $maxWidth && (int) $manifest['width'] > (int) $best) {
            return $path;
        }

        return $best !== null ? self::variantPath($path, $best) : null;
    }

    /**
     * One shareable file for social cards and structured data: the admin-configured
     * sized copy when present, else a 1280 px srcset copy, else the original.
     */
    public function shareablePath(string $path, string $type = 'large'): string
    {
        try {
            $sized = app(ImageOptimizer::class)->publicPath($path, $type);
        } catch (Throwable) {
            $sized = null;
        }
        if (is_string($sized) && $sized !== '' && $sized !== $path) {
            return $sized;
        }

        return $this->variantFor($path) ?? $path;
    }

    /**
     * When a bundled theme PNG/JPEG was replaced by a WebP master of the same name,
     * return the WebP path (relative to public/). Null when the original still exists.
     */
    public static function publicReplacement(string $relative): ?string
    {
        $relative = ltrim($relative, '/');
        if (! preg_match('#^themes/.+\.(png|jpe?g)$#i', $relative)) {
            return null;
        }
        if (is_file(public_path($relative))) {
            return null;
        }
        $webp = self::stem($relative).'.webp';

        return is_file(public_path($webp)) ? $webp : null;
    }

    /**
     * Map every local image URL inside theme settings to its srcset data.
     *
     * @return array<string, array{src: string, srcset: string, width: int, height: int, type: string}>
     */
    public function presentSettings(mixed $settings, int $limit = 80): array
    {
        $out = [];
        $walk = function (mixed $value, string $key = '') use (&$walk, &$out, $limit): void {
            if (count($out) >= $limit) {
                return;
            }
            if (is_array($value)) {
                foreach ($value as $childKey => $item) {
                    $walk($item, is_string($childKey) ? $childKey : $key);
                }

                return;
            }
            // Content images only (slides, banners, tiles); logos and favicons are tiny.
            if (! preg_match('/image|banner|photo|background/i', $key) || preg_match('/logo|favicon|icon/i', $key)) {
                return;
            }
            if (! is_string($value) || $value === '' || isset($out[$value]) || strlen($value) > 500) {
                return;
            }
            if (! str_starts_with($value, '/') || ! self::isRaster($value)) {
                return;
            }
            $meta = $this->presentUrl($value);
            if ($meta !== null) {
                $out[$value] = $meta;
            }
        };
        $walk($settings);

        return $out;
    }

    /**
     * Replace legacy bundled ".png" theme URLs (removed in 1.1.0) with their WebP masters.
     */
    public static function upgradeLegacyUrls(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::upgradeLegacyUrls($item);
            }

            return $value;
        }
        if (! is_string($value) || ! preg_match('#/themes/[^"\'\s?]+\.(png|jpe?g)(\?[^"\'\s]*)?$#i', $value)) {
            return $value;
        }
        $query = '';
        $path = $value;
        if (($q = strpos($value, '?')) !== false) {
            $query = substr($value, $q);
            $path = substr($value, 0, $q);
        }
        $pos = strpos($path, '/themes/');
        $replacement = self::publicReplacement(substr($path, $pos + 1));
        if ($replacement === null) {
            return $value;
        }

        return substr($path, 0, $pos + 1).$replacement.$query;
    }

    // --------------------------------------------------------------- internals

    /**
     * @param  array<string, mixed>  $manifest
     * @param  callable(string): string  $url
     * @return array{src: string, srcset: string, width: int, height: int, type: string}|null
     */
    protected function build(array $manifest, string $path, callable $url): ?array
    {
        $width = (int) ($manifest['width'] ?? 0);
        $height = (int) ($manifest['height'] ?? 0);
        if ($width <= 0 || $height <= 0) {
            return null;
        }
        $candidates = [];
        foreach ((array) ($manifest['widths'] ?? []) as $w) {
            $candidates[(int) $w] = $url(self::variantPath($path, (int) $w));
        }
        if (! empty($manifest['source_in_srcset'])) {
            $candidates[$width] = $url($path);
        }
        if ($candidates === []) {
            return null;
        }
        ksort($candidates);
        $srcset = [];
        foreach ($candidates as $w => $candidateUrl) {
            $srcset[] = $candidateUrl.' '.$w.'w';
        }
        $src = $candidates[640] ?? end($candidates);
        foreach ($candidates as $w => $candidateUrl) {
            if ($w >= 640) {
                $src = $candidateUrl;
                break;
            }
        }

        return [
            'src' => $src,
            'srcset' => implode(', ', $srcset),
            'width' => $width,
            'height' => $height,
            'type' => 'image/webp',
        ];
    }

    /**
     * Decode once, write every width below the source, plus a full-width WebP when the
     * source itself is not a compact web format.
     *
     * @return array{manifest: array<string, mixed>, files: array<int, string>}|null
     */
    protected function encode(string $bytes, string $sourceName): ?array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info)) {
            return null;
        }
        [$w, $h] = [(int) ($info[0] ?? 0), (int) ($info[1] ?? 0)];
        if ($w <= 0 || $h <= 0 || $w > self::MAX_SIDE_PX || $h > self::MAX_SIDE_PX || $w * $h > self::MAX_PIXELS) {
            return null;
        }
        $mime = (string) ($info['mime'] ?? '');
        if ($mime === 'image/gif') {
            // Animated GIFs would lose their animation; keep the original only.
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        if ($mime === 'image/jpeg') {
            $image = self::orient($image, $bytes);
        }
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $srcW = imagesx($image);
        $srcH = imagesy($image);

        $files = [];
        foreach (self::WIDTHS as $target) {
            if ($target >= $srcW) {
                continue;
            }
            $data = $this->resizeToWebp($image, $srcW, $srcH, $target);
            if ($data !== null) {
                $files[$target] = $data;
            }
        }

        // Top of the ladder: the source size itself (never upscaled). Re-use the source
        // when it is already a WebP/JPEG no larger than a fresh WebP would be.
        $sourceInSrcset = false;
        if ($srcW <= max(self::WIDTHS)) {
            if ($mime === 'image/webp') {
                $sourceInSrcset = true;
            } else {
                $native = $this->resizeToWebp($image, $srcW, $srcH, $srcW);
                if ($mime === 'image/jpeg' && ($native === null || strlen($native) >= strlen($bytes))) {
                    $sourceInSrcset = true;
                } elseif ($native !== null) {
                    $files[$srcW] = $native;
                }
            }
        }
        imagedestroy($image);

        if ($files === [] && ! $sourceInSrcset) {
            return null;
        }
        ksort($files);

        return [
            'manifest' => [
                'v' => self::MANIFEST_VERSION,
                'source' => $sourceName,
                'bytes' => strlen($bytes),
                'width' => $srcW,
                'height' => $srcH,
                'widths' => array_keys($files),
                'source_in_srcset' => $sourceInSrcset,
            ],
            'files' => $files,
        ];
    }

    protected function resizeToWebp(\GdImage $source, int $srcW, int $srcH, int $targetW): ?string
    {
        $targetW = min($targetW, $srcW);
        $targetH = max(1, (int) round($srcH * $targetW / max(1, $srcW)));
        $canvas = imagecreatetruecolor($targetW, $targetH);
        if ($canvas === false) {
            return null;
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
        $bytes = null;
        try {
            ob_start();
            $ok = imagewebp($canvas, null, self::QUALITY);
            $bytes = ob_get_clean();
        } catch (Throwable) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            $ok = false;
        }
        imagedestroy($canvas);

        return $ok && is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * Apply the EXIF orientation of a JPEG so copies are upright (GD drops EXIF, which
     * also strips camera / GPS metadata from every copy).
     */
    public static function orient(\GdImage $image, string $jpegBytes): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }
        try {
            $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($jpegBytes));
        } catch (Throwable) {
            return $image;
        }
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $rotated = match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };
        if ($rotated === false) {
            return $image;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($rotated, IMG_FLIP_HORIZONTAL);
        }

        return $rotated;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    protected function variantsPresent(Filesystem $disk, string $path, array $manifest): bool
    {
        if ((int) ($manifest['v'] ?? 0) !== self::MANIFEST_VERSION || ($manifest['source'] ?? null) !== basename($path)) {
            return false;
        }
        foreach ((array) ($manifest['widths'] ?? []) as $width) {
            if (! $disk->exists(self::variantPath($path, (int) $width))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    protected function localVariantsPresent(string $absolute, array $manifest): bool
    {
        if ((int) ($manifest['v'] ?? 0) !== self::MANIFEST_VERSION || ($manifest['source'] ?? null) !== basename($absolute)) {
            return false;
        }
        foreach ((array) ($manifest['widths'] ?? []) as $width) {
            if (! is_file(self::variantPath($absolute, (int) $width))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    protected function removeStale(Filesystem $disk, string $path, array $manifest): void
    {
        $stale = [];
        foreach (self::WIDTHS as $width) {
            if (! in_array($width, $manifest['widths'], true)) {
                $stale[] = self::variantPath($path, $width);
            }
        }
        $old = $this->readManifest($disk, $path);
        foreach ((array) ($old['widths'] ?? []) as $width) {
            if (! in_array((int) $width, $manifest['widths'], true)) {
                $stale[] = self::variantPath($path, (int) $width);
            }
        }
        $stale = array_values(array_filter(array_unique($stale), fn (string $file) => $disk->exists($file)));
        if ($stale !== []) {
            $disk->delete($stale);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readManifest(Filesystem $disk, string $path): ?array
    {
        try {
            $file = self::manifestPath($path);
            if (! $disk->exists($file)) {
                return null;
            }
            $decoded = json_decode((string) $disk->get($file), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) && ($decoded['source'] ?? null) === basename($path) ? $decoded : null;
    }

    protected function manifestOwnedBySibling(Filesystem $disk, string $path): bool
    {
        try {
            $file = self::manifestPath($path);
            if (! $disk->exists($file)) {
                return false;
            }
            $decoded = json_decode((string) $disk->get($file), true);
            $owner = is_array($decoded) ? (string) ($decoded['source'] ?? '') : '';
            $dir = dirname($path);

            return $owner !== '' && $owner !== basename($path) && $disk->exists(($dir === '.' ? '' : $dir.'/').$owner);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function cachedDiskManifest(string $path): ?array
    {
        $key = 'disk:'.$path;
        if (! array_key_exists($key, self::$memo)) {
            $this->remember($key, $this->readManifest($this->disk(), $path) ?? false);
        }

        return self::$memo[$key] ?: null;
    }

    /**
     * @param  array<string, mixed>|false  $value
     */
    protected function remember(string $key, array|false $value): void
    {
        if (count(self::$memo) > 4000) {
            self::$memo = [];
        }
        self::$memo[$key] = $value;
    }

    public static function flushMemo(): void
    {
        self::$memo = [];
        self::$scheduled = 0;
    }

    protected function scheduleDisk(string $path): void
    {
        if (! self::isRaster($path) || ! $this->claim('disk:'.$path)) {
            return;
        }
        try {
            if (! $this->disk()->exists($path)) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        dispatch(function () use ($path) {
            app(ResponsiveImages::class)->generate($path);
        })->afterResponse();
    }

    protected function schedulePublic(string $relative): void
    {
        if (! self::isRaster($relative) || ! is_writable(dirname(public_path($relative))) || ! $this->claim('public:'.$relative)) {
            return;
        }
        dispatch(function () use ($relative) {
            app(ResponsiveImages::class)->generatePublic($relative);
        })->afterResponse();
    }

    /** One lazy job per image per 10 minutes, and a small cap per request. */
    protected function claim(string $key): bool
    {
        if (! $this->gdReady() || self::$scheduled >= self::LAZY_LIMIT) {
            return false;
        }
        try {
            if (! Cache::add('wento:img-variants:'.md5($key), 1, 600)) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        self::$scheduled++;

        return true;
    }

    /** Normalise "/storage/x", "storage/x" or "x" to a media-disk path. */
    protected function diskRelative(?string $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }
        if ($path === '' || str_contains($path, '..') || str_contains($path, '://') || ! self::isRaster($path)) {
            return null;
        }

        return $path;
    }

    /** "/shop/themes/x.png?v=4" → "themes/x.png" (strips the install base path and query). */
    protected function siteRelative(?string $url): ?string
    {
        if (! is_string($url) || $url === '' || ! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        $base = rtrim(WebBase::installPath(), '/');
        if ($base !== '' && str_starts_with($path, $base.'/')) {
            $path = substr($path, strlen($base));
        }
        $path = ltrim($path, '/');
        if ($path === '' || str_contains($path, '..') || ! self::isRaster($path)) {
            return null;
        }

        return $path;
    }

    protected function disk(): Filesystem
    {
        return ObjectStorageSettings::disk();
    }

    protected function gdReady(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagewebp');
    }
}
