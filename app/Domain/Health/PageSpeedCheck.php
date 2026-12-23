<?php

namespace App\Domain\Health;

use App\Domain\Settings\ShopSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Google PageSpeed Insights (free, optional, off by default): Google loads the public
 * home and product page on a simulated phone and returns its Lighthouse performance
 * score, plus real-visitor Core Web Vitals (Chrome UX Report) when the page has enough
 * traffic. Only the page address is sent to Google. Nothing is guessed: a page Google
 * cannot reach, or a shop on localhost, is reported as not measured.
 */
final class PageSpeedCheck
{
    public const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    public const ENABLED_KEY = 'health.pagespeed_enabled';

    public const API_KEY = 'health.pagespeed.api_key';

    public const CACHE_KEY = 'health.pagespeed.last';

    public static function enabled(): bool
    {
        return ShopSetting::bool(self::ENABLED_KEY, false);
    }

    /** Google cannot load localhost, private addresses or .test/.local names. */
    public static function isPublicUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || preg_match('/\.(localhost|test|local|internal|lan|invalid|example)$/', $host)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return str_contains($host, '.');
    }

    /**
     * @param  array<string, string>  $pages  label => public URL
     * @return array{measured: bool, reason: ?string, checked_at: string, pages: list<array<string, mixed>>}
     */
    public function run(array $pages): array
    {
        $out = ['measured' => false, 'reason' => null, 'checked_at' => now()->toIso8601String(), 'pages' => []];
        $pages = array_filter($pages, fn ($url) => is_string($url) && $url !== '');
        if ($pages === []) {
            $out['reason'] = 'No storefront page to measure.';

            return $this->remember($out);
        }
        $first = (string) reset($pages);
        if (! self::isPublicUrl($first)) {
            $out['reason'] = 'Google can only measure a shop it can reach on the internet ('.parse_url($first, PHP_URL_HOST).' is local).';

            return $this->remember($out);
        }

        $key = trim((string) ShopSetting::get(self::API_KEY, ''));
        foreach ($pages as $label => $url) {
            $out['pages'][] = $this->measure((string) $label, (string) $url, $key);
        }
        $out['measured'] = collect($out['pages'])->contains(fn ($p) => $p['score'] !== null);
        if (! $out['measured']) {
            $out['reason'] = (string) ($out['pages'][0]['error'] ?? 'Google could not measure the pages.');
        }

        return $this->remember($out);
    }

    /** @return array<string, mixed>|null */
    public static function last(): ?array
    {
        $last = Cache::get(self::CACHE_KEY);

        return is_array($last) ? $last : null;
    }

    /** @return array<string, mixed> */
    protected function measure(string $label, string $url, string $key): array
    {
        $row = ['label' => $label, 'url' => $url, 'score' => null, 'lab' => [], 'field' => null, 'error' => null];
        try {
            $query = ['url' => $url, 'strategy' => 'mobile', 'category' => 'performance'];
            if ($key !== '') {
                $query['key'] = $key;
            }
            $response = Http::timeout(90)->connectTimeout(10)->acceptJson()->get(self::ENDPOINT, $query);
            if (! $response->successful()) {
                $message = (string) ($response->json('error.message') ?? '');
                $row['error'] = $response->status() === 429
                    ? 'Google limits free checks without an API key. Add a free PageSpeed API key in Store health → Settings, or try again later.'
                    : 'Google answered '.$response->status().($message !== '' ? ': '.mb_substr(strip_tags($message), 0, 200) : '.');

                return $row;
            }
            $score = $response->json('lighthouseResult.categories.performance.score');
            $row['score'] = is_numeric($score) ? (int) round((float) $score * 100) : null;
            foreach (['largest-contentful-paint' => 'lcp_ms', 'cumulative-layout-shift' => 'cls', 'total-blocking-time' => 'tbt_ms', 'first-contentful-paint' => 'fcp_ms'] as $audit => $name) {
                $value = $response->json('lighthouseResult.audits.'.$audit.'.numericValue');
                if (is_numeric($value)) {
                    $row['lab'][$name] = $name === 'cls' ? round((float) $value, 3) : (int) round((float) $value);
                }
            }
            $metrics = $response->json('loadingExperience.metrics');
            if (is_array($metrics) && $metrics !== [] && ($response->json('loadingExperience.id') !== null)) {
                $pick = fn (string $m) => isset($metrics[$m]['percentile']) ? ['value' => $metrics[$m]['percentile'], 'category' => (string) ($metrics[$m]['category'] ?? '')] : null;
                $cls = $pick('CUMULATIVE_LAYOUT_SHIFT_SCORE');
                if ($cls) {
                    $cls['value'] = round($cls['value'] / 100, 2);
                }
                $row['field'] = [
                    'overall' => (string) ($response->json('loadingExperience.overall_category') ?? ''),
                    'origin_fallback' => (bool) $response->json('loadingExperience.origin_fallback'),
                    'lcp_ms' => $pick('LARGEST_CONTENTFUL_PAINT_MS'),
                    'inp_ms' => $pick('INTERACTION_TO_NEXT_PAINT'),
                    'cls' => $cls,
                ];
            }
        } catch (Throwable $e) {
            $row['error'] = 'Could not reach Google PageSpeed Insights: '.mb_substr($e->getMessage(), 0, 160);
        }

        return $row;
    }

    /** @param  array<string, mixed>  $out
     * @return array<string, mixed> */
    protected function remember(array $out): array
    {
        Cache::forever(self::CACHE_KEY, $out);

        return $out;
    }
}
