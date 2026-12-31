<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Catalog\Models\AttributeTranslation;
use App\Domain\Catalog\Models\AttributeValue;
use App\Domain\Catalog\Models\AttributeValueTranslation;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\CatalogAttribute;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Models\Supplier;
use App\Domain\Catalog\Services\BrandService;
use App\Domain\Catalog\Support\CatalogMediaUrl;
use App\Domain\Catalog\Services\CategoryService;
use App\Domain\Catalog\Services\CombinationService;
use App\Domain\Catalog\Services\CompositionService;
use App\Domain\Catalog\Services\ImageOptimizer;
use App\Domain\Catalog\Services\ProductService;
use App\Domain\Catalog\Services\SupplierService;
use App\Domain\Localization\Models\Language;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Security\RasterImageUpload;
use App\Domain\Settings\ObjectStorageSettings;
use App\Domain\Settings\ShopTools;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Allowlisted catalog writes for extensions. Always goes through ProductService
 * so core validation and action hooks stay in force. No raw DB access.
 */
class ModuleCatalogWrite
{
    private const COPY_FIELDS = ['short_description', 'description', 'meta_title', 'meta_description', 'focus_keyword'];

    /** @var list<string> */
    protected array $allowed = [
        'name', 'sku', 'price', 'sale_price', 'sale_price_type', 'compare_price',
        'stock_qty', 'is_enabled', 'short_description', 'description', 'type',
        'category_ids', 'brand_id', 'tax_class_id', 'default_category_id', 'weight',
    ];

    public function __construct(protected PluginManifest $manifest) {}

    /**
     * Typeahead / dropdown search for products (id, sku, name).
     * Finds a product by name/sku even if it is far down the catalog.
     *
     * @return list<array{id: int, sku: string, name: string, label: string}>
     */
    public function search(string $query = '', int $limit = 25): array
    {
        return $this->paginate($query, 1, $limit)['data'];
    }

