<?php

namespace App\Domain\Installer;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Self-test: asks the shop's own URL for files that must never be served.
 *
 * When the web root is the project folder and the server ignores .htaccess
 * (nginx, IIS, Apache without AllowOverride), /.env, storage/logs and the
 * install draft folder can be downloaded. This never throws and never blocks:
 * a probe that cannot connect counts as "not exposed / not checked".
 */
final class ExposedFilesCheck
{
    public const FIX_DOC = 'docs/deploy/nginx-wentocart.conf';

    public const INSTALL_DOC = 'docs/INSTALL.md';

    private const TIMEOUT = 3;

    private const CONNECT_TIMEOUT = 2;

    private const MAX_REDIRECTS = 3;

    /** Hard cap on the whole check so a slow host cannot stall the installer. */
    private const BUDGET_SECONDS = 10;

    public static function resultPath(): string
    {
        return storage_path('app/security/exposed-files-check.json');
    }

    /**
     * @return array{checked_at: string, base_url: string, exposed: bool, results: list<array{key: string, label: string, path: string, url: string, status: int|null, exposed: bool, error: string|null}>}
     */
    public function run(?string $baseUrl = null): array
    {
        $base = rtrim(trim((string) ($baseUrl ?? config('app.url'))), '/');
        $results = [];
        $started = microtime(true);
        $markers = [];

        try {
            $marker = 'wento-exposure-probe-'.Str::random(24);
            $markers['log'] = storage_path('logs/'.$marker.'.log');
            $markers['draft'] = storage_path('framework/'.$marker.'.json');
            foreach ($markers as $path) {
                File::ensureDirectoryExists(dirname($path));
                @file_put_contents($path, $marker);
            }

            $probes = [
                ['key' => 'env', 'label' => '.env (database password, APP_KEY)', 'path' => '.env', 'match' => static fn (string $body): bool => (bool) preg_match('/^\s*(APP_KEY|DB_PASSWORD|DB_CONNECTION|APP_ENV)\s*=/m', $body)],
                ['key' => 'log', 'label' => 'storage/logs/*.log (error logs)', 'path' => 'storage/logs/'.basename($markers['log']), 'match' => static fn (string $body): bool => str_contains($body, $marker)],
                ['key' => 'draft', 'label' => 'storage/framework/install-draft.json (installer answers)', 'path' => 'storage/framework/'.basename($markers['draft']), 'match' => static fn (string $body): bool => str_contains($body, $marker)],
            ];

            foreach ($probes as $probe) {
                $row = [
                    'key' => $probe['key'],
                    'label' => $probe['label'],
                    'path' => '/'.$probe['path'],
                    'url' => $base.'/'.$probe['path'],
                    'status' => null,
                    'exposed' => false,
                    'error' => null,
                ];
                if (! $this->validBase($base)) {
                    $row['error'] = 'Shop URL is not set.';
                } elseif (microtime(true) - $started > self::BUDGET_SECONDS) {
                    $row['error'] = 'Skipped: the shop did not answer in time.';
                } else {
                    try {
                        $response = $this->fetch($row['url']);
                        $row['status'] = $response?->status();
                        $row['exposed'] = $response !== null
                            && $response->status() === 200
                            && ($probe['match'])((string) $response->body());
                    } catch (Throwable $e) {
                        $row['error'] = Str::limit($e->getMessage(), 160);
                    }
                }
                // Never keep the body (it could be the real .env).
                $results[] = $row;
            }
        } catch (Throwable $e) {
            report($e);
        } finally {
            foreach ($markers as $path) {
                @unlink($path);
            }
        }

        $report = [
            'checked_at' => now()->toIso8601String(),
            'base_url' => $base,
            'exposed' => collect($results)->contains(fn (array $r): bool => $r['exposed']),
            'results' => $results,
        ];
        $this->store($report);

        return $report;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function lastResult(): ?array
    {
        $path = self::resultPath();
        if (! is_file($path)) {
            return null;
        }
        $json = json_decode((string) @file_get_contents($path), true);

        return is_array($json) ? $json : null;
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return list<string>
     */
    public static function exposedLabels(?array $report): array
    {
        return collect($report['results'] ?? [])
            ->filter(fn ($r): bool => is_array($r) && ($r['exposed'] ?? false) === true)
            ->map(fn (array $r): string => (string) $r['label'])
            ->values()
            ->all();
    }

    public static function fixMessage(): string
    {
        return 'Your web server serves private files from the shop folder. Point the site at the public/ folder, '
            .'or add the deny rules from '.self::FIX_DOC.' (nginx) / the security note in '.self::INSTALL_DOC
            .' (IIS, Apache without AllowOverride All). Then change the database password and APP_KEY.';
    }

    /**
     * GET without automatic redirects; follow at most a few hops on the same host.
     */
    private function fetch(string $url): ?Response
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = Http::withoutRedirecting()
                ->timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->withHeaders(['User-Agent' => 'WentoCart-SelfCheck'])
                ->get($url);

            if (! $response->redirect()) {
                return $response;
            }
            $location = (string) $response->header('Location');
            if ($location === '') {
                return $response;
            }
            $next = $this->resolve($url, $location);
            if ($next === null || strtolower((string) parse_url($next, PHP_URL_HOST)) !== $host) {
                return $response;
            }
            $url = $next;
        }

        return null;
    }

    private function resolve(string $from, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        if (str_starts_with($location, '//')) {
            return null;
        }
        $parts = parse_url($from);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $dir = rtrim(dirname((string) ($parts['path'] ?? '/')), '/');

        return $origin.$dir.'/'.$location;
    }

    private function validBase(string $base): bool
    {
        return (bool) preg_match('#^https?://[^/\s]+#i', $base);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function store(array $report): void
    {
        try {
            File::ensureDirectoryExists(dirname(self::resultPath()));
            File::put(self::resultPath(), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            // Read-only storage: the caller still gets the report.
        }
    }
}
