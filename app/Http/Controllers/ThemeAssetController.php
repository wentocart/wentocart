<?php

namespace App\Http\Controllers;

use App\Domain\Theme\ThemeRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ThemeAssetController extends Controller
{
    /** @var list<string> */
    protected array $allowed = [
        'css', 'js', 'mjs', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'json', 'txt',
    ];

    /**
     * Security: an SVG opened as a page runs its scripts on the shop's origin. Theme SVGs
     * are images, so they get a CSP that blocks scripts and sandboxes the document.
     */
    protected const SVG_CSP = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox";

    /** @var array<string, string> */
    protected array $mimeTypes = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'mjs' => 'application/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
    ];

    public function __invoke(Request $request, ThemeRegistry $themes, string $theme, string $path): BinaryFileResponse|RedirectResponse
    {
        $code = $themes->canonical($theme);
        $path = str_replace('\\', '/', $path);
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_starts_with($path, '.env')) {
            abort(404);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($ext, $this->allowed, true)) {
            abort(404);
        }

        $publicFile = $themes->publicRoot().DIRECTORY_SEPARATOR.$code.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (! is_file($publicFile) && $themes->isBundled($code)) {
            $publicFile = $themes->bundledRoot().DIRECTORY_SEPARATOR.$code.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
        } elseif (! is_file($publicFile) && $ext === 'svg') {
            // Uploaded themes' SVGs are not published (ThemeInstaller::publishable); serve
            // them from the installed package, only from the folders publishing would copy.
            $manifest = $themes->get($code);
            $first = explode('/', $path)[0];
            if ($manifest && ($path === 'preview.svg' || in_array($first, ['assets', 'dist'], true))) {
                $publicFile = $manifest->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            }
        }

        if (is_file($publicFile)) {
            $isHashed = preg_match('/\.[a-f0-9]{8,}\.(css|js|mjs|woff2?|png|jpe?g|webp|svg)$/i', $path) === 1;
            $headers = [
                'Cache-Control' => $isHashed ? 'public, max-age=31536000, immutable' : 'public, max-age=86400',
            ];
            if (isset($this->mimeTypes[$ext])) {
                $headers['Content-Type'] = $this->mimeTypes[$ext];
            }
            $headers['X-Content-Type-Options'] = 'nosniff';
            if ($ext === 'svg') {
                $headers['Content-Security-Policy'] = self::SVG_CSP;
            }

            return response()->file($publicFile, $headers);
        }

        // 1.1.0 replaced the bundled PNG photos with WebP masters of the same name. Old
        // links (saved settings, child-theme CSS, caches) still work via a permanent redirect.
        if (in_array($ext, ['png', 'jpg', 'jpeg'], true)) {
            $stem = substr($path, 0, -strlen($ext) - 1);
            $webp = $themes->publicRoot().DIRECTORY_SEPARATOR.$code.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $stem).'.webp';
            if (is_file($webp)) {
                $query = $request->getQueryString();

                return redirect(\App\Support\WebBase::url('themes/'.$code.'/'.$stem.'.webp').($query ? '?'.$query : ''), 301)
                    ->header('Cache-Control', 'public, max-age=86400');
            }
        }

        Log::warning('Missing theme asset requested.', ['theme' => $code, 'path' => $path]);
        abort(404);
    }
}
