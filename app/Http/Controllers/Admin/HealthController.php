<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\Product;
use App\Domain\Health\AiHealthService;
use App\Domain\Health\FindingItems;
use App\Domain\Health\FixService;
use App\Domain\Health\HealthOverview;
use App\Domain\Health\HealthSettings;
use App\Domain\Health\LivePageCheck;
use App\Domain\Health\Models\HealthAiProposal;
use App\Domain\Health\Models\HealthFinding;
use App\Domain\Health\Models\HealthFixJob;
use App\Domain\Health\Models\HealthScan;
use App\Domain\Health\PageSpeedCheck;
use App\Domain\Health\RuleCatalog;
use App\Domain\Health\ScanEngine;
use App\Domain\Installer\ExposedFilesCheck;
use App\Domain\Installer\InstallerService;
use App\Domain\Seo\SeoFixLive;
use App\Domain\Settings\ShopSetting;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class HealthController extends Controller
{
    public function index(HealthOverview $overview): Response
    {
        return Inertia::render('Health/Overview', $overview->payload());
    }

    public function issues(Request $request, HealthOverview $overview): Response
    {
        $severity = trim((string) $request->query('severity', ''));
        $category = trim((string) $request->query('category', ''));
        $status = trim((string) $request->query('status', 'open'));
        $q = trim((string) $request->query('q', ''));

        $query = HealthFinding::query()->latest('id');
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }
        if (in_array($severity, ['critical', 'warning', 'opportunity', 'passed'], true)) {
            $query->where('severity', $severity);
        }
        if (in_array($category, RuleCatalog::CATEGORIES, true)) {
            $query->where('category', $category);
        }
        if ($q !== '') {
            $query->where(function ($builder) use ($q) {
                $builder->where('title', 'like', '%'.$q.'%')
                    ->orWhere('rule_code', 'like', '%'.$q.'%');
            });
        }

        $findings = $query->adminPaginate()->through(
            fn (HealthFinding $f) => $overview->presentFinding($f)
        );

        $counts = [
            'all' => HealthFinding::query()->where('status', 'open')->count(),
            'critical' => HealthFinding::query()->where('status', 'open')->where('severity', 'critical')->count(),
            'warning' => HealthFinding::query()->where('status', 'open')->where('severity', 'warning')->count(),
            'opportunity' => HealthFinding::query()->where('status', 'open')->where('severity', 'opportunity')->count(),
            'passed' => HealthFinding::query()->where('status', 'passed')->count(),
        ];

        return Inertia::render('Health/Issues', [
            'findings' => $findings,
            'counts' => $counts,
            'filters' => compact('severity', 'category', 'status', 'q'),
            'categories' => RuleCatalog::CATEGORIES,
        ]);
    }

    public function issueShow(HealthFinding $finding, HealthOverview $overview, FindingItems $items, FixService $fixes): Response
    {
        $lastFix = HealthFixJob::query()->where('finding_id', $finding->id)->latest('id')->first();

        return Inertia::render('Health/IssueShow', [
            'finding' => $presented = $overview->presentFinding($finding),
            'rule' => RuleCatalog::get($finding->rule_code),
            // What the issue is about, read now: the records, or where the setting lives.
            'affected' => $items->for($finding->rule_code, (array) ($presented['samples'] ?? [])),
            'fix' => FixService::describe($finding->rule_code),
            'lastFix' => $lastFix ? $fixes->presentJob($lastFix) : null,
        ]);
    }

    public function seo(HealthOverview $overview): Response
    {
        $payload = $overview->payload();
        $seo = collect($payload['categories'] ?? [])->firstWhere('id', 'seo');

        return Inertia::render('Health/Seo', [
            'overview' => $payload,
            'seo' => $seo,
            'issues' => HealthFinding::query()->where('status', 'open')->where('category', 'seo')
                ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
                ->limit(20)->get()
                ->map(fn ($f) => $overview->presentFinding($f)),
        ]);
    }

    public function content(HealthOverview $overview): Response
    {
        return $this->categoryPage('Health/Content', 'content', $overview);
    }

    public function images(HealthOverview $overview): Response
    {
        $payload = $overview->payload();
        $images = collect($payload['categories'] ?? [])->firstWhere('id', 'images');
        $oversized = HealthFinding::query()->where('rule_code', 'images.oversized')->where('status', 'open')->first();
        $missingAlt = HealthFinding::query()->where('rule_code', 'images.missing_alt')->where('status', 'open')->first();
        $unused = HealthFinding::query()->where('rule_code', 'images.unused')->where('status', 'open')->first();

        return Inertia::render('Health/Images', [
            'overview' => $payload,
            'category' => $images,
            'stats' => [
                'oversized' => (int) ($oversized?->affected_count ?? 0),
                'missing_alt' => (int) ($missingAlt?->affected_count ?? 0),
                'unused' => (int) ($unused?->affected_count ?? 0),
            ],
            'issues' => HealthFinding::query()->where('status', 'open')->where('category', 'images')
                ->limit(30)->get()->map(fn ($f) => $overview->presentFinding($f)),
        ]);
    }

    public function performance(HealthOverview $overview): Response
    {
        return $this->categoryPage('Health/Performance', 'performance', $overview, [
            'pagespeed' => [
                'enabled' => PageSpeedCheck::enabled(),
                'report' => PageSpeedCheck::last(),
            ],
        ]);
    }

    public function technical(HealthOverview $overview): Response
    {
        return $this->categoryPage('Health/Technical', 'technical', $overview, [
            'exposedFiles' => $this->exposedFilesPayload(ExposedFilesCheck::lastResult()),
        ]);
    }

    /** Re-run the installer's self-test: can /.env, logs or the install draft be downloaded? */
    public function exposedFilesCheck(InstallerService $installer): RedirectResponse
    {
        $report = $installer->checkExposedFiles((string) config('app.url'));
        $exposed = ExposedFilesCheck::exposedLabels($report);

        return back()->with(
            $exposed === [] ? 'success' : 'error',
            $exposed === []
                ? 'No private files could be downloaded from the shop URL.'
                : 'Private files can be downloaded: '.implode(', ', $exposed).'. '.ExposedFilesCheck::fixMessage()
        );
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return array<string, mixed>
     */
    protected function exposedFilesPayload(?array $report): array
    {
        return [
            'checked_at' => $report['checked_at'] ?? null,
            'exposed' => ExposedFilesCheck::exposedLabels($report),
            'results' => collect($report['results'] ?? [])->map(fn ($r) => [
                'label' => (string) ($r['label'] ?? ''),
                'status' => $r['status'] ?? null,
                'exposed' => (bool) ($r['exposed'] ?? false),
                'error' => $r['error'] ?? null,
            ])->values()->all(),
            'fix' => ExposedFilesCheck::fixMessage(),
        ];
    }

    public function cleanup(HealthOverview $overview): Response
    {
        return $this->categoryPage('Health/Cleanup', 'cleanup', $overview);
    }

    public function fixCenter(FixService $fixes): Response
    {
        return Inertia::render('Health/FixCenter', [
            'groups' => $fixes->fixCenterGroups(),
        ]);
    }

    public function aiWorkspace(): Response
    {
        $proposals = HealthAiProposal::query()->latest('id')->adminPaginate()->through(fn (HealthAiProposal $p) => [
            'id' => $p->id,
            'resource_type' => $p->resource_type,
            'resource_id' => $p->resource_id,
            'task_type' => $p->task_type,
            'status' => $p->status,
            'current' => $p->current_content,
            'suggested' => $p->edited_output ?: $p->generated_output,
            'context' => $p->input_context,
            'created_at' => optional($p->created_at)?->toDateTimeString(),
        ]);

        return Inertia::render('Health/AiWorkspace', ['proposals' => $proposals]);
    }

    /**
     * Search and social preview: loads the live page (by product ID/SKU or address) and
     * shows how it looks in Google results and when shared, from the tags it really sends.
     */
    public function pageInspector(Request $request, LivePageCheck $live): Response
    {
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 500));
        $page = null;
        $error = null;
        if ($q !== '') {
            $product = null;
            $isAddress = str_starts_with($q, '/') || preg_match('#^https?://#i', $q);
            if (! $isAddress) {
                $product = ctype_digit($q) ? Product::query()->find((int) $q) : Product::query()->where('sku', $q)->first();
            }
            $target = $isAddress ? $q : ($product ? $live->productPath((int) $product->id) : null);
            if ($target === null) {
                $error = $product ? 'This product has no storefront address yet.' : 'No product with that ID or SKU. You can also enter a page address, for example /1-electronics.';
            } else {
                $result = $live->preview($target);
                if (isset($result['error']) && ! isset($result['status'])) {
                    $error = (string) $result['error'];
                } else {
                    $page = $this->previewPayload($result, $product);
                }
            }
        }

        return Inertia::render('Health/PageInspector', [
            'q' => $q,
            'page' => $page,
            'error' => $error,
        ]);
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    protected function previewPayload(array $r, ?Product $product): array
    {
        $social = is_array($r['social'] ?? null) ? $r['social'] : [];
        $title = (string) ($r['title'] ?? '');
        $description = (string) ($r['description'] ?? '');
        $image = $r['image'] ?? null;
        $checks = [];
        $add = function (string $level, string $text) use (&$checks) {
            $checks[] = ['level' => $level, 'text' => $text];
        };

        if (($r['status'] ?? 0) !== 200) {
            $add('bad', 'The page answers '.($r['error'] ?? 'HTTP '.($r['status'] ?? 0)).'. Google only shows pages that answer 200.');
        }
        if ($title === '') {
            $add('bad', 'No title. Google will make one up.');
        } elseif (mb_strlen($title) > 60) {
            $add('warn', 'The title has '.mb_strlen($title).' characters. Google usually shows about 60, so the end is cut.');
        } else {
            $add('ok', 'Title fits ('.mb_strlen($title).' characters).');
        }
        if ($description === '') {
            $add('bad', 'No meta description. Google picks text from the page.');
        } elseif (mb_strlen($description) > 160) {
            $add('warn', 'The description has '.mb_strlen($description).' characters. Google usually shows about 155.');
        } elseif (mb_strlen($description) < 70) {
            $add('warn', 'The description is short ('.mb_strlen($description).' characters). 120–155 is a good length.');
        } else {
            $add('ok', 'Description length is good ('.mb_strlen($description).' characters).');
        }
        if (is_string($r['robots'] ?? null) && str_contains(strtolower($r['robots']), 'noindex')) {
            $add('bad', 'The page says noindex, so Google will not show it.');
        }
        if (! is_array($image)) {
            $add('warn', 'No share image (og:image). Facebook and WhatsApp show the link without a picture.');
        } elseif ($image['error'] !== null) {
            $add('bad', $image['error']);
        } elseif ($image['width'] !== null && ($image['width'] < 600 || $image['height'] < 315)) {
            $add('warn', 'The share image is '.$image['width'].'×'.$image['height'].' px. Use at least 1200×630 px for a large preview.');
        } else {
            $add('ok', 'Share image loads'.($image['width'] ? ' ('.$image['width'].'×'.$image['height'].' px)' : '').'.');
        }
        if (blank($social['og_title'] ?? null)) {
            $add('info', 'No og:title: social sites use the page title.');
        }

        return [
            'url' => (string) $r['url'],
            'status' => (int) ($r['status'] ?? 0),
            'title' => $title,
            'description' => $description,
            'canonical' => $r['canonical'] ?? null,
            'social' => [
                'title' => (string) (($social['og_title'] ?? '') ?: $title),
                'description' => (string) (($social['og_description'] ?? '') ?: $description),
                'image' => is_array($image) && $image['error'] === null ? $image['url'] : null,
                'site' => strtoupper((string) parse_url((string) $r['url'], PHP_URL_HOST)),
            ],
            'checks' => $checks,
            'edit_href' => $product ? '/admin/products/'.$product->id.'/edit' : null,
        ];
    }

    public function history(): Response
    {
        $scans = HealthScan::query()->latest('id')->adminPaginate()->through(fn (HealthScan $s) => [
            'id' => $s->id,
            'type' => $s->type,
            'status' => $s->status,
            'overall_score' => $s->overall_score,
            'critical_count' => $s->critical_count,
            'warning_count' => $s->warning_count,
            'opportunity_count' => $s->opportunity_count,
            'passed_count' => $s->passed_count,
            'started_at' => optional($s->started_at)?->toDateTimeString(),
            'completed_at' => optional($s->completed_at)?->toDateTimeString(),
            'comparison' => $s->comparison,
            'error' => $s->error,
        ]);

        $fixService = app(FixService::class);
        $fixes = HealthFixJob::query()->latest('id')->limit(40)->get()->map(fn (HealthFixJob $j) => $fixService->presentJob($j, 20) + [
            'fix_type' => $j->fix_type,
            'name' => RuleCatalog::get($j->rule_code)['name'] ?? $j->rule_code,
        ]);

        return Inertia::render('Health/History', [
            'scans' => $scans,
            'fixes' => $fixes,
            'trend' => HealthScan::query()->where('status', 'completed')->latest('id')->limit(12)->get()
                ->sortBy('id')->values()->map(fn ($s) => [
                    'date' => optional($s->completed_at)?->toDateString(),
                    'score' => (int) $s->overall_score,
                ]),
        ]);
    }

    public function settings(): Response
    {
        return Inertia::render('Health/Settings', [
            'settings' => HealthSettings::all(),
            'pagespeedKeySet' => trim((string) ShopSetting::get(PageSpeedCheck::API_KEY, '')) !== '',
        ]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable'],
            'scan_schedule' => ['nullable', 'string', 'max:40'],
            'notify_critical' => ['nullable'],
            'notify_score_drop' => ['nullable'],
            'ai_enabled' => ['nullable'],
            'ai_require_approval' => ['nullable'],
            'ai_tone' => ['nullable', 'string', 'max:40'],
            'images_auto_webp' => ['nullable'],
            'images_keep_original' => ['nullable'],
            'images_max_edge' => ['nullable', 'integer', 'min:256', 'max:8192'],
            'retention_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'pagespeed_enabled' => ['nullable'],
            'pagespeed_api_key' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_\-]*$/'],
            'pagespeed_api_key_clear' => ['nullable', 'boolean'],
        ]);
        HealthSettings::save($data);
        // The key is write-only: an empty field keeps the saved one.
        if ($request->boolean('pagespeed_api_key_clear')) {
            ShopSetting::put(PageSpeedCheck::API_KEY, '');
        } elseif (filled($data['pagespeed_api_key'] ?? null)) {
            ShopSetting::put(PageSpeedCheck::API_KEY, trim((string) $data['pagespeed_api_key']));
        }

        return back()->with('success', 'Store Health settings saved.');
    }

    public function scan(Request $request, ScanEngine $engine): RedirectResponse|JsonResponse
    {
        $type = (string) $request->input('type', 'full');
        $inline = app()->runningUnitTests() || $request->boolean('inline');
        $scan = $engine->start($type, $inline);
        if ($request->wantsJson() || $request->boolean('live')) {
            return response()->json(['scan' => $scan->fresh()]);
        }

        return redirect()->route('admin.health.scan.show', $scan);
    }

    public function scanShow(HealthScan $scan): Response
    {
        return Inertia::render('Health/ScanProgress', [
            'scan' => [
                'id' => $scan->id,
                'uuid' => $scan->uuid,
                'type' => $scan->type,
                'status' => $scan->status,
                'current_step' => $scan->current_step,
                'pages_total' => $scan->pages_total,
                'pages_checked' => $scan->pages_checked,
                'products_checked' => $scan->products_checked,
                'images_checked' => $scan->images_checked,
                'assets_checked' => $scan->assets_checked,
                'overall_score' => $scan->overall_score,
                'critical_count' => $scan->critical_count,
                'warning_count' => $scan->warning_count,
                'opportunity_count' => $scan->opportunity_count,
                'passed_count' => $scan->passed_count,
                'category_scores' => $scan->category_scores,
                'comparison' => $scan->comparison,
                'error' => $scan->error,
                'completed_at' => optional($scan->completed_at)?->toDateTimeString(),
            ],
        ]);
    }

    public function scanStatus(ScanEngine $engine): JsonResponse
    {
        return response()->json(['live' => $engine->live()]);
    }

    public function fix(HealthFinding $finding, FixService $fixes): RedirectResponse
    {
        try {
            $done = $fixes->autoFix($finding);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
        $changed = (int) ($done['result']['fixed'] ?? 0);

        return back()->with('success', $changed > 0
            ? ($done['result']['message'] ?? 'Fix applied.').' The old values are kept: use Undo on this issue or in History to restore them.'
            : (string) ($done['result']['message'] ?? 'Nothing needed changing.'));
    }

    public function undoFix(HealthFixJob $job, FixService $fixes): RedirectResponse
    {
        try {
            $fixes->undo($job);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Fix undone: the old values are back. The issue is open again.');
    }

    public function ignore(Request $request, HealthFinding $finding, FixService $fixes): RedirectResponse
    {
        $mode = (string) $request->input('mode', 'permanent');
        $fixes->ignore($finding, $mode);

        return back()->with('success', 'Issue updated.');
    }

    public function aiGenerate(HealthFinding $finding, AiHealthService $ai): RedirectResponse
    {
        try {
            $ai->generateForFinding($finding);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.health.ai')->with('success', 'AI suggestions generated. Review and approve before applying.');
    }

    public function aiApprove(HealthAiProposal $proposal, AiHealthService $ai): RedirectResponse
    {
        $ai->approve($proposal);

        return back()->with('success', 'Suggestion approved.');
    }

    public function aiApply(HealthAiProposal $proposal, AiHealthService $ai): RedirectResponse
    {
        try {
            $ai->applyProposal($proposal);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'AI suggestion applied.');
    }

    public function status(SeoFixLive $live): JsonResponse
    {
        return $live->status();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function categoryPage(string $component, string $category, HealthOverview $overview, array $extra = []): Response
    {
        $payload = $overview->payload();
        $cat = collect($payload['categories'] ?? [])->firstWhere('id', $category);

        return Inertia::render($component, [
            'overview' => $payload,
            'category' => $cat,
            'issues' => HealthFinding::query()->where('status', 'open')->where('category', $category)
                ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
                ->limit(40)->get()
                ->map(fn ($f) => $overview->presentFinding($f)),
        ] + $extra);
    }
}
