<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductGroupPrice;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Models\Supplier;
use App\Domain\Catalog\Models\Tag;
use App\Domain\Catalog\Models\TagTranslation;
use App\Domain\Catalog\Models\Warehouse;
use App\Domain\Catalog\Services\BrandService;
use App\Domain\Catalog\Services\CategoryService;
use App\Domain\Catalog\Services\CombinationService;
use App\Domain\Catalog\Services\InventoryService;
use App\Domain\Catalog\Services\ProductService;
use App\Domain\Catalog\Services\SupplierService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\CustomerAddress;
use App\Domain\Customer\Models\CustomerGroup;
use App\Domain\Customer\Models\Review;
use App\Domain\Localization\Models\Currency;
use App\Domain\Localization\Models\Language;
use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerOrder;
use App\Domain\Marketplace\Models\SellerWithdrawal;
use App\Domain\Marketplace\Services\SellerPayoutService;
use App\Domain\Marketplace\Services\SellerService;
use App\Domain\Ops\WebserviceQuery;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderComment;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderStage;
use App\Domain\Order\Models\ShopReturn;
use App\Domain\Order\OrderStageService;
use App\Domain\Order\Services\OrderNumberService;
use App\Domain\Order\Services\PaymentRefundService;
use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\Support\SecretColumns;
use App\Domain\Promo\Models\Coupon;
use App\Domain\Security\SafeUrl;
use App\Domain\Shipping\Models\Shipment;
use App\Domain\Store\StoreContext;
use App\Domain\Tax\Models\TaxClass;
use App\Domain\Tax\Models\TaxRule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WebserviceExtendedController extends Controller
{
    public function productCombinations(Product $product): JsonResponse
    {
        $locale = Language::defaultCode();
        $variants = ProductVariant::query()
            ->with([
                'attributeValues.translations' => fn ($t) => $t->where('language_code', $locale),
                'attributeValues.attribute.translations' => fn ($t) => $t->where('language_code', $locale),
            ])
            ->where('product_id', $product->id)
            ->orderBy('position')
            ->get();

        return response()->json(['data' => $variants]);
    }

    public function syncProductCombinations(Request $request, Product $product, CombinationService $combinations): JsonResponse
    {
        $data = $request->validate([
            'combination_axes' => ['required', 'array'],
            'combination_variants' => ['required', 'array'],
            'remove_missing' => ['sometimes', 'boolean'],
        ]);

        if ($product->type !== 'combination') {
            $product->update(['type' => 'combination']);
            $product = $product->fresh();
        }

        $combinations->syncProduct($product, [
            'combination_axes' => $data['combination_axes'],
            'combination_variants' => $data['combination_variants'],
            'remove_missing_combinations' => (bool) ($data['remove_missing'] ?? true),
        ]);

        return response()->json(['ok' => true, 'product_id' => $product->id]);
    }

    public function productImages(Product $product): JsonResponse
    {
        $rows = ProductImage::query()
            ->where('product_id', $product->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductImage $img) => [
                'id' => (int) $img->id,
                'product_id' => (int) $img->product_id,
                'alt' => $img->alt,
                'position' => (int) $img->position,
                'is_cover' => $product->cover_path !== null && $product->cover_path === $img->path,
            ]);

        return response()->json(['data' => $rows]);
    }

    /**
     * Add a product image from one of: `file` (multipart upload), `content` (base64, with
     * optional `filename`) or `url` (public HTTPS). File and content let a connector send
     * images from a source shop that is not on the internet (for example a local PrestaShop).
     */
    public function attachProductImage(Request $request, Product $product, ProductService $products): JsonResponse
    {
        $maxKb = (int) config('wento.upload.max_image_kb', 5120);
        $data = $request->validate([
            'url' => ['required_without_all:file,content', 'nullable', 'url', 'max:1000'],
            'file' => ['required_without_all:url,content', 'nullable', 'file', 'max:'.$maxKb],
            'content' => ['required_without_all:url,file', 'nullable', 'string', 'max:'.(int) ceil($maxKb * 1024 * 4 / 3 + 200)],
            'filename' => ['nullable', 'string', 'max:180'],
            'alt' => ['nullable', 'string', 'max:255'],
            'is_cover' => ['sometimes', 'boolean'],
        ]);
        if (count(array_filter([filled($data['url'] ?? null), $request->hasFile('file'), filled($data['content'] ?? null)])) > 1) {
            return response()->json(['error' => 'Send one of file, content or url.'], 422);
        }

        if ($request->hasFile('file')) {
            return $this->storeImageResponse($products, $product, $request->file('file'), $data);
        }
        if (filled($data['content'] ?? null)) {
            $body = base64_decode((string) preg_replace('#^data:[^;,]+;base64,#', '', trim((string) $data['content'])), true);
            if ($body === false || $body === '') {
                return response()->json(['error' => 'content must be base64-encoded image data.'], 422);
            }
            if (strlen($body) > $maxKb * 1024) {
                return response()->json(['error' => 'Image is too large.'], 422);
            }
            $name = basename(str_replace('\\', '/', (string) ($data['filename'] ?? ''))) ?: 'image.jpg';

            return $this->withTempImage($body, $name, fn (UploadedFile $file) => $this->storeImageResponse($products, $product, $file, $data));
        }

        $url = trim($data['url']);
        if (! str_starts_with(strtolower($url), 'https://') || ! SafeUrl::isSafe($url)) {
            return response()->json(['error' => 'Image URL must be a safe public HTTPS URL.'], 422);
        }

        // SafeUrl::get pins the checked IP and refuses redirects, so the fetch cannot be steered to an internal host.
        try {
            $resp = SafeUrl::get($url, 10, true);
        } catch (\InvalidArgumentException) {
            return response()->json(['error' => 'Image URL must be a safe public HTTPS URL.'], 422);
        } catch (\Throwable) {
            return response()->json(['error' => 'Failed to download remote image.'], 422);
        }
        if (! $resp->successful()) {
            return response()->json(['error' => 'Failed to download remote image.'], 422);
        }
        $maxBytes = (int) config('wento.upload.max_image_kb', 5120) * 1024;
        if (strlen($resp->body()) > $maxBytes) {
            return response()->json(['error' => 'Remote image is too large.'], 422);
        }

        return $this->withTempImage($resp->body(), basename(parse_url($url, PHP_URL_PATH) ?: 'image.jpg'),
            fn (UploadedFile $file) => $this->storeImageResponse($products, $product, $file, $data));
    }

    /** @param  callable(UploadedFile): JsonResponse  $store */
    private function withTempImage(string $body, string $name, callable $store): JsonResponse
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wtimg_');
        if ($tmp === false) {
            return response()->json(['error' => 'Unable to allocate temp file.'], 500);
        }
        try {
            file_put_contents($tmp, $body);

            return $store(new UploadedFile($tmp, $name, null, null, true));
        } finally {
            @unlink($tmp);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function storeImageResponse(ProductService $products, Product $product, UploadedFile $file, array $data): JsonResponse
    {
        try {
            // Same path as an admin upload: raster check, size limit, cover handling and thumbnails.
            $img = $products->storeImage($product, $file, $data['alt'] ?? null, ! empty($data['is_cover']));
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->validator->errors()->first() ?: 'The file is not a supported image.'], 422);
        }

        return response()->json(['data' => ['id' => $img->id, 'product_id' => $product->id, 'position' => (int) $img->position]], 201);
    }

    public function deleteProductImage(Product $product, ProductImage $image): JsonResponse
    {
        if ((int) $image->product_id !== (int) $product->id) {
            return response()->json(['error' => 'Image does not belong to this product.'], 404);
        }
        $image->delete();

        return response()->json(['deleted' => true]);
    }

    public function productGroupPrices(Product $product): JsonResponse
    {
        return response()->json(['data' => $product->groupPrices()->get()]);
    }

    public function syncProductGroupPrices(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array'],
            'rows.*.customer_group_id' => ['required', 'integer', 'exists:customer_groups,id'],
            'rows.*.min_qty' => ['nullable', 'numeric', 'min:0.001'],
            'rows.*.price' => ['required', 'numeric', 'min:0'],
            'rows.*.is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($product, $data) {
            $product->groupPrices()->delete();
            foreach ($data['rows'] as $row) {
                ProductGroupPrice::query()->create([
                    'product_id' => $product->id,
                    'customer_group_id' => (int) $row['customer_group_id'],
                    'min_qty' => (float) ($row['min_qty'] ?? 1),
                    'price' => round((float) $row['price'], 2),
                    'is_active' => (bool) ($row['is_active'] ?? true),
                ]);
            }
        });

        return response()->json(['ok' => true, 'data' => $product->groupPrices()->get()]);
    }

    public function updateStock(Request $request, InventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['nullable', 'integer'],
            'sku' => ['nullable', 'string', 'max:120'],
            'qty' => ['required', 'numeric', 'min:0'],
            'warehouse_id' => ['nullable', 'integer'],
        ]);

        $product = ! empty($data['product_id'])
            ? Product::query()->find((int) $data['product_id'])
            : (! empty($data['sku']) ? Product::query()->where('sku', trim($data['sku']))->first() : null);

        if (! $product) {
            return response()->json(['error' => 'Product not found.'], 404);
        }

        if (! empty($data['warehouse_id'])) {
            $wh = Warehouse::query()->findOrFail((int) $data['warehouse_id']);
            $inventory->setLocationQty($product, $wh, (float) $data['qty']);
            $inventory->rollupProductStock($product->fresh());
        } else {
            $product->update(['stock_qty' => (float) $data['qty']]);
        }

        return response()->json(['ok' => true, 'product_id' => $product->id, 'stock_qty' => (float) $product->fresh()->stock_qty]);
    }

    public function warehouses(): JsonResponse
    {
        return response()->json(['data' => Warehouse::query()->orderBy('id')->get()]);
    }

    public function storeCategory(Request $request, CategoryService $categories): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'parent_id' => ['nullable', 'integer'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $locale = Language::defaultCode();
        $cat = $categories->save([
            'parent_id' => $data['parent_id'] ?? null,
            'is_enabled' => (bool) ($data['is_enabled'] ?? true),
            'translations' => [$locale => ['name' => $data['name'], 'slug' => Str::slug($data['name'])]],
        ]);

        return response()->json(['data' => $cat], 201);
    }

    public function updateCategory(Request $request, Category $category, CategoryService $categories): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'parent_id' => ['nullable', 'integer'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $locale = Language::defaultCode();
        $payload = [];
        if (array_key_exists('parent_id', $data)) {
            $payload['parent_id'] = $data['parent_id'];
        }
        if (array_key_exists('is_enabled', $data)) {
            $payload['is_enabled'] = (bool) $data['is_enabled'];
        }
        if (isset($data['name'])) {
            $payload['translations'] = [$locale => ['name' => $data['name'], 'slug' => Str::slug($data['name'])]];
        }
        $updated = $categories->save($payload, $category);

        return response()->json(['data' => $updated]);
    }

    public function destroyCategory(Category $category): JsonResponse
    {
        $category->delete();

        return response()->json(['deleted' => true]);
    }

    public function storeBrand(Request $request, BrandService $brands): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200'], 'is_enabled' => ['sometimes', 'boolean']]);
        $locale = Language::defaultCode();
        $brand = $brands->save([
            'is_enabled' => (bool) ($data['is_enabled'] ?? true),
            'translations' => [$locale => ['name' => $data['name'], 'slug' => Str::slug($data['name'])]],
        ]);

        return response()->json(['data' => $brand], 201);
    }

    public function updateBrand(Request $request, Brand $brand, BrandService $brands): JsonResponse
    {
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:200'], 'is_enabled' => ['sometimes', 'boolean']]);
        $locale = Language::defaultCode();
        $payload = [];
        if (array_key_exists('is_enabled', $data)) {
            $payload['is_enabled'] = (bool) $data['is_enabled'];
        }
        if (isset($data['name'])) {
            $payload['translations'] = [$locale => ['name' => $data['name'], 'slug' => Str::slug($data['name'])]];
        }
        $updated = $brands->save($payload, $brand);

        return response()->json(['data' => $updated]);
    }

    public function destroyBrand(Brand $brand): JsonResponse
    {
        $brand->delete();

        return response()->json(['deleted' => true]);
    }

    public function storeSupplier(Request $request, SupplierService $suppliers): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $locale = Language::defaultCode();
        $sup = $suppliers->save([
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'is_enabled' => (bool) ($data['is_enabled'] ?? true),
            'translations' => [$locale => ['name' => $data['name']]],
        ]);

        return response()->json(['data' => $sup], 201);
    }

    public function updateSupplier(Request $request, Supplier $supplier, SupplierService $suppliers): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $locale = Language::defaultCode();
        $payload = array_intersect_key($data, array_flip(['email', 'phone', 'is_enabled']));
        if (isset($data['name'])) {
            $payload['translations'] = [$locale => ['name' => $data['name']]];
        }

        return response()->json(['data' => $suppliers->save($payload, $supplier)]);
    }

    public function destroySupplier(Supplier $supplier): JsonResponse
    {
        $supplier->delete();

        return response()->json(['deleted' => true]);
    }

    public function storeTag(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $locale = Language::defaultCode();
        $name = trim(strip_tags($data['name']));
        $slug = Str::slug($name);

        // The slug lives on the translation and is unique per language, so an existing tag is returned instead.
        $existing = Tag::query()
            ->whereHas('translations', fn ($q) => $q->where('language_code', $locale)->where(fn ($w) => $w->where('name', $name)->orWhere('slug', $slug)))
            ->first();
        if ($existing) {
            return response()->json(['data' => $existing->load('translations')], 200);
        }

        $tag = DB::transaction(function () use ($locale, $name, $slug) {
            $tag = Tag::query()->create([]);
            TagTranslation::query()->create([
                'tag_id' => $tag->id,
                'language_code' => $locale,
                'name' => $name,
                'slug' => $slug !== '' ? $slug : 'tag-'.$tag->id,
            ]);

            return $tag;
        });

        return response()->json(['data' => $tag->load('translations')], 201);
    }

    public function destroyTag(Tag $tag): JsonResponse
    {
        $tag->delete();

        return response()->json(['deleted' => true]);
    }

    public function reviews(Request $request): JsonResponse
    {
        $q = Review::query()->orderByDesc('id');
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return WebserviceQuery::paginate($request, $q, fn (Review $r) => $r->toArray());
    }

    public function updateReview(Request $request, Review $review): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'string', 'in:pending,approved,rejected']]);
        $review->forceFill(['status' => $data['status']])->save();

        return response()->json(['data' => $review->fresh()]);
    }

    public function storeOrder(Request $request, OrderNumberService $numbers, OrderStageService $stages): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'number' => ['nullable', 'string', 'max:80'],
            'customer_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:40'],
            'currency_code' => ['nullable', 'string', 'max:8'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'tax_total' => ['nullable', 'numeric', 'min:0'],
            'shipping_total' => ['nullable', 'numeric', 'min:0'],
            'grand_total' => ['required', 'numeric', 'min:0'],
            'paid' => ['sometimes', 'boolean'],
            'billing_address' => ['required', 'array'],
            'shipping_address' => ['nullable', 'array'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.combination_id' => ['nullable', 'integer'],
            'items.*.sku' => ['nullable', 'string', 'max:80'],
            'items.*.name' => ['required', 'string', 'max:200'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.total' => ['nullable', 'numeric', 'min:0'],
        ]);

        // A retried import with the same order number returns the order it already created.
        if (! empty($data['number'])) {
            $existing = Order::query()->where('number', trim($data['number']))->first();
            if ($existing) {
                return response()->json(['data' => $existing->load('items')], 200);
            }
        }

        $paid = (bool) ($data['paid'] ?? false);
        $stage = $stages->findByCode($data['status'] ?? ($paid ? 'processing' : 'pending'));
        $currency = strtoupper((string) ($data['currency_code'] ?? (Currency::query()->where('is_default', true)->value('code') ?: 'USD')));
        $grand = round((float) $data['grand_total'], 2);

        $order = DB::transaction(function () use ($data, $numbers, $stage, $paid, $currency, $grand) {
            $order = Order::createTrusted([
                'store_id' => app(StoreContext::class)->id(),
                'customer_id' => $data['customer_id'] ?? null,
                'number' => $data['number'] ?? $numbers->next(),
                'email' => strtolower(trim($data['email'])),
                'status' => $stage?->code ?? 'pending',
                'order_stage_id' => $stage?->id,
                'payment_status' => $paid ? 'paid' : 'pending',
                'currency_code' => $currency,
                'currency_rate' => 1,
                'subtotal' => round((float) ($data['subtotal'] ?? $grand), 2),
                'tax_total' => round((float) ($data['tax_total'] ?? 0), 2),
                'shipping_total' => round((float) ($data['shipping_total'] ?? 0), 2),
                'grand_total' => $grand,
                'amount_paid' => $paid ? $grand : 0,
                'amount_due' => $paid ? 0 : $grand,
                'billing_address' => $data['billing_address'],
                'shipping_address' => $data['shipping_address'] ?? $data['billing_address'],
                'channel' => 'webservice',
            ]);

            foreach ($data['items'] as $item) {
                $qty = (float) $item['qty'];
                $unit = round((float) $item['unit_price'], 2);
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $item['product_id'] ?? null,
                    'combination_id' => $item['combination_id'] ?? null,
                    'sku' => $item['sku'] ?? 'WS-ITEM',
                    'name' => $item['name'],
                    'qty' => $qty,
                    'unit_price' => $unit,
                    'tax_amount' => round((float) ($item['tax_amount'] ?? 0), 2),
                    'total' => round((float) ($item['total'] ?? ($unit * $qty)), 2),
                ]);
            }

            return $order->fresh('items');
        });

        return response()->json(['data' => $order], 201);
    }

    public function orderShipments(Order $order): JsonResponse
    {
        return response()->json(['data' => Shipment::query()->where('order_id', $order->id)->get()]);
    }

    public function storeShipment(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            // "carrier_name" is the name this endpoint documented first; "carrier" matches the column.
            'carrier' => ['required_without:carrier_name', 'nullable', 'string', 'max:120'],
            'carrier_name' => ['required_without:carrier', 'nullable', 'string', 'max:120'],
            'tracking_number' => ['required', 'string', 'max:120'],
            'tracking_url' => ['nullable', 'url', 'max:500'],
            'status' => ['nullable', 'string', 'max:32'],
        ]);

        $shipment = Shipment::query()->create([
            'order_id' => $order->id,
            'carrier' => trim((string) ($data['carrier'] ?? $data['carrier_name'])),
            'tracking_number' => $data['tracking_number'],
            'tracking_url' => $data['tracking_url'] ?? null,
            'status' => $data['status'] ?? 'shipped',
            'shipped_at' => now(),
        ]);

        return response()->json(['data' => $shipment], 201);
    }

    public function refundOrder(Request $request, Order $order, PaymentRefundService $refunds): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $refunds->refundAmount($order, round((float) $data['amount'], 2), (string) ($data['reason'] ?? 'Webservice refund'));

        return response()->json(['data' => $order->fresh()]);
    }

    public function storeOrderNote(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:1000'],
            'is_customer_visible' => ['sometimes', 'boolean'],
        ]);
        $comment = OrderComment::query()->create([
            'order_id' => $order->id,
            'author_type' => 'system',
            'author_id' => null,
            'body' => trim(strip_tags($data['body'])),
            'visibility' => ($data['is_customer_visible'] ?? false) ? OrderComment::VISIBILITY_CUSTOMER : OrderComment::VISIBILITY_PRIVATE,
        ]);

        return response()->json(['data' => $comment], 201);
    }

    public function orderStages(): JsonResponse
    {
        return response()->json(['data' => OrderStage::query()->orderBy('position')->get()]);
    }

    public function returns(Request $request): JsonResponse
    {
        $q = ShopReturn::query()->orderByDesc('id');
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return WebserviceQuery::paginate($request, $q, fn (ShopReturn $r) => $r->toArray());
    }

    public function destroyCustomer(Customer $customer): JsonResponse
    {
        $customer->delete();

        return response()->json(['deleted' => true]);
    }

    public function storeAddress(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:80'],
            'postal_code' => ['nullable', 'string', 'max:32'],
            'country_code' => ['required', 'string', 'size:2'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $addr = CustomerAddress::query()->create($data);

        return response()->json(['data' => $addr], 201);
    }

    public function updateAddress(Request $request, CustomerAddress $address): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'line1' => ['sometimes', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:80'],
            'postal_code' => ['nullable', 'string', 'max:32'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);
        $address->update($data);

        return response()->json(['data' => $address->fresh()]);
    }

    public function destroyAddress(CustomerAddress $address): JsonResponse
    {
        $address->delete();

        return response()->json(['deleted' => true]);
    }

    public function storeCustomerGroup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:50'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tax_exempt' => ['sometimes', 'boolean'],
        ]);
        $group = CustomerGroup::query()->create([
            'name' => $data['name'],
            'code' => $data['code'] ?? Str::slug($data['name']),
            'discount_percent' => (float) ($data['discount_percent'] ?? 0),
            'tax_exempt' => (bool) ($data['tax_exempt'] ?? false),
        ]);

        return response()->json(['data' => $group], 201);
    }

    public function updateCustomerGroup(Request $request, CustomerGroup $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'tax_exempt' => ['sometimes', 'boolean'],
        ]);
        $group->update($data);

        return response()->json(['data' => $group->fresh()]);
    }

    public function destroyCustomerGroup(CustomerGroup $group): JsonResponse
    {
        $group->delete();

        return response()->json(['deleted' => true]);
    }

    public function coupons(Request $request): JsonResponse
    {
        return WebserviceQuery::paginate($request, Coupon::query()->orderByDesc('id'), fn (Coupon $c) => $c->toArray());
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'unique:coupons,code'],
            'type' => ['required', 'string', 'in:percent,fixed'],
            'value' => ['required', 'numeric', 'min:0'],
            'min_cart' => ['nullable', 'numeric', 'min:0'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $coupon = Coupon::query()->create([
            'code' => strtoupper(trim($data['code'])),
            'type' => $data['type'],
            'value' => round((float) $data['value'], 2),
            'min_cart' => $data['min_cart'] ?? null,
            'max_uses' => $data['max_uses'] ?? null,
            'is_enabled' => (bool) ($data['is_enabled'] ?? true),
        ]);

        return response()->json(['data' => $coupon], 201);
    }

    public function destroyCoupon(Coupon $coupon): JsonResponse
    {
        $coupon->delete();

        return response()->json(['deleted' => true]);
    }

    public function taxClasses(): JsonResponse
    {
        return response()->json(['data' => TaxClass::query()->orderBy('id')->get()]);
    }

    public function taxRules(): JsonResponse
    {
        return response()->json(['data' => TaxRule::query()->with(['taxRate', 'zone'])->orderBy('id')->get()]);
    }

    public function paymentMethods(): JsonResponse
    {
        return response()->json([
            'data' => PaymentMethod::query()
                ->where('is_enabled', true)
                ->orderBy('position')
                ->get(['id', 'code', 'name', 'driver', 'position', 'is_enabled']),
        ]);
    }

    public function sellers(Request $request): JsonResponse
    {
        $q = Seller::query()->orderByDesc('id');
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return WebserviceQuery::paginate($request, $q, fn (Seller $s) => SecretColumns::strip($s->toArray()));
    }

    public function updateSellerStatus(Request $request, Seller $seller, SellerService $sellers): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'string', 'in:approve,reject,block,suspend,reactivate'],
            'note' => ['nullable', 'string', 'max:500'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        $updated = $sellers->review($seller, $data['action'], $data['note'] ?? null, null, $data['commission_rate'] ?? null);

        return response()->json(['data' => $updated]);
    }

    public function sellerOrders(Request $request): JsonResponse
    {
        $q = SellerOrder::query()->orderByDesc('id');
        if ($sid = $request->integer('seller_id')) {
            $q->where('seller_id', $sid);
        }
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return WebserviceQuery::paginate($request, $q, fn (SellerOrder $row) => SecretColumns::strip($row->withCustomerData()->toArray()));
    }

    public function sellerPayouts(Request $request): JsonResponse
    {
        $q = SellerWithdrawal::query()->orderByDesc('id');
        if ($sid = $request->integer('seller_id')) {
            $q->where('seller_id', $sid);
        }
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return WebserviceQuery::paginate($request, $q, fn (SellerWithdrawal $row) => SecretColumns::strip($row->toArray()));
    }

    public function processSellerPayout(Request $request, SellerWithdrawal $withdrawal, SellerPayoutService $payouts): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'string', 'in:review,approve,reject,process,pay,fail,retry'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $updated = $payouts->process($withdrawal, $data['action'], null, $data['note'] ?? null);

        return response()->json(['data' => $updated]);
    }
}
