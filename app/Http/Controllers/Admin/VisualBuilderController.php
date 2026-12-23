<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Cms\CmsBlockCatalog;
use App\Domain\Cms\Models\CmsPage;
use App\Domain\Localization\Models\Language;
use App\Http\Controllers\Controller;
use App\Http\Middleware\StorefrontPageCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VisualBuilderController extends Controller
{
    public function index(Request $request): Response
    {
        $locale = Language::defaultCode();
        $pages = CmsPage::query()
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (CmsPage $p) => [
                'id' => $p->id,
                'title' => $p->translations->first()?->title ?? ('Page #'.$p->id),
                'slug' => $p->translations->first()?->slug ?? '',
                'blocks' => is_array($p->blocks) ? $p->blocks : [],
            ]);

        $selectedId = $request->integer('page_id') ?: ($pages->first()['id'] ?? null);

        return Inertia::render('Design/VisualBuilder', [
            'pages' => $pages->values(),
            'selected_page_id' => $selectedId,
            'block_types' => CmsBlockCatalog::TYPES,
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page_id' => ['required', 'integer', 'exists:cms_pages,id'],
            'blocks' => ['required', 'array'],
        ]);

        $page = CmsPage::query()->findOrFail((int) $data['page_id']);
        $clean = CmsBlockCatalog::sanitize($data['blocks']);
        $page->forceFill(['blocks' => $clean])->save();

        StorefrontPageCache::purgeStore();

        return response()->json([
            'page_id' => $page->id,
            'blocks' => $clean,
            'html_preview' => CmsBlockCatalog::renderHtml($clean),
        ]);
    }
}
