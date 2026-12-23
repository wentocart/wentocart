<?php

namespace App\Domain\Plugin\Support;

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
