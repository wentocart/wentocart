<?php

namespace App\Domain\Health;

use App\Domain\Health\Models\HealthFinding;
use App\Domain\Health\Models\HealthFixJob;
use App\Domain\Ops\Models\Operation;
use App\Domain\Ops\Models\OperationItem;
use App\Domain\Seo\SeoFixer;
use App\Domain\Seo\SeoFixJournal;
use App\Domain\Store\StoreContext;
use App\Models\Admin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Maps health rule codes to existing SeoFixer jobs where available.
 */
final class FixService
{
    /** @var array<string, string> */
    public const RULE_TO_SEO_FIX = [
        'seo.missing_title' => 'fill_product_titles',
        'seo.title_too_long' => 'trim_product_titles',
        'seo.title_too_short' => 'expand_short_titles',
        'seo.duplicate_title' => 'unique_product_titles',
        'seo.missing_description' => 'fill_product_descriptions',
        'seo.description_too_short' => 'fill_product_descriptions',
        'seo.sitemap_off' => 'enable_sitemap',
        'seo.sitemap_stale' => 'write_robots_sitemap',
        'seo.cms_missing_title' => 'fill_cms_meta',
        'content.missing_description' => 'fill_thin_content',
        'content.thin_description' => 'fill_thin_content',
        'content.missing_focus' => 'fill_product_focus',
        'images.missing_alt' => 'fill_image_alts',
        'images.missing_cover' => 'assign_product_covers',
        'images.old_format' => 'enable_webp',
        'images.missing_derivatives' => 'optimize_images',
        'images.oversized' => 'optimize_images',
        'perf.webp_off' => 'enable_webp',
        'perf.page_weight_images' => 'optimize_images',
        'tech.og_image' => 'set_og_image',
        'tech.default_description' => 'set_default_description',
    ];

    /** What each automatic fix writes, in words the merchant can check before clicking. */
    public const FIX_EXPLAIN = [
        'fill_product_titles' => 'Writes a meta title for each listed product that has none, from the product name and your title pattern (for example "Blue shirt | Your shop"), cut to 60 characters.',
        'trim_product_titles' => 'Cuts each listed meta title to its first 60 characters.',
        'expand_short_titles' => 'Rebuilds each listed short meta title from the product name and your title pattern, and adds the shop name if it is still under 30 characters.',
        'unique_product_titles' => 'Keeps the first product with a repeated meta title as it is and adds " · SKU" to the others, so each title is different.',
        'fill_product_descriptions' => 'Writes a meta description (up to 160 characters) for each listed product from its short description and description; if that is under 70 characters it adds "Shop … at your shop" text.',
        'enable_sitemap' => 'Turns the XML sitemap on (Configure → SEO).',
        'write_robots_sitemap' => 'Adds a "Sitemap:" line with your sitemap address to robots.txt.',
        'fill_cms_meta' => 'For every page in the default language: fills an empty meta title from your title pattern (for example "About Us | Your shop"), an empty meta description with the page text, and empty meta keywords from the title.',
        'fill_thin_content' => 'Adds template text ("Shop … at your shop. See specifications, shipping, and returns…") to the description and short description of each listed product. Review it afterwards.',
        'fill_product_focus' => 'Sets the focus keyword of each listed product to its name (up to 80 characters).',
        'fill_image_alts' => 'Sets the alt text of each listed image to its product name (up to 120 characters).',
        'assign_product_covers' => 'Makes the first gallery image the cover of each listed product.',
        'enable_webp' => 'Turns WebP image output on (Configure → Images).',
        'optimize_images' => 'Creates the missing resized and WebP files next to each original. Originals are not changed.',
        'set_og_image' => 'Sets the cover photo of your first enabled product as the share image used when a page has none.',
        'set_default_description' => 'Writes "Shop <your shop> for quality products, fast checkout, and order tracking." as the shop-wide meta description.',
    ];

    /** @return array{id: string, explain: string}|null */
    public static function describe(string $ruleCode): ?array
    {
        $fixId = self::RULE_TO_SEO_FIX[$ruleCode] ?? null;

        return $fixId === null ? null : ['id' => $fixId, 'explain' => self::FIX_EXPLAIN[$fixId] ?? 'Updates the listed records.'];
    }

    /**
     * Undo a Store health fix from its backup (the old values SeoFixJournal kept), and
     * reopen the issue.
     */
    public function undo(HealthFixJob $job): HealthFixJob
    {
        $operationId = (int) ($job->applied_data['operation_id'] ?? 0);
        if ($job->status !== 'completed' || $operationId < 1) {
            throw new InvalidArgumentException($job->status === 'rolled_back'
                ? 'This fix was already undone.'
                : 'This fix has no backup to restore (it changed nothing, or it ran before backups were linked).');
        }
        app(SeoFixJournal::class)->rollback($operationId);
        $job->update(['status' => 'rolled_back', 'rolled_back_at' => now()]);
        if ($job->finding_id) {
            HealthFinding::query()->whereKey($job->finding_id)->update(['status' => 'open', 'resolved_at' => null]);
        }
        HealthOverview::flush();

        return $job->fresh() ?? $job;
    }

