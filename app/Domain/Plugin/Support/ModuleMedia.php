<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Catalog\Services\UnusedImageService;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Security\RasterImageUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sandboxed media and file upload helper for extensions.
 */
class ModuleMedia
{
    public function __construct(protected PluginManifest $manifest) {}

    /**
     * Clean an uploaded-file record from a hosted image or file field (path, url, name, mime, size) so it can be
     * saved. Only files this app uploaded are kept; anything else becomes an empty array.
     *
     * @return array{path: string, url: string, name: string, mime?: string, size?: int}|array{}
     */
    public function uploadRecord(mixed $value): array
    {
        return ExtensionUpload::ownedRecord($this->manifest->vendor, $this->manifest->name, $value) ?? [];
    }

    /** Delete a file this app uploaded through a hosted field. Records pointing anywhere else are ignored. */
    public function deleteUpload(mixed $value): void
    {
        ExtensionUpload::deleteOwned($this->manifest->vendor, $this->manifest->name, $value);
    }

    public function storePublicImage(UploadedFile $file, string $subFolder = 'uploads', int $maxKb = 4096): string
    {
        $folder = 'extensions/'.$this->manifest->vendor.'/'.$this->manifest->name.'/'.trim(preg_replace('/[^a-zA-Z0-9_-]/', '', $subFolder) ?: 'uploads', '/');

        return RasterImageUpload::storePublic($file, $folder, max(64, $maxKb));
    }

    /**
     * Uploaded pictures and whether the shop still mentions them anywhere (requires media.clean).
     *
     * Looks through all text of the database once, so call it from a button or a task, not on every page.
     *
     * @return list<array{key: string, path: string, url: string, files: int, bytes: int, changed: int, used: bool}>
     */
    public function pictures(?string $folder = null, bool $unusedOnly = true): array
    {
        $this->assertCanClean();
        $service = app(UnusedImageService::class);
        $mentioned = $service->mentioned($this->ownTables());
        $out = [];
        foreach ($service->pictures($folder) as $key => $row) {
            $used = $service->isUsed((string) $key, $mentioned);
            if ($used && $unusedOnly) {
                continue;
            }
            $path = $row['path'] !== '' ? $row['path'] : $row['files'][0];
            $out[] = ['key' => (string) $key, 'path' => $path, 'url' => '/storage/'.$path, 'files' => count($row['files']), 'bytes' => $row['bytes'], 'changed' => $row['changed'], 'used' => $used];
        }

        return $out;
    }

    /** @return list<string> folders with pictures (requires media.clean) */
    public function pictureFolders(): array
    {
        $this->assertCanClean();

        return app(UnusedImageService::class)->folders();
    }

    /**
     * Take unused pictures out of the shop (requires media.clean). Each is checked again right before; used ones and
     * ones younger than an hour stay. The files wait in a private folder until purgePicture() or restorePicture().
     *
     * @param  list<string>  $keys  keys from pictures(), up to 500
     * @return array<string, array{trash: string, files: int, bytes: int}> by key, only what was moved
     */
    public function trashPictures(array $keys): array
    {
        $this->assertCanClean();
        $service = app(UnusedImageService::class);
        $mentioned = $service->mentioned($this->ownTables());
        $out = [];
        foreach (array_slice(array_values(array_unique(array_map('strval', $keys))), 0, 500) as $key) {
            $files = $service->isUsed($key, $mentioned) ? [] : $service->filesOf($key);
            if ($files === []) {
                continue;
            }
            $bytes = $young = 0;
            foreach ($files as $file) {
                $bytes += Storage::disk('public')->size($file);
                $young = max($young, Storage::disk('public')->lastModified($file));
            }
            if ($young > time() - 3600) {
                continue;
            }
            $id = Str::lower(Str::random(24));
            $service->toTrash($files, $this->trashFolder().'/'.$id);
            $out[$key] = ['trash' => $id, 'files' => count($files), 'bytes' => $bytes];
        }

        return $out;
    }

    /** Put a picture back from the private folder. False when it is not there any more. */
    public function restorePicture(string $trash): bool
    {
        $this->assertCanClean();

        return $this->trashId($trash) && app(UnusedImageService::class)->fromTrash($this->trashFolder().'/'.$trash) !== [];
    }

    /** Delete a picture in the private folder for good. */
    public function purgePicture(string $trash): bool
    {
        $this->assertCanClean();

        return $this->trashId($trash) && Storage::disk('local')->deleteDirectory($this->trashFolder().'/'.$trash);
    }

    private function trashId(string $trash): bool
    {
        return preg_match('/^[a-z0-9]{24}$/', $trash) === 1 && Storage::disk('local')->exists($this->trashFolder().'/'.$trash);
    }

    private function trashFolder(): string
    {
        return 'extensions/'.$this->manifest->vendor.'/'.$this->manifest->name.'/picture-trash';
    }

    private function ownTables(): string
    {
        return 'x_'.str_replace('-', '_', $this->manifest->vendor.'_'.$this->manifest->name).'_';
    }

    private function assertCanClean(): void
    {
        if (! $this->manifest->can(Capabilities::MEDIA_CLEAN)) {
            throw new \InvalidArgumentException('This app did not declare '.Capabilities::MEDIA_CLEAN.'.');
        }
    }

    public function storePrivateFile(UploadedFile $file, string $subFolder = 'files', int $maxKb = 10240): string
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['file' => $file->getErrorMessage() ?: 'Upload failed.']);
        }
        if ($file->getSize() > max(64, $maxKb) * 1024) {
            throw ValidationException::withMessages(['file' => 'Uploaded file exceeds the maximum allowed size.']);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');
        $blocked = (array) config('wento.attachments.blocked_extensions', ['php', 'phtml', 'phar', 'exe', 'sh', 'cgi', 'js', 'html', 'htm', 'svg', 'htaccess']);
        $allowed = (array) config('wento.attachments.extensions', ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip', 'csv', 'gif', 'jpg', 'jpeg', 'png', 'webp']);

        if ($ext === '' || in_array($ext, $blocked, true) || ! in_array($ext, $allowed, true)) {
            throw ValidationException::withMessages(['file' => 'That file extension is not permitted.']);
        }

        $folder = 'extensions/'.$this->manifest->vendor.'/'.$this->manifest->name.'/'.trim(preg_replace('/[^a-zA-Z0-9_-]/', '', $subFolder) ?: 'files', '/');
        $name = Str::uuid()->toString().'.'.$ext;

        return (string) Storage::disk('local')->putFileAs($folder, $file, $name);
    }
}
