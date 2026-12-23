<?php

namespace App\Domain\Settings;

use Dompdf\Dompdf;
use Dompdf\Options;

final class DocumentPdf
{
    public function output(string $html, string $paper = 'a4'): string
    {
        $dompdf = new Dompdf($this->options());
        $dompdf->loadHtml($this->localizeAssets($html));
        $dompdf->setPaper($paper, 'portrait');
        $dompdf->render();

        return $dompdf->output() ?: '';
    }

    public function options(): Options
    {
        $options = new Options;
        // Security: never let dompdf fetch URLs. Document HTML carries customer-supplied
        // text, and remote fetching turned an <img>/CSS url() into a server-side request
        // (SSRF) whenever staff rendered the PDF. Images that live on this shop (public/
        // or the public storage disk) are embedded from disk instead; see localizeAssets().
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->setChroot($this->localRoots());
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        return $options;
    }

    /**
     * Rewrite src="..." and url(...) references that point at this shop's own public files
     * (e.g. "/storage/logo.png" or "https://this-shop/storage/logo.png") to local file
     * paths so logos keep rendering with remote fetching off. Other URLs are left as-is
     * and are simply not loaded.
     */
    public function localizeAssets(string $html): string
    {
        $html = (string) preg_replace_callback(
            '/(\bsrc\s*=\s*)(["\'])(.*?)\2/is',
            function (array $m) {
                $local = $this->localPath(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5));

                return $m[1].$m[2].($local !== null ? e($local) : $m[3]).$m[2];
            },
            $html,
        );

        return (string) preg_replace_callback(
            '/\burl\(\s*(["\']?)([^"\')]+)\1\s*\)/i',
            fn (array $m) => 'url('.$m[1].($this->localPath(trim($m[2])) ?? $m[2]).$m[1].')',
            $html,
        );
    }

    protected function localPath(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, 'data:')) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        if (isset($parts['host'])) {
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if (! in_array($scheme, ['http', 'https', ''], true) || ! in_array(strtolower($parts['host']), $this->shopHosts(), true)) {
                return null;
            }
        } elseif (isset($parts['scheme'])) {
            return null;
        }

        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if ($path === '' || ! str_starts_with($path, '/') || str_contains($path, "\0")) {
            return null;
        }

        $candidates = [public_path(ltrim($path, '/'))];
        // Folder installs: the URL may carry the app's base path before /storage/...
        if (preg_match('#/storage/(.+)$#', $path, $m)) {
            $candidates[] = storage_path('app/public/'.$m[1]);
        }

        foreach ($candidates as $candidate) {
            $real = realpath($candidate);
            if ($real === false || ! is_file($real)) {
                continue;
            }
            // Windows paths use backslashes, which are escapes in CSS url(); dompdf takes forward slashes.
            $real = $this->forwardSlashes($real);
            if (preg_match('/["\'()<>\\\\]/', $real)) {
                continue;
            }
            foreach ($this->localRoots() as $root) {
                if (str_starts_with($real, $this->forwardSlashes($root).'/')) {
                    return $real;
                }
            }
        }

        return null;
    }

    protected function forwardSlashes(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    /** @return list<string> */
    protected function localRoots(): array
    {
        // dompdf's own directory stays allowed (bundled fonts); then this shop's public files.
        $defaults = (array) (new Options)->getChroot();

        return array_values(array_unique(array_filter(array_map(
            fn (string $dir) => realpath($dir) ?: null,
            [...$defaults, public_path(), storage_path('app/public')],
        ))));
    }

    /** @return list<string> */
    protected function shopHosts(): array
    {
        $hosts = [];
        foreach ([config('app.url'), config('filesystems.disks.public.url')] as $url) {
            $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }
        if (app()->bound('request')) {
            $host = request()->getHost();
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return array_values(array_unique($hosts));
    }
}
