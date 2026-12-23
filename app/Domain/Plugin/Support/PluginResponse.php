<?php

namespace App\Domain\Plugin\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Responses a module controller may return, for apps that cannot use Laravel's response() helper (Safe apps).
 *
 * Return one from indexResponse()/storeResponse() in a ModuleController, or from handle()/show()/store() in a plain
 * controller. Each builds the response from data the app passes in: none reads a file from disk.
 */
final class PluginResponse
{
    /** @param  array<array-key, mixed>  $data */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, self::status($status));
    }

    /**
     * Send bytes the app generated (a PDF from ctx->pdf(), a CSV it built) as a download or inline file.
     */
    public static function file(string $bytes, string $filename, string $mime = 'application/octet-stream', bool $inline = false): Response
    {
        $mime = strtolower(trim($mime));
        if (preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) !== 1 || in_array($mime, ['text/html', 'application/xhtml+xml', 'image/svg+xml'], true)) {
            // Markup served from the shop's own origin could run script there.
            throw new InvalidArgumentException('Use html() for pages; files cannot be served as '.$mime.'.');
        }
        $safeName = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '-', basename($filename)), ' .-') ?: 'download';

        return new Response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$safeName.'"',
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** XML for feeds and sitemaps. Public caches may keep it for $maxAgeSeconds (0 = no caching). */
    public static function xml(string $xml, int $maxAgeSeconds = 0): Response
    {
        return new Response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $maxAgeSeconds > 0 ? 'public, max-age='.min($maxAgeSeconds, 86400) : 'no-cache',
        ]);
    }

    public static function html(string $html, int $status = 200): Response
    {
        return new Response($html, self::status($status), ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /** CSV text with a header row; values are escaped so spreadsheet apps do not run them as formulas. */
    public static function csv(array $rows, string $filename): Response
    {
        $out = '';
        foreach ($rows as $row) {
            $cells = [];
            foreach ((array) $row as $value) {
                $value = is_scalar($value) || $value === null ? (string) $value : json_encode($value);
                if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    $value = "'".$value;
                }
                $cells[] = '"'.str_replace('"', '""', $value).'"';
            }
            $out .= implode(',', $cells)."\r\n";
        }

        return self::file($out, $filename, 'text/csv');
    }

    /** Redirect within this shop only: a path such as /account/plans, never another site. */
    public static function redirect(string $path, int $status = 302): RedirectResponse
    {
        $path = trim($path);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\') || preg_match('/[\x00-\x1f]/', $path) === 1) {
            throw new InvalidArgumentException('Redirect to a path on this shop, such as /account.');
        }

        return new RedirectResponse(\App\Support\WebBase::url($path), in_array($status, [301, 302, 303, 307, 308], true) ? $status : 302);
    }

    private static function status(int $status): int
    {
        return $status >= 200 && $status < 600 ? $status : 200;
    }
}
