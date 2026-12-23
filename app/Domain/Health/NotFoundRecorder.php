<?php

namespace App\Domain\Health;

use App\Domain\Health\Models\NotFoundPage;
use App\Domain\Store\StoreContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Counts storefront 404s for Store Health → Not found.
 *
 * Cheap and quiet: one indexed upsert per 404, never throws, ignores asset-looking paths
 * (scanners probing /wp-login.php or missing .png files are not pages anyone links to).
 */
class NotFoundRecorder
{
    /** Stop adding new paths once this many are stored; existing ones keep counting. */
    public const MAX_ROWS = 5000;

    protected static ?bool $tableExists = null;

    public function record(Request $request, string $path, string $locale): void
    {
        try {
            $path = '/'.trim($path, '/');
            if (! $this->worthRecording($request, $path)) {
                return;
            }
            if (static::$tableExists === null) {
                static::$tableExists = Schema::hasTable('storefront_not_found');
            }
            if (! static::$tableExists) {
                return;
            }

            $storeId = (int) (app(StoreContext::class)->id() ?: 0);
            $hash = sha1($path);
            $referrer = $this->referrerHost($request);
            $row = NotFoundPage::query()->where('store_id', $storeId)->where('path_hash', $hash)->first();
            if ($row) {
                $row->forceFill([
                    'hits' => $row->hits + 1,
                    'last_seen_at' => now(),
                    'referrer_host' => $referrer ?? $row->referrer_host,
                ])->save();

                return;
            }
            if (NotFoundPage::query()->count() >= self::MAX_ROWS) {
                return;
            }
            NotFoundPage::query()->create([
                'store_id' => $storeId,
                'path' => $path,
                'path_hash' => $hash,
                'language_code' => mb_substr($locale, 0, 12),
                'hits' => 1,
                'referrer_host' => $referrer,
                'status' => NotFoundPage::STATUS_OPEN,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        } catch (Throwable) {
            // Logging a 404 must never break the 404 page.
        }
    }

    public static function reset(): void
    {
        static::$tableExists = null;
    }

    protected function worthRecording(Request $request, string $path): bool
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || mb_strlen($path) > 500) {
            return false;
        }
        if (str_contains((string) $request->userAgent(), LivePageCheck::USER_AGENT)) {
            return false;
        }
        // Files (images, scripts, .php probes) are not pages; .html/.htm addresses are.
        if (preg_match('/\.([a-z0-9]{1,6})$/i', $path, $m) && ! in_array(strtolower($m[1]), ['html', 'htm'], true)) {
            return false;
        }

        return true;
    }

    protected function referrerHost(Request $request): ?string
    {
        $host = parse_url((string) $request->headers->get('referer', ''), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? mb_substr(strtolower($host), 0, 190) : null;
    }
}