    /**
     * A fix run for the admin: what it did and each change (old → new) from its backup.
     *
     * @return array<string, mixed>
     */
    public function presentJob(HealthFixJob $job, int $changeLimit = 50): array
    {
        $operationId = (int) ($job->applied_data['operation_id'] ?? 0);
        $operation = $operationId > 0 ? Operation::query()->with('items')->find($operationId) : null;
        $changes = $operation ? $operation->items->take($changeLimit)->map(fn (OperationItem $item) => [
            'label' => (string) $item->label,
            'before' => $this->fieldsText($item->before_state['fields'] ?? []),
            'after' => $this->fieldsText($item->after_state['fields'] ?? []),
            'undone' => (bool) $item->rolled_back,
        ])->values()->all() : [];

        return [
            'id' => $job->id,
            'rule_code' => $job->rule_code,
            'finding_id' => $job->finding_id,
            'status' => $job->status,
            'message' => (string) ($job->applied_data['message'] ?? ''),
            'changed' => $operation ? $operation->items->count() : (int) ($job->applied_data['fixed'] ?? 0),
            'changes' => $changes,
            'can_undo' => $job->status === 'completed' && $operation !== null && $operation->rolled_back_at === null,
            'created_at' => optional($job->created_at)?->toDateTimeString(),
            'error' => $job->error,
        ];
    }

    /** @param  mixed  $fields */
    private function fieldsText($fields): string
    {
        if (! is_array($fields)) {
            return '';
        }
        if (array_key_exists('key', $fields) && array_key_exists('value', $fields)) {
            $fields = [$fields['key'] => $fields['value']];
        }
        if (isset($fields['created']) && is_array($fields['created'])) {
            return $fields['created'] === [] ? '(no files)' : count($fields['created']).' new files';
        }
        $out = [];
        foreach ($fields as $column => $value) {
            $text = $value === null || $value === '' ? '(empty)' : mb_strimwidth((string) (is_scalar($value) ? $value : json_encode($value)), 0, 160, '…');
            $out[] = str_replace('_', ' ', (string) $column).': '.$text;
        }

        return implode(' · ', $out);
    }

    public function autoFix(HealthFinding $finding): array
    {
        $fixId = self::RULE_TO_SEO_FIX[$finding->rule_code] ?? null;
        if (! $fixId) {
            throw new InvalidArgumentException('This issue cannot be fixed automatically.');
        }

        $admin = Auth::guard('admin')->user();
        $job = HealthFixJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'store_id' => app(StoreContext::class)->id() ?: null,
            'finding_id' => $finding->id,
            'rule_code' => $finding->rule_code,
            'fix_type' => 'AUTO_FIX',
            'status' => 'running',
            'created_by' => $admin instanceof Admin ? $admin->id : null,
            'started_at' => now(),
            'rollback_supported' => true,
        ]);

        try {
            $finding->update(['status' => 'fixing']);
            $result = app(SeoFixer::class)->apply($fixId);
            $job->update([
                'status' => 'completed',
                'completed_at' => now(),
                'applied_data' => $result,
            ]);
            $finding->update([
                'status' => 'resolved',
                'resolved_at' => now(),
            ]);
            HealthOverview::flush();

            return ['job' => $job->fresh(), 'result' => $result];
        } catch (Throwable $e) {
            $job->update(['status' => 'failed', 'error' => $e->getMessage(), 'completed_at' => now()]);
            $finding->update(['status' => 'open']);
            throw $e;
        }
    }

    public function ignore(HealthFinding $finding, string $mode = 'permanent'): HealthFinding
    {
        if ($mode === 'snooze_7') {
            $finding->update(['status' => 'snoozed', 'snoozed_until' => now()->addDays(7), 'ignored_at' => now()]);
        } elseif ($mode === 'snooze_30') {
            $finding->update(['status' => 'snoozed', 'snoozed_until' => now()->addDays(30), 'ignored_at' => now()]);
        } else {
            $finding->update(['status' => 'accepted_risk', 'ignored_at' => now()]);
        }
        HealthOverview::flush();

        return $finding->fresh() ?? $finding;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fixCenterGroups(): array
    {
        $open = HealthFinding::query()->where('status', 'open')
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->get();
        $quick = $ai = $bulk = $manual = [];
        foreach ($open as $f) {
            $caps = $f->fix_capabilities ?? [];
            $row = app(HealthOverview::class)->presentFinding($f);
            if (array_intersect(['AUTO_FIX'], $caps)) {
                $quick[] = $row;
            } elseif (array_intersect(['AI_FIX', 'AI_BULK_FIX'], $caps)) {
                $ai[] = $row;
            } elseif (array_intersect(['BULK_FIX'], $caps)) {
                $bulk[] = $row;
            } else {
                $manual[] = $row;
            }
        }

        return [
            'quick' => $quick,
            'ai' => $ai,
            'bulk' => $bulk,
            'manual' => $manual,
        ];
    }
}
