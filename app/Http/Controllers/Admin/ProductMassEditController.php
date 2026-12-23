<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\Product;
use App\Domain\Localization\Models\Language;
use App\Http\Controllers\Controller;
use App\Support\Hooks\HookManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ProductMassEditController extends Controller
{
    public function index(Request $request): Response
    {
        $q = trim($request->string('q')->toString());
        $locale = Language::defaultCode();

        $products = Product::query()
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('sku', 'like', "%{$q}%")
                        ->orWhereHas('translations', fn ($t) => $t->where('name', 'like', "%{$q}%"));
                });
            })
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->translations->first()?->name ?? '',
                'price' => (float) $p->price,
                'compare_price' => $p->compare_price !== null ? (float) $p->compare_price : null,
                'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : null,
                'stock_qty' => (int) $p->stock_qty,
                'is_enabled' => (bool) $p->is_enabled,
            ]);

        return Inertia::render('Catalog/Products/MassEdit', [
            'products' => $products,
            'filters' => ['q' => $q],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:200'],
            'rows.*.id' => ['required', 'integer', 'exists:products,id'],
            'rows.*.sku' => ['sometimes', 'string', 'max:120'],
            'rows.*.name' => ['sometimes', 'string', 'max:255'],
            'rows.*.price' => ['sometimes', 'numeric', 'min:0'],
            'rows.*.compare_price' => ['nullable', 'numeric', 'min:0'],
            'rows.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'rows.*.stock_qty' => ['sometimes', 'integer', 'min:0'],
            'rows.*.is_enabled' => ['sometimes', 'boolean'],
        ]);

        $locale = Language::defaultCode();
        $updated = 0;

        DB::transaction(function () use ($data, $locale, &$updated) {
            foreach ($data['rows'] as $row) {
                $product = Product::query()->find((int) $row['id']);
                if (! $product) {
                    continue;
                }

                $fields = [];
                foreach (['sku', 'price', 'compare_price', 'cost_price', 'stock_qty', 'is_enabled'] as $key) {
                    if (array_key_exists($key, $row)) {
                        $fields[$key] = $row[$key];
                    }
                }
                if ($fields !== []) {
                    $product->forceFill($fields)->save();
                }

                if (array_key_exists('name', $row)) {
                    $product->translations()
                        ->where('language_code', $locale)
                        ->update(['name' => trim((string) $row['name'])]);
                }
                $updated++;
            }
        });

        HookManager::fire('catalog.product.saved', ['mass_edit_count' => $updated]);

        return response()->json([
            'updated' => $updated,
            'message' => "Updated {$updated} product(s).",
        ]);
    }
}
