<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\UrlRewrite;
use App\Domain\Catalog\Services\UrlRedirectService;
use App\Domain\Health\Models\NotFoundPage;
use App\Domain\Seo\StorefrontStructuredData;
use App\Domain\Store\StoreContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Store Health → Not found: storefront addresses that answered 404, with one-step redirects.
 */
class HealthNotFoundController extends Controller
{
    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', NotFoundPage::STATUS_OPEN);
        if (! in_array($status, [NotFoundPage::STATUS_OPEN, NotFoundPage::STATUS_REDIRECTED, NotFoundPage::STATUS_IGNORED], true)) {
            $status = NotFoundPage::STATUS_OPEN;
        }

        $ready = Schema::hasTable('storefront_not_found');
        $paths = $ready ? $this->knownPaths() : [];
        $rows = $ready
            ? NotFoundPage::query()
                ->where('status', $status)
                ->orderByDesc('hits')->orderByDesc('last_seen_at')
                ->adminPaginate()
                ->through(fn (NotFoundPage $row) => [
                    'id' => $row->id,
                    'path' => $row->path,
                    'url' => StorefrontStructuredData::publicUrl(ltrim($row->path, '/')),
                    'hits' => $row->hits,
                    'referrer_host' => $row->referrer_host,
                    'status' => $row->status,
                    'redirect_to' => $row->redirect_to,
                    'first_seen_at' => optional($row->first_seen_at)->toDateTimeString(),
                    'last_seen_at' => optional($row->last_seen_at)->toDateTimeString(),
                    'suggestions' => $status === NotFoundPage::STATUS_OPEN ? $this->suggest($row->path, $paths) : [],
                ])
            : null;

        $counts = $ready
            ? NotFoundPage::query()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all()
            : [];

        return Inertia::render('Health/NotFound', [
            'rows' => $rows,
            'status' => $status,
            'counts' => $counts,
            'ready' => $ready,
        ]);
    }

    public function redirect(Request $request, NotFoundPage $notFound, UrlRedirectService $redirects): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:500'],
        ]);
        $to = $redirects->target((string) $data['to']);
        $from = trim($notFound->path, '/');
        if ($to === $from) {
            throw ValidationException::withMessages(['to' => 'Choose a different page than the missing one.']);
        }
        $redirects->save($from, $to, (string) ($notFound->language_code ?: app()->getLocale()), $notFound->store_id ?: (app(StoreContext::class)->id() ?: null));
        $notFound->forceFill(['status' => NotFoundPage::STATUS_REDIRECTED, 'redirect_to' => '/'.$to])->save();

        return back()->with('success', $notFound->path.' now redirects (301) to /'.$to.'.');
    }

    public function ignore(NotFoundPage $notFound): RedirectResponse
    {
        $notFound->forceFill([
            'status' => $notFound->status === NotFoundPage::STATUS_IGNORED ? NotFoundPage::STATUS_OPEN : NotFoundPage::STATUS_IGNORED,
        ])->save();

        return back()->with('success', $notFound->status === NotFoundPage::STATUS_IGNORED
            ? $notFound->path.' is ignored. It still counts visits but is not reported.'
            : $notFound->path.' is back on the list.');
    }

    public function clear(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.NotFoundPage::STATUS_IGNORED.','.NotFoundPage::STATUS_REDIRECTED],
        ]);
        $deleted = NotFoundPage::query()->where('status', $data['status'])->delete();

        return back()->with('success', $deleted.' entries cleared.');
    }

    /** "/shirts/blue", "shirts/blue" or a full shop URL → "shirts/blue". */
    /**
     * @return list<string>
     */
    protected function knownPaths(): array
    {
        try {
            return UrlRewrite::query()
                ->where('language_code', app()->getLocale())
                ->orderBy('id')
                ->limit(3000)
                ->pluck('request_path')
                ->map(fn ($p) => trim((string) $p, '/'))
                ->filter()
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Up to three existing addresses that look like the missing one (by the last part of the path).
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    protected function suggest(string $missing, array $paths): array
    {
        $needle = $this->slugWords($missing);
        if ($needle === '' || $paths === []) {
            return [];
        }
        $scored = [];
        foreach ($paths as $path) {
            similar_text($needle, $this->slugWords($path), $percent);
            if ($percent >= 55) {
                $scored[$path] = $percent;
            }
        }
        arsort($scored);

        return array_map(fn ($p) => '/'.$p, array_slice(array_keys($scored), 0, 3));
    }

    protected function slugWords(string $path): string
    {
        $last = (string) collect(explode('/', trim($path, '/')))->last();
        $last = (string) preg_replace('/\.(html?)$/i', '', $last);
        // Ids in front of slugs ("12-blue-shirt") say nothing about the product.
        $last = (string) preg_replace('/^\d+-/', '', $last);

        return strtolower(str_replace(['-', '_'], ' ', $last));
    }
}