    /**
     * Paginated product picker (search + page). Limited columns only.
     *
     * @return array{
     *   data: list<array{id: int, sku: string, name: string, label: string}>,
     *   total: int,
     *   page: int,
     *   per_page: int,
     *   last_page: int
     * }
     */
    public function paginate(string $query = '', int $page = 1, int $perPage = 20): array
    {
        $this->assertCanRead();
        $perPage = max(1, min(50, $perPage));
        $page = max(1, min(10000, $page));
        $q = trim(strip_tags($query));
        $locale = Language::defaultCode();

        $builder = Product::query()
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->when($q !== '', function ($builder) use ($q, $locale) {
                $like = '%'.$q.'%';
                $builder->where(function ($inner) use ($like, $locale) {
                    $inner->where('sku', 'like', $like)
                        ->orWhereHas('translations', function ($t) use ($like, $locale) {
                            $t->where('language_code', $locale)->where('name', 'like', $like);
                        });
                });
            })
            ->orderBy('id');

        $total = (clone $builder)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        if ($page > $lastPage) {
            $page = $lastPage;
        }

        $data = $builder
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Product $product) => $this->serializeProduct($product))
            ->values()
            ->all();

        return [
            'data' => $data,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage,
        ];
    }

    /**
     * Load specific products by id (saved “Buy now on these SKUs” rules).
     *
     * @param  list<int>  $ids
     * @return list<array{id: int, sku: string, name: string, label: string}>
     */
    public function findMany(array $ids): array
    {
        $this->assertCanRead();
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && count($clean) < 100) {
                $clean[] = $id;
            }
        }
        if ($clean === []) {
            return [];
        }
        $locale = Language::defaultCode();

        return Product::query()
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->whereIn('id', $clean)
            ->orderBy('id')
            ->get()
            ->map(fn (Product $product) => $this->serializeProduct($product))
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, sku: string, name: string, label: string}
     */
    protected function serializeProduct(Product $product): array
    {
        $name = (string) ($product->translation()?->name ?? $product->sku);

        return [
            'id' => (int) $product->id,
            'sku' => (string) $product->sku,
            'name' => $name,
            'label' => $name.' ('.$product->sku.')',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createProduct(array $input): int
    {
        $this->assertCanWrite();
        $payload = $this->normalize($input, forUpdate: false);
        $product = app(ProductService::class)->save($payload);

        return (int) $product->id;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateProduct(int $id, array $input): void
    {
        $this->assertCanWrite();
        $product = Product::query()->find($id);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$id.' was not found.']);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($product, $input): void {
            // Stock goes through the stock journal, so warehouses and the product keep the same total.
            if (isset($input['stock_qty']) && is_numeric($input['stock_qty'])) {
                app(\App\Domain\Catalog\Services\InventoryService::class)->setStock($product, (float) $input['stock_qty'], null, $this->stockReference());
                $product = $product->fresh();
                unset($input['stock_qty']);
            }
            app(ProductService::class)->save($this->normalize($input, forUpdate: true, existing: $product), $product);
        });
    }

    /** @return list<array{code: string, name: string, is_default: bool}> */
    public function contentLanguages(): array
    {
        $this->assertCanRead();

        return Language::enabledList()->map(static fn (Language $language): array => [
            'code' => (string) $language->code,
            'name' => (string) $language->name,
            'is_default' => (bool) $language->is_default,
        ])->values()->all();
    }

    /** Read the exact translation that a subsequent copy update will edit. */
    public function readProductCopy(int $id, ?string $language = null): ?array
    {
        $this->assertCanRead();
        $product = Product::query()->find($id);
        if (! $product) {
            return null;
        }

        $language ??= Language::defaultCode();
        $translation = $product->translations()->where('language_code', $language)->first();

        return [
            'id' => $id,
            'sku' => (string) $product->sku,
            'name' => (string) ($translation?->name ?: $product->translation()?->name ?: $product->sku),
            'price' => (float) $product->price,
            'language_code' => $language,
            ...array_replace(array_fill_keys(self::COPY_FIELDS, null), array_intersect_key(
                $translation?->getAttributes() ?? [],
                array_flip(self::COPY_FIELDS),
            )),
        ];
    }

    public function updateProductCopy(int $id, array $input, ?string $language = null): void
    {
        $this->assertCanWrite();
        $language ??= Language::defaultCode();
        if (! Language::query()->enabled()->where('code', $language)->exists()) {
            throw ValidationException::withMessages(['language' => 'Choose an enabled storefront language.']);
        }

        $product = Product::query()->findOrFail($id);
        $row = array_intersect_key($input, array_flip(self::COPY_FIELDS));
        $translation = $product->translations()->where('language_code', $language)->first();
        $row['name'] = $translation?->name ?: $product->translation()?->name ?: $product->sku;
        app(ProductService::class)->save(['product' => [], 'translations' => [$language => $row]], $product);
    }

    public function deleteProduct(int $id): void
    {
        $this->assertCanWrite();
        $product = Product::query()->find($id);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$id.' was not found.']);
        }
        app(ProductService::class)->delete($product);
    }

    /**
     * Exact SKU lookup for connector matching.
     *
     * @return array{id: int, sku: string, name: string, price: float, stock_qty: int|float, is_enabled: bool}|null
     */
    public function findBySku(string $sku): ?array
    {
        $this->assertCanRead();
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }
        $locale = Language::defaultCode();
        $product = Product::query()
            ->where('sku', $sku)
            ->with(['translations' => fn ($t) => $t->where('language_code', $locale)])
            ->first();
        if (! $product) {
            return null;
        }

        return [
            'id' => (int) $product->id,
            'sku' => (string) $product->sku,
            'name' => (string) ($product->translations->first()?->name ?? $product->sku),
            'price' => (float) $product->price,
            'stock_qty' => floor((float) $product->stock_qty) === (float) $product->stock_qty ? (int) $product->stock_qty : (float) $product->stock_qty,
            'is_enabled' => (bool) $product->is_enabled,
        ];
    }

    /**
     * Create (or return existing) named catalog entity: category, brand, or supplier.
     *
     * @param  array<string, mixed>  $extra
     */
    public function createNamed(string $entity, string $name, array $extra = []): int
    {
        $this->assertCanWrite();
        $entity = strtolower(trim($entity));
        $name = trim(strip_tags($name));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Entity name is required.']);
        }
        $locale = Language::defaultCode();

        return match ($entity) {
            'category' => $this->findOrCreateCategory($name, $locale, $extra),
            'brand' => $this->findOrCreateBrand($name, $locale, $extra),
            'supplier' => $this->findOrCreateSupplier($name, $locale, $extra),
            default => throw new InvalidArgumentException("Unsupported catalog entity '{$entity}'."),
        };
    }

    /**
     * List named catalog entities (category, brand, supplier) safely without raw translation table queries.
     *
     * @return list<array{id: int, name: string}>
     */
    public function listNamed(string $entity): array
    {
        $this->assertCanRead();
        $entity = strtolower(trim($entity));
        $locale = Language::defaultCode();

        $rows = match ($entity) {
            'category' => Category::query()->with(['translations' => fn ($t) => $t->where('language_code', $locale)])->orderBy('id')->get(),
            'brand' => Brand::query()->with(['translations' => fn ($t) => $t->where('language_code', $locale)])->orderBy('id')->get(),
            'supplier' => Supplier::query()->with(['translations' => fn ($t) => $t->where('language_code', $locale)])->orderBy('id')->get(),
            default => throw new InvalidArgumentException("Unsupported catalog entity '{$entity}'."),
        };

        return $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'name' => (string) ($row->translations->first()?->name ?? $row->name ?? ('#'.$row->id)),
        ])->all();
    }

    /**
     * List images attached to a product.
     *
     * @return list<array{id: int, product_id: int, alt: ?string, position: int, is_cover: bool, url: string, has_backup: bool}>
     */
    public function listProductImages(int $productId): array
    {
        $this->assertCanRead();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        return ProductImage::query()
            ->where('product_id', $product->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductImage $img) => [
                'id' => (int) $img->id,
                'product_id' => (int) $img->product_id,
                'alt' => $img->alt ? (string) $img->alt : null,
                'position' => (int) $img->position,
                'is_cover' => $product->cover_path !== null && $product->cover_path === $img->path,
                'url' => CatalogMediaUrl::url($img->path),
                'has_backup' => $this->hasProductImageBackup((int) $img->id),
            ])
            ->all();
    }

    public function hasProductImageBackup(int $imageId): bool
    {
        $this->assertCanRead();
        if ($imageId <= 0) {
            return false;
        }

        return Storage::disk('local')->exists($this->imageBackupMetaPath($imageId));
    }

    /**
     * Store a single private backup copy of the original product image (never overwrites an existing backup unless forced).
     */
    public function backupProductImage(int $imageId, bool $overwriteExisting = false): bool
    {
        $this->assertCanWrite();
        $image = ProductImage::query()->find($imageId);
        if (! $image) {
            throw ValidationException::withMessages(['image_id' => 'Product image '.$imageId.' was not found.']);
        }
        $local = Storage::disk('local');
        $metaPath = $this->imageBackupMetaPath($imageId);
        $binPath = $this->imageBackupBinPath($imageId);
        if (! $overwriteExisting && $local->exists($metaPath)) {
            return true;
        }

        $product = Product::query()->find($image->product_id);
        $publicDisk = ObjectStorageSettings::disk();
        $hasFileBackup = false;
        $mime = '';
        if ($publicDisk->exists($image->path)) {
            $bytes = (string) $publicDisk->get($image->path);
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = (string) ($finfo->buffer($bytes) ?: 'image/jpeg');
            $local->put($binPath, $bytes);
            $hasFileBackup = true;
        }

        $meta = [
            'image_id' => (int) $image->id,
            'product_id' => (int) $image->product_id,
            'alt' => $image->alt !== null ? (string) $image->alt : null,
            'is_cover' => $product !== null && $product->cover_path !== null && $product->cover_path === $image->path,
            'original_path' => (string) $image->path,
            'mime' => $mime,
            'has_file_backup' => $hasFileBackup,
            'backed_up_at' => gmdate('c'),
        ];
        $local->put($metaPath, (string) json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return true;
    }

    /**
     * Safely update an existing product image ALT text and/or cover assignment (creating an original backup first).
     */
    public function updateProductImage(int $imageId, ?string $alt = null, ?bool $isCover = null): void
    {
        $this->assertCanWrite();
        $image = ProductImage::query()->find($imageId);
        if (! $image) {
            throw ValidationException::withMessages(['image_id' => 'Product image '.$imageId.' was not found.']);
        }
        $this->backupProductImage($imageId, false);

        $updates = [];
        if ($alt !== null) {
            $cleanAlt = Str::limit(trim(strip_tags($alt)), 255, '');
            $updates['alt'] = $cleanAlt === '' ? null : $cleanAlt;
        }
        if ($updates !== []) {
            $image->update($updates);
        }

        if ($isCover === true) {
            $product = Product::query()->find($image->product_id);
            if ($product) {
                $product->update(['cover_path' => $image->path]);
            }
        }
    }

    /**
     * Replace an existing product image file in-place (preserving position, cover status, and 1 original backup).
     */
    public function replaceProductImageData(
        int $imageId,
        string $body,
        ?string $mime = null,
        ?string $alt = null
    ): int {
        $this->assertCanWrite();
        $image = ProductImage::query()->find($imageId);
        if (! $image) {
            throw ValidationException::withMessages(['image_id' => 'Product image '.$imageId.' was not found.']);
        }
        $product = Product::query()->find($image->product_id);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$image->product_id.' was not found.']);
        }

        $this->backupProductImage($imageId, false);

        $oldPath = (string) $image->path;
        $wasCover = $product->cover_path !== null && $product->cover_path === $oldPath;
        $safeAlt = $alt !== null ? Str::limit(trim(strip_tags($alt)), 255, '') : $image->alt;
        if ($safeAlt === '') {
            $safeAlt = null;
        }

        $newPath = $this->storeRawImageOnProductDisk($product, $body, 'studio-image', $mime, 'image');
        $image->update([
            'path' => $newPath,
            'alt' => $safeAlt,
        ]);

        if ($wasCover) {
            $product->update(['cover_path' => $newPath]);
        }

        app(ImageOptimizer::class)->generate($newPath);
        $this->deletePublicImageAndDerivatives($oldPath);

        return (int) $image->id;
    }

    /**
     * Revert a product image back to its saved original backup (restoring file, thumbnails, ALT text, and cover flag).
     */
    public function revertProductImageBackup(int $imageId): bool
    {
        $this->assertCanWrite();
        $local = Storage::disk('local');
        $metaPath = $this->imageBackupMetaPath($imageId);
        $binPath = $this->imageBackupBinPath($imageId);
        if (! $local->exists($metaPath)) {
            return false;
        }

        $meta = json_decode((string) $local->get($metaPath), true);
        if (! is_array($meta)) {
            return false;
        }

        $image = ProductImage::query()->find($imageId);
        if (! $image) {
            return false;
        }
        $product = Product::query()->find($image->product_id);
        if (! $product) {
            return false;
        }

        $currentPath = (string) $image->path;
        $newPath = $currentPath;

        if (! empty($meta['has_file_backup']) && $local->exists($binPath)) {
            $bytes = (string) $local->get($binPath);
            $origMime = is_string($meta['mime'] ?? null) && $meta['mime'] !== '' ? $meta['mime'] : null;
            $newPath = $this->storeRawImageOnProductDisk($product, $bytes, 'restored-image', $origMime, 'image');
            app(ImageOptimizer::class)->generate($newPath);
        }

        $image->update([
            'path' => $newPath,
            'alt' => isset($meta['alt']) && is_string($meta['alt']) ? $meta['alt'] : null,
        ]);

        if (! empty($meta['is_cover'])) {
            $product->update(['cover_path' => $newPath]);
        }

        if ($newPath !== $currentPath) {
            $this->deletePublicImageAndDerivatives($currentPath);
        }

        $local->delete([$metaPath, $binPath]);

        return true;
    }

    /**
     * Read raw binary bytes & MIME type for a product image.
     *
     * @return array{body: string, mime: string}
     */
    public function readProductImage(int $imageId): array
    {
        $this->assertCanRead();
        $image = ProductImage::query()->find($imageId);
        if (! $image) {
            throw ValidationException::withMessages(['image_id' => 'Product image '.$imageId.' was not found.']);
        }

        $disk = ObjectStorageSettings::disk();
        if (! $disk->exists($image->path)) {
            throw ValidationException::withMessages(['image_id' => 'Image file is missing from storage.']);
        }

        $bytes = (string) $disk->get($image->path);
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) ($finfo->buffer($bytes) ?: 'application/octet-stream');

        return [
            'body' => $bytes,
            'mime' => $mime,
        ];
    }

    /**
     * Upsert a catalog attribute + value by name and return their IDs.
     *
     * @return array{attribute_id: int, attribute_name: string, value_id: int, value_name: string}
     */
    public function upsertAttributeValue(string $attributeName, string $valueName): array
    {
        $this->assertCanWrite();
        $attrName = trim(strip_tags($attributeName));
        $valName = trim(strip_tags($valueName));
        if ($attrName === '' || $valName === '') {
            throw ValidationException::withMessages(['attribute' => 'Attribute name and value name are required.']);
        }

        $locale = Language::defaultCode();
        [$attr, $val] = \Illuminate\Support\Facades\DB::transaction(function () use ($attrName, $valName, $locale): array {
            $attr = $this->matchOption(CatalogAttribute::query(), 'name', $attrName, $locale);
            if (! $attr) {
                $attr = CatalogAttribute::query()->create([
                    'code' => $this->freeOptionCode(CatalogAttribute::query(), $attrName, 'attr'),
                    'type' => 'select',
                    'is_enabled' => true,
                    'position' => 0,
                ]);
                AttributeTranslation::query()->create(['attribute_id' => $attr->id, 'language_code' => $locale, 'name' => $attrName]);
            }

            $values = fn () => AttributeValue::query()->where('attribute_id', $attr->id);
            $val = $this->matchOption($values(), 'value', $valName, $locale);
            if (! $val) {
                $val = AttributeValue::query()->create([
                    'attribute_id' => $attr->id,
                    'code' => $this->freeOptionCode($values(), $valName, 'val'),
                    'is_enabled' => true,
                    'position' => 0,
                ]);
                AttributeValueTranslation::query()->create(['attribute_value_id' => $val->id, 'language_code' => $locale, 'value' => $valName]);
            }

            return [$attr, $val];
        });

        return [
            'attribute_id' => (int) $attr->id,
            'attribute_name' => $attrName,
            'value_id' => (int) $val->id,
            'value_name' => $valName,
        ];
    }

    /** An attribute or value with this name, else one whose code stands for it ("C" and "C+" share a code but are not the same). */
    private function matchOption(\Illuminate\Database\Eloquent\Builder $query, string $column, string $name, string $locale): CatalogAttribute|AttributeValue|null
    {
        $exact = (clone $query)->whereHas('translations', fn ($q) => $q->where('language_code', $locale)->where($column, $name))->orderBy('id')->first();
        $code = Str::slug($name, '_');
        if ($exact || $code === '') {
            return $exact;
        }
        $row = (clone $query)->where('code', $code)->first();
        $known = trim((string) $row?->translations()->where('language_code', $locale)->value($column));
        $plain = static fn (string $text): string => (string) preg_replace('/[\s_-]+/u', '', mb_strtolower($text));

        return $known !== '' && Str::slug($known, '_') === $code && $plain($known) !== $plain($name) ? null : $row;
    }

    private function freeOptionCode(\Illuminate\Database\Eloquent\Builder $query, string $name, string $prefix): string
    {
        $base = Str::limit(Str::slug($name, '_'), 200, '') ?: $prefix.'_'.Str::lower(Str::random(6));
        for ($code = $base, $i = 2; (clone $query)->where('code', $code)->exists(); $i++) {
            $code = $base.'_'.$i;
        }

        return $code;
    }

    /**
     * List all combinations/variants for a product with attribute labels.
     *
     * @return list<array<string, mixed>>
     */
    public function listProductCombinations(int $productId): array
    {
        $this->assertCanRead();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        $locale = Language::defaultCode();
        $variants = ProductVariant::query()
            ->with([
                'attributeValues.translations' => fn ($t) => $t->where('language_code', $locale),
                'attributeValues.attribute.translations' => fn ($t) => $t->where('language_code', $locale),
            ])
            ->where('product_id', $product->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return $variants->map(function (ProductVariant $v) use ($product) {
            $attrs = $v->attributeValues->map(fn (AttributeValue $av) => [
                'attribute_id' => (int) $av->attribute_id,
                'attribute_name' => (string) ($av->attribute?->translations->first()?->name ?? $av->attribute?->code ?? ''),
                'value_id' => (int) $av->id,
                'value_name' => (string) ($av->translations->first()?->value ?? $av->code ?? ''),
            ])->values()->all();

            return [
                'id' => (int) $v->id,
                'product_id' => (int) $product->id,
                'attribute_value_ids' => $v->attributeValues->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'attributes' => $attrs,
                'sku' => (string) $v->sku,
                'barcode' => (string) $v->barcode,
                'price' => $v->price !== null ? (float) $v->price : (float) $product->price,
                'sale_price' => $v->sale_price !== null ? (float) $v->sale_price : null,
                'sale_price_type' => (string) $v->sale_price_type,
                'weight' => $v->weight !== null ? (float) $v->weight : 0.0,
                'stock_qty' => (float) $v->stock_qty,
                'manage_stock' => (bool) $v->manage_stock,
                'image_id' => $v->cover_image_id ? (int) $v->cover_image_id : null,
                'is_enabled' => (bool) $v->is_enabled,
                'is_default' => (bool) $v->is_default,
                'position' => (int) $v->position,
            ];
        })->all();
    }

    /**
     * Replace all combination axes & variants for a product through core CombinationService.
     *
     * @param  list<int|array<string, mixed>>  $axes
     * @param  list<array<string, mixed>>  $variants
     */
    public function replaceProductCombinations(int $productId, array $axes, array $variants): void
    {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }
        if ($product->type !== 'combination') {
            $product->update(['type' => 'combination']);
            $product = $product->fresh();
        }

        app(CombinationService::class)->syncProduct($product, [
            'combination_axes' => $axes,
            'combination_variants' => $variants,
            'remove_missing_combinations' => true,
        ]);
    }

    /**
     * List bundle or grouped product components through core CompositionService.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Feed-ready products for shopping feeds (Google, Meta, TikTok): enabled, visible products of the current
     * store with title, description, absolute url, images, price, sale_price, currency, availability, quantity,
     * brand, gtin, mpn, condition, weight and categories. Page through with next_after_id. Needs catalog.read.
     *
     * @return array{data: list<array<string, mixed>>, next_after_id: ?int}
     */
    public function feed(int $afterId = 0, int $limit = 100, ?string $locale = null): array
    {
        $this->assertCanRead();

        return app(\App\Domain\Catalog\Services\ProductFeed::class)->page($afterId, $limit, $locale);
    }

    /**
     * Customer-group (B2B / wholesale) prices of a product. Checkout uses the row with the highest min_qty the
     * line reaches for the shopper's group, inside its starts_at / ends_at window.
     *
     * @return list<array{customer_group_id: int, min_qty: float, price: float, starts_at: ?string, ends_at: ?string, is_active: bool}>
     */
    public function listGroupPrices(int $productId): array
    {
        $this->assertCanRead();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        return $product->groupPrices()->reorder()->orderBy('customer_group_id')->orderBy('min_qty')->get()
            ->map(fn ($row) => [
                'customer_group_id' => (int) $row->customer_group_id,
                'min_qty' => (float) $row->min_qty,
                'price' => (float) $row->price,
                'starts_at' => $row->starts_at?->toIso8601String(),
                'ends_at' => $row->ends_at?->toIso8601String(),
                'is_active' => (bool) $row->is_active,
            ])->values()->all();
    }

    /**
     * Replace every group price of a product (needs catalog.write). An empty list removes them.
     *
     * @param  list<array{customer_group_id: int, min_qty?: float, price: float, starts_at?: ?string, ends_at?: ?string, is_active?: bool}>  $rows
     */
    public function replaceGroupPrices(int $productId, array $rows): void
    {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }
        if (count($rows) > 200) {
            throw ValidationException::withMessages(['rows' => 'At most 200 group prices per product.']);
        }
        $groups = \App\Domain\Customer\Models\CustomerGroup::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $clean = [];
        foreach (array_values($rows) as $i => $row) {
            $groupId = (int) ($row['customer_group_id'] ?? 0);
            if (! in_array($groupId, $groups, true)) {
                throw ValidationException::withMessages(["rows.$i.customer_group_id" => 'Customer group '.$groupId.' does not exist.']);
            }
            if (! isset($row['price']) || ! is_numeric($row['price']) || (float) $row['price'] < 0) {
                throw ValidationException::withMessages(["rows.$i.price" => 'A group price must be a number of 0 or more.']);
            }
            $minQty = isset($row['min_qty']) ? (float) $row['min_qty'] : 1.0;
            if ($minQty < 0.001) {
                throw ValidationException::withMessages(["rows.$i.min_qty" => 'min_qty must be at least 0.001.']);
            }
            $date = function ($value) use ($i): ?\Illuminate\Support\Carbon {
                if ($value === null || $value === '') {
                    return null;
                }
                try {
                    return \Illuminate\Support\Carbon::parse((string) $value);
                } catch (\Throwable) {
                    throw ValidationException::withMessages(["rows.$i" => 'starts_at / ends_at must be dates.']);
                }
            };
            $clean[] = [
                'product_id' => $product->id,
                'customer_group_id' => $groupId,
                'min_qty' => round($minQty, 3),
                'price' => round((float) $row['price'], 2),
                'starts_at' => $date($row['starts_at'] ?? null),
                'ends_at' => $date($row['ends_at'] ?? null),
                'is_active' => (bool) ($row['is_active'] ?? true),
            ];
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($product, $clean): void {
            $product->groupPrices()->delete();
            foreach ($clean as $row) {
                \App\Domain\Catalog\Models\ProductGroupPrice::query()->create($row);
            }
        });
    }

    public function listProductComponents(int $productId): array
    {
        $this->assertCanRead();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        return app(CompositionService::class)->present($product);
    }

    /**
     * Replace all components on a bundle (or grouped) product through core CompositionService.
     *
     * @param  list<array<string, mixed>>  $components
     */
    public function replaceProductComponents(int $productId, array $components): void
    {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }
        if ($product->type === 'combination' || $product->variants()->exists()) {
            throw ValidationException::withMessages([
                'type' => 'Combination products cannot be converted into bundle components.',
            ]);
        }
        if ($components === []) {
            throw ValidationException::withMessages(['components' => 'Add at least one product.']);
        }
        if (count($components) > 100) {
            throw ValidationException::withMessages(['components' => 'At most 100 components are allowed per product.']);
        }

        $sanitized = [];
        foreach (array_values($components) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $optionGroup = isset($row['option_group'])
                ? Str::limit(trim(strip_tags((string) $row['option_group'])), 120, '')
                : null;
            $sanitized[] = [
                'child_product_id' => (int) ($row['child_product_id'] ?? $row['id'] ?? 0),
                'quantity' => (int) ($row['quantity'] ?? 1),
                'min_quantity' => $row['min_quantity'] ?? null,
                'max_quantity' => $row['max_quantity'] ?? null,
                'qty_editable' => (bool) ($row['qty_editable'] ?? true),
                'is_required' => (bool) ($row['is_required'] ?? true),
                'default_selected' => (bool) ($row['default_selected'] ?? true),
                'option_group' => $optionGroup === '' ? null : $optionGroup,
            ];
        }

        if (! in_array($product->type, ['bundle', 'group'], true)) {
            $product->update([
                'type' => 'bundle',
                'bundle_type' => 'fixed',
            ]);
            $product = $product->fresh();
        }

        app(CompositionService::class)->sync($product, $sanitized);
    }

    /**
     * Fast stock-only update without rewriting translations or SEO fields. Give $combinationId for one variant; the
     * product total follows. The change is in the stock history and fires action.inventory.changed with the reference
     * "ext:{vendor}/{name}", so an extension can skip its own changes.
     */
    public function updateStock(int $productId, int|float $qty, ?int $combinationId = null): void
    {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }
        app(\App\Domain\Catalog\Services\InventoryService::class)->setStock($product, (float) $qty, $combinationId, $this->stockReference());
    }

    private function stockReference(): string
    {
        return 'ext:'.$this->manifest->id();
    }

    /**
     * Download and attach a remote HTTPS product image safely (SSRF & raster validated).
     */
    public function attachRemoteImage(int $productId, string $url, ?string $alt = null, bool $isCover = false): int
    {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        // Fetching a URL is outbound HTTP: an unreviewed app could use it to send shop data anywhere.
        if (! $this->manifest->can(\App\Domain\Plugin\Capabilities::HTTP_OUTBOUND)) {
            throw new \InvalidArgumentException('attachRemoteImage needs the '.\App\Domain\Plugin\Capabilities::HTTP_OUTBOUND.' capability (certified apps only). Use attachImageData for bytes you already have.');
        }

        $parsed = parse_url(trim($url));
        if (! is_array($parsed) || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https' || empty($parsed['host'])) {
            throw ValidationException::withMessages(['url' => 'Remote image URL must use https://.']);
        }

        // SafeUrl resolves the host once, refuses private and reserved addresses, pins that address for the request and
        // follows no redirects, so DNS rebinding cannot swap in an internal host between the check and the fetch.
        try {
            $response = \App\Domain\Security\SafeUrl::get(trim($url), 10, true);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['url' => 'Remote image host resolved to a restricted IP address.']);
        }
        if (! $response->successful()) {
            throw ValidationException::withMessages(['url' => 'Failed to download remote image (HTTP '.$response->status().').']);
        }

        $body = $response->body();
        if (strlen($body) > (int) config('wento.upload.max_image_kb', 5120) * 1024) {
            throw ValidationException::withMessages(['url' => 'Remote image is too large.']);
        }
        $hint = Str::slug(pathinfo((string) ($parsed['path'] ?? 'image'), PATHINFO_FILENAME) ?: 'image') ?: 'image';

        return $this->storeImageBytes($product, $body, $hint, null, $alt, $isCover, 'url');
    }

    /**
     * Attach authenticated connector image bytes through the normal ProductService.
     */
    public function attachImageData(
        int $productId,
        string $body,
        ?string $mime = null,
        ?string $alt = null,
        bool $isCover = false
    ): int {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        return $this->storeImageBytes($product, $body, 'connector-image', $mime, $alt, $isCover, 'image');
    }

    /**
     * Attach an image uploaded through an extension hosted image field (strictly scoped to extensions/{vendor}/{name}/).
     * Replaces any existing images if $replaceExisting is true.
     */
    public function attachExtensionImage(
        int $productId,
        mixed $uploadRecord,
        ?string $alt = null,
        bool $isCover = true,
        bool $replaceExisting = true
    ): ?int {
        $this->assertCanWrite();
        $product = Product::query()->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['id' => 'Product '.$productId.' was not found.']);
        }

        $record = ExtensionUpload::ownedRecord($this->manifest->vendor, $this->manifest->name, $uploadRecord);
        if ($record === null) {
            return null;
        }

        $publicDisk = Storage::disk('public');
        if (! $publicDisk->exists($record['path'])) {
            return null;
        }
        $body = (string) $publicDisk->get($record['path']);
        if ($body === '') {
            return null;
        }

        $hint = pathinfo($record['path'], PATHINFO_FILENAME) ?: 'extension-image';
        $previousIds = $product->images()->pluck('id')->all();

        // Store and validate the new image first: a rejected file must never leave the product without images.
        $newId = $this->storeImageBytes($product, $body, $hint, $record['mime'] ?: null, $alt, $isCover, 'image');

        if ($replaceExisting && $previousIds !== []) {
            $svc = app(ProductService::class);
            $product->refresh();
            foreach ($product->images()->whereIn('id', $previousIds)->get() as $oldImg) {
                $svc->deleteImage($product, $oldImg);
                $product->refresh();
            }
        }

        return $newId;
    }

    protected function imageBackupMetaPath(int $imageId): string
    {
        return 'catalog-image-backups/img_'.$imageId.'.json';
    }

    protected function imageBackupBinPath(int $imageId): string
    {
        return 'catalog-image-backups/img_'.$imageId.'.bak';
    }

    protected function storeRawImageOnProductDisk(
        Product $product,
        string $body,
        string $filenameHint,
        ?string $declaredMime,
        string $errorKey
    ): string {
        return $this->withValidatedTempImage($body, $filenameHint, $declaredMime, $errorKey, fn (UploadedFile $file) => RasterImageUpload::storePublic(
            $file,
            'catalog/products/'.$product->id,
            (int) config('wento.upload.max_image_kb', 5120)
        ));
    }

    protected function deletePublicImageAndDerivatives(string $path): void
    {
        if ($path === '') {
            return;
        }
        $disk = ObjectStorageSettings::disk();
        $disk->delete($path);
        $optimizer = app(ImageOptimizer::class);
        foreach (ShopTools::imageTypes() as $type) {
            $derived = $optimizer->derivativePath($path, (string) $type['id']);
            if ($derived !== $path) {
                $disk->delete($derived);
            }
        }
    }

    protected function storeImageBytes(
        Product $product,
        string $body,
        string $filenameHint,
        ?string $declaredMime,
        ?string $alt,
        bool $isCover,
        string $errorKey
    ): int {
        $safeAlt = $alt !== null ? Str::limit(trim(strip_tags($alt)), 255, '') : null;
        if ($safeAlt === '') {
            $safeAlt = null;
        }

        return $this->withValidatedTempImage($body, $filenameHint, $declaredMime, $errorKey, function (UploadedFile $file) use ($product, $safeAlt, $isCover): int {
            $image = app(ProductService::class)->storeImage($product, $file, $safeAlt, $isCover);

            return (int) $image->id;
        });
    }

    /**
     * Validate raw image bytes once in a temporary file before delegating to storage/service code.
     *
     * @template T
     *
     * @param  callable(UploadedFile): T  $callback
     * @return T
     */
    protected function withValidatedTempImage(
        string $body,
        string $filenameHint,
        ?string $declaredMime,
        string $errorKey,
        callable $callback
    ): mixed {
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        $maxBytes = max(1024, (int) config('wento.upload.max_image_kb', 5120) * 1024);

        if ($body === '' || strlen($body) > $maxBytes) {
            throw ValidationException::withMessages([$errorKey => 'Image data is empty or exceeds the allowed size limit.']);
        }

        $detected = (string) ((new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: '');
        if (! isset($extMap[$detected])) {
            throw ValidationException::withMessages([$errorKey => 'File is not a supported raster image (JPEG, PNG, WebP, GIF).']);
        }

        if ($declaredMime !== null && trim($declaredMime) !== '') {
            $normalizedMime = strtolower(trim($declaredMime));
            if (in_array($normalizedMime, ['image/jpg', 'image/pjpeg'], true)) {
                $normalizedMime = 'image/jpeg';
            }
            if (! isset($extMap[$normalizedMime]) || $detected !== $normalizedMime) {
                throw ValidationException::withMessages([$errorKey => 'Image MIME type does not match its binary data.']);
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'wento_img_');
        if ($tmp === false) {
            throw ValidationException::withMessages([$errorKey => 'Could not allocate temporary image storage.']);
        }

        try {
            if (file_put_contents($tmp, $body) !== strlen($body)) {
                throw ValidationException::withMessages([$errorKey => 'Could not prepare the image for storage.']);
            }
            $safeHint = Str::slug($filenameHint) ?: 'image';
            $file = new UploadedFile($tmp, $safeHint.'.'.$extMap[$detected], $detected, null, true);

            return $callback($file);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function findOrCreateCategory(string $name, string $locale, array $extra): int
    {
        $existing = Category::query()
            ->whereHas('translations', fn ($q) => $q->where('language_code', $locale)->whereRaw('LOWER(name) = ?', [strtolower($name)]))
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }
        $category = app(CategoryService::class)->save([
            'name' => $name,
            'parent_id' => $extra['parent_id'] ?? null,
            'is_enabled' => (bool) ($extra['is_enabled'] ?? true),
        ]);

        return (int) $category->id;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function findOrCreateBrand(string $name, string $locale, array $extra): int
    {
        $existing = Brand::query()
            ->whereHas('translations', fn ($q) => $q->where('language_code', $locale)->whereRaw('LOWER(name) = ?', [strtolower($name)]))
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }
        $brand = app(BrandService::class)->save([
            'name' => $name,
            'is_enabled' => (bool) ($extra['is_enabled'] ?? true),
        ]);

        return (int) $brand->id;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function findOrCreateSupplier(string $name, string $locale, array $extra): int
    {
        $existing = Supplier::query()
            ->whereHas('translations', fn ($q) => $q->where('language_code', $locale)->whereRaw('LOWER(name) = ?', [strtolower($name)]))
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }
        $supplier = app(SupplierService::class)->save([
            'name' => $name,
            'is_enabled' => (bool) ($extra['is_enabled'] ?? true),
        ]);

        return (int) $supplier->id;
    }

    protected function assertCanWrite(): void
    {
        if (! $this->manifest->can(Capabilities::CATALOG_WRITE)) {
            throw new InvalidArgumentException('This app did not declare catalog.write.');
        }
    }

    protected function assertCanRead(): void
    {
        if (! $this->manifest->can(Capabilities::CATALOG_READ) && ! $this->manifest->can(Capabilities::CATALOG_WRITE)) {
            throw new InvalidArgumentException('This app did not declare catalog.read or catalog.write.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalize(array $input, bool $forUpdate, ?Product $existing = null): array
    {
        $clean = [];
        foreach ($this->allowed as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = $input[$key];
            }
        }

        if (array_key_exists('type', $clean) && $clean['type'] !== 'simple' && $clean['type'] !== null && $clean['type'] !== '') {
            throw ValidationException::withMessages(['type' => 'Extensions may only create or update simple products through catalog.write.']);
        }

        $name = trim((string) ($clean['name'] ?? ($existing?->translation()?->name ?? 'Product')));
        $price = $clean['price'] ?? $existing?->price;
        if ($price === null || $price === '') {
            throw ValidationException::withMessages(['price' => 'price is required.']);
        }
        if (! is_numeric($price) || (float) $price < 0) {
            throw ValidationException::withMessages(['price' => 'price must be a number >= 0.']);
        }

        $sku = trim((string) ($clean['sku'] ?? ''));
        if ($sku === '') {
            $sku = $existing?->sku
                ?? Str::upper(Str::slug($name !== '' ? $name : 'product').'-'.Str::lower(Str::random(4)));
        }

        $locale = Language::defaultCode();
        $short = array_key_exists('short_description', $clean)
            ? (string) $clean['short_description']
            : (string) ($existing?->translation($locale)?->short_description ?? '');
        $description = array_key_exists('description', $clean)
            ? (string) $clean['description']
            : (string) ($existing?->translation($locale)?->description ?? '');

        $productRow = [
            // New products are simple; an update keeps the product's own type (variants, bundles, and so on).
            'type' => $existing?->type ?: 'simple',
            'sku' => $sku,
            'price' => (float) $price,
            'stock_qty' => round((float) ($clean['stock_qty'] ?? $existing?->stock_qty ?? 0), 3),
            'is_enabled' => array_key_exists('is_enabled', $clean)
                ? (bool) $clean['is_enabled']
                : (bool) ($existing?->is_enabled ?? true),
            'visibility' => $existing?->visibility ?? 'both',
            'available_for_order' => $existing?->available_for_order ?? true,
            'show_price' => $existing?->show_price ?? true,
            'manage_stock' => $existing?->manage_stock ?? true,
        ];

        if (array_key_exists('sale_price', $clean)) {
            $sale = $clean['sale_price'];
            if ($sale === null || $sale === '') {
                $productRow['sale_price'] = null;
            } elseif (! is_numeric($sale) || (float) $sale < 0) {
                throw ValidationException::withMessages(['sale_price' => 'sale_price must be a number >= 0.']);
            } else {
                $productRow['sale_price'] = (float) $sale;
            }
        }

        if (array_key_exists('sale_price_type', $clean)) {
            $type = $clean['sale_price_type'];
            if ($type === null || $type === '') {
                $productRow['sale_price_type'] = null;
            } elseif (! in_array($type, ['fixed', 'percent'], true)) {
                throw ValidationException::withMessages(['sale_price_type' => 'sale_price_type must be fixed or percent.']);
            } else {
                $productRow['sale_price_type'] = $type;
            }
        }

        if (array_key_exists('compare_price', $clean)) {
            $compare = $clean['compare_price'];
            if ($compare === null || $compare === '') {
                $productRow['compare_price'] = null;
            } elseif (! is_numeric($compare) || (float) $compare < 0) {
                throw ValidationException::withMessages(['compare_price' => 'compare_price must be a number >= 0.']);
            } else {
                $productRow['compare_price'] = (float) $compare;
            }
        }

        foreach (['brand_id', 'tax_class_id', 'default_category_id'] as $fk) {
            if (! array_key_exists($fk, $clean)) {
                continue;
            }
            $raw = $clean[$fk];
            if ($raw === null || $raw === '') {
                $productRow[$fk] = null;
            } else {
                $id = (int) $raw;
                if ($id <= 0) {
                    throw ValidationException::withMessages([$fk => $fk.' must be a positive id.']);
                }
                $productRow[$fk] = $id;
            }
        }

        if (array_key_exists('weight', $clean)) {
            $weight = $clean['weight'];
            if ($weight === null || $weight === '') {
                $productRow['weight'] = null;
            } elseif (! is_numeric($weight) || (float) $weight < 0) {
                throw ValidationException::withMessages(['weight' => 'weight must be a number >= 0.']);
            } else {
                $productRow['weight'] = (float) $weight;
            }
        }

        $categoryIds = $existing ? $existing->categories()->pluck('categories.id')->all() : [];
        if (array_key_exists('category_ids', $clean) && is_array($clean['category_ids'])) {
            $categoryIds = [];
            foreach ($clean['category_ids'] as $cid) {
                if (count($categoryIds) >= 20) {
                    break;
                }
                $id = (int) $cid;
                if ($id > 0) {
                    $categoryIds[] = $id;
                }
            }
            $categoryIds = array_values(array_unique($categoryIds));
            if ($categoryIds !== []) {
                $found = \App\Domain\Catalog\Models\Category::query()->whereIn('id', $categoryIds)->pluck('id')->all();
                if (count($found) !== count($categoryIds)) {
                    throw ValidationException::withMessages(['category_ids' => 'One or more categories were not found.']);
                }
            }
        }

        if ($forUpdate && $existing) {
            foreach (['sale_price', 'sale_price_type', 'compare_price', 'cost_price', 'brand_id', 'tax_class_id', 'default_category_id', 'weight'] as $keep) {
                if (array_key_exists($keep, $productRow)) {
                    continue;
                }
                if ($existing->{$keep} !== null) {
                    $productRow[$keep] = $existing->{$keep};
                }
            }
        }

        return [
            'product' => $productRow,
            'translations' => [
                $locale => [
                    'name' => $name !== '' ? $name : ($existing?->translation($locale)?->name ?? 'Product'),
                    'slug' => $existing?->translation($locale)?->slug,
                    'short_description' => $short,
                    'description' => $description,
                ],
            ],
            'category_ids' => $categoryIds,
        ];
    }
}
