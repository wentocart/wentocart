<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\UrlRedirect;
use App\Domain\Catalog\Services\UrlRedirectService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 301 redirects over the web service, so a migration connector can send each old
 * address (on the old domain, any form) to the new page. POST takes one redirect or
 * `redirects: [...]` (up to 500); each row reports created/updated or its error, so one
 * bad row does not stop the batch. A target can be a path or a product/category/CMS
 * page/brand id, which avoids guessing the new address.
 */
class WebserviceRedirectsController extends Controller
{
    public const MAX_BATCH = 500;

    public function index(Request $request): JsonResponse
    {
        $query = UrlRedirect::query()->orderBy('id');
        if (filled($request->query('from'))) {
            $query->where('from_path', trim((string) $request->query('from'), '/'));
        }
        if (filled($request->query('language_code'))) {
            $query->where('language_code', (string) $request->query('language_code'));
        }
        $page = $query->paginate(min(200, max(1, (int) $request->query('per_page', 50))));

        return response()->json([
            'data' => collect($page->items())->map(fn (UrlRedirect $r) => $this->row($r))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request, UrlRedirectService $redirects): JsonResponse
    {
        $batch = $request->has('redirects');
        $rowRules = [
            'from' => ['required', 'string', 'max:500'],
            'to' => ['nullable', 'string', 'max:500', 'required_without_all:to_type'],
            'to_type' => ['nullable', 'string', Rule::in(UrlRedirectService::TARGET_TYPES), 'required_with:to_id'],
            'to_id' => ['nullable', 'integer', 'min:1', 'required_with:to_type'],
            'language_code' => ['nullable', 'string', 'max:12'],
        ];
        if ($batch) {
            $request->validate(['redirects' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH]]);
            $rows = array_values((array) $request->input('redirects'));
        } else {
            $rows = [$request->only(array_keys($rowRules))];
        }

        $results = [];
        foreach ($rows as $i => $row) {
            $results[] = ['index' => $i, 'from' => is_array($row) ? ($row['from'] ?? null) : null] + $this->saveRow(is_array($row) ? $row : [], $rowRules, $redirects);
        }

        if (! $batch) {
            $result = $results[0];

            return isset($result['errors'])
                ? response()->json(['error' => collect($result['errors'])->flatten()->first(), 'errors' => $result['errors']], 422)
                : response()->json(['data' => $result['data'], 'status' => $result['status']], $result['status'] === 'created' ? 201 : 200);
        }

        $failed = count(array_filter($results, fn ($r) => isset($r['errors'])));

        return response()->json([
            'data' => $results,
            'meta' => ['saved' => count($results) - $failed, 'failed' => $failed],
        ], $failed === count($results) ? 422 : 200);
    }

    public function destroy(UrlRedirect $redirect): JsonResponse
    {
        $redirect->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    private function saveRow(array $row, array $rules, UrlRedirectService $redirects): array
    {
        $validator = validator($row, $rules);
        if ($validator->fails()) {
            return ['errors' => $validator->errors()->toArray()];
        }
        try {
            $language = filled($row['language_code'] ?? null) ? (string) $row['language_code'] : null;
            [$from, $language] = $redirects->source((string) $row['from'], $language);
            if (filled($row['to_type'] ?? null)) {
                $to = $redirects->entityPath((string) $row['to_type'], (int) $row['to_id'], $language);
                if ($to === null) {
                    throw ValidationException::withMessages(['to_id' => 'That '.$row['to_type'].' has no storefront address in language '.$language.'.']);
                }
            } else {
                $to = $redirects->target((string) $row['to']);
            }
            $redirect = $redirects->save($from, $to, $language);
        } catch (ValidationException $e) {
            return ['errors' => $e->errors()];
        }

        return ['status' => $redirect->wasRecentlyCreated ? 'created' : 'updated', 'data' => $this->row($redirect)];
    }

    /** @return array<string, mixed> */
    private function row(UrlRedirect $r): array
    {
        return [
            'id' => $r->id,
            'from' => '/'.$r->from_path,
            'to' => '/'.$r->to_path,
            'language_code' => $r->language_code,
            'store_id' => $r->store_id,
        ];
    }
}
