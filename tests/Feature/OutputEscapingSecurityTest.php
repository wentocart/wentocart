<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Supplier;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Models\Review;
use App\Domain\Catalog\Models\Warehouse;
use App\Domain\Order\InvoiceDocument;
use App\Domain\Order\Models\Order;
use App\Domain\Settings\DocumentPdf;
use App\Domain\Settings\DocumentTemplateCatalog;
use App\Domain\Settings\Models\DocumentTemplate;
use App\Domain\Settings\Models\EmailTemplate;
use App\Domain\Settings\ShopMailer;
use App\Domain\Settings\ShopSetting;
use App\Domain\Store\StoreContext;
use App\Mail\ShopHtmlMail;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OutputEscapingSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '<img src=x onerror=alert(1)>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    // M20: customer values are escaped in document templates.
    public function test_document_template_escapes_customer_values_but_keeps_built_html(): void
    {
        DocumentTemplateCatalog::seed();
        $template = DocumentTemplate::query()->where('code', 'invoice')->firstOrFail();
        $template->update([
            'body' => '<html><body><h1>{{billing_name}}</h1><p>{{customer_name}}</p><table>{{items_rows}}</table></body></html>',
            'is_enabled' => true,
            'is_in_use' => true,
        ]);
        $template->translations()->update(['body' => $template->body]);

        $order = Order::createTrusted([
            'number' => 'SEC-ESC-1',
            'email' => 'buyer.escape@example.test',
            'status' => 'processing',
            'currency_code' => 'USD',
            'currency_rate' => 1,
            'subtotal' => 10,
            'tax_total' => 0,
            'tax_details' => [],
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => 10,
            'payment_status' => 'paid',
            'billing_address' => ['first_name' => self::PAYLOAD, 'last_name' => 'Doe', 'line1' => '1 Road', 'country_code' => 'US'],
            'shipping_address' => ['first_name' => 'Ada', 'last_name' => 'Doe', 'line1' => '1 Road', 'country_code' => 'US'],
        ]);
        $order->items()->create([
            'sku' => 'SEC-1', 'name' => 'Widget', 'qty' => 1, 'unit_price' => 10,
            'tax_rate' => 0, 'tax_amount' => 0, 'total' => 10,
        ]);

        $html = app(InvoiceDocument::class)->html($order->fresh());

        $this->assertStringNotContainsString(self::PAYLOAD, $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; Doe', $html);
        // Merchant template HTML and the item rows built by the renderer stay HTML.
        $this->assertStringContainsString('<h1>', $html);
        $this->assertStringContainsString('<tr><td>', $html);
    }

    // M20: customer values are escaped in templated emails (subject stays plain text).
    public function test_templated_email_escapes_customer_values(): void
    {
        Mail::fake();
        $template = EmailTemplate::query()->whereIn('code', array_filter([
            \App\Domain\Settings\MailEvents::recipient(\App\Domain\Settings\MailEvents::CUSTOMER_CREATED, 'customer')['template'] ?? null,
        ]))->firstOrFail();
        $template->forceFill([
            'subject' => 'Hello {{customer_name}}',
            'body' => '<p>Hello {{customer_name}}</p>',
            'is_enabled' => true,
        ])->save();

        $customer = Customer::factory()->create([
            'store_id' => app(StoreContext::class)->requireId(),
            'name' => self::PAYLOAD,
            'first_name' => self::PAYLOAD,
            'last_name' => '',
            'email' => 'buyer.escape@example.test',
        ]);
        app(ShopMailer::class)->customerCreated($customer);

        Mail::assertSent(ShopHtmlMail::class, function (ShopHtmlMail $mail) {
            return $mail->hasTo('buyer.escape@example.test')
                && ! str_contains($mail->htmlBody, '<img')
                && str_contains($mail->htmlBody, '<p>Hello &lt;img src=x onerror=alert(1)&gt;')
                && str_contains($mail->emailSubject, self::PAYLOAD);
        });
    }

    // M20: dompdf no longer fetches remote URLs (SSRF).
    public function test_pdf_renderer_does_not_fetch_remote_urls(): void
    {
        $options = app(DocumentPdf::class)->options();

        $this->assertFalse((bool) $options->getIsRemoteEnabled());
        [$allowed] = $options->validateRemoteUri('http://169.254.169.254/latest/meta-data/');
        $this->assertFalse($allowed);
        [$local] = $options->validateLocalUri('/etc/passwd');
        $this->assertFalse($local);
    }

    public function test_pdf_renderer_embeds_own_storage_images_from_disk(): void
    {
        $pdf = app(DocumentPdf::class);
        Storage::disk('public')->put('sec-test/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        try {
            $html = $pdf->localizeAssets('<img src="/storage/sec-test/logo.png"><img src="'.rtrim((string) config('app.url'), '/').'/storage/sec-test/logo.png"><img src="https://evil.example/storage/sec-test/logo.png">');
            // Embedded paths use forward slashes (also on Windows, where dompdf accepts them).
            $local = str_replace(DIRECTORY_SEPARATOR, '/', (string) realpath(storage_path('app/public/sec-test/logo.png')));
            $this->assertSame(2, substr_count($html, 'src="'.$local.'"'));
            $this->assertStringContainsString('https://evil.example/storage/sec-test/logo.png', $html);
            $this->assertStringStartsWith('%PDF', $pdf->output('<html><body><img src="/storage/sec-test/logo.png"></body></html>'));
        } finally {
            Storage::disk('public')->deleteDirectory('sec-test');
        }
    }

    private static function polyglot(string $name): UploadedFile
    {
        // A valid GIF header followed by HTML: sniffed as image/gif, would render as HTML if saved as .html.
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

        $path = tempnam(sys_get_temp_dir(), 'poly');
        file_put_contents($path, $gif.'<script>alert(document.cookie)</script>');

        // A real (test-mode) UploadedFile, so the MIME type is sniffed from content as in production.
        return new UploadedFile($path, $name, null, null, true);
    }

    /** @return array<string, array{0: string}> */
    public static function logoNameProvider(): array
    {
        return [
            'html name (rejected or stored as gif)' => ['logo.html'],
            'mismatched image name (stored as gif)' => ['logo.jpg'],
        ];
    }

    private function assertLogoSafe(?string $path, string $clientName): void
    {
        if ($clientName === 'logo.html' && $path === null) {
            return; // rejected outright
        }
        $this->assertNotNull($path);
        $this->assertStringEndsWith('.gif', (string) $path, 'extension must come from the sniffed MIME type');
    }

    // M21: warehouse logos get an extension from the sniffed MIME type, not the client name.
    #[DataProvider('logoNameProvider')]
    public function test_warehouse_logo_extension_comes_from_detected_mime(string $clientName): void
    {
        Storage::fake('public');
        $this->actingAs(Admin::query()->first(), 'admin');

        $res = $this->post('/admin/warehouses', [
            'name' => 'Sec Warehouse',
            'code' => 'SECWH1',
            'email' => 'wh@example.test',
            'address' => '1 Dock Road',
            'city' => 'Springfield',
            'state' => 'IL',
            'postcode' => '62701',
            'country' => 'US',
            'logo' => self::polyglot($clientName),
        ]);
        if ($clientName !== 'logo.html') {
            $res->assertSessionHasNoErrors();
        }

        $path = Warehouse::query()->where('code', 'SECWH1')->value('logo_path');
        $this->assertLogoSafe($path, $clientName);
        $this->assertSame([], array_values(array_filter(
            Storage::disk('public')->allFiles('warehouses'),
            fn (string $f) => ! str_ends_with($f, '.gif'),
        )));
    }

    // M21: supplier logos get an extension from the sniffed MIME type, not the client name.
    #[DataProvider('logoNameProvider')]
    public function test_supplier_logo_extension_comes_from_detected_mime(string $clientName): void
    {
        Storage::fake('public');
        $disk = (string) \App\Domain\Settings\ObjectStorageSettings::diskName();
        Storage::fake($disk);
        $this->actingAs(Admin::query()->first(), 'admin');

        $res = $this->post('/admin/suppliers', [
            'name' => 'Sec Supplier',
            'email' => 'sup@example.test',
            'address' => '1 Main Street',
            'city' => 'Springfield',
            'state' => 'IL',
            'postcode' => '62701',
            'country' => 'US',
            'is_enabled' => true,
            'logo' => self::polyglot($clientName),
        ]);
        if ($clientName !== 'logo.html') {
            $res->assertSessionHasNoErrors();
        }

        $path = Supplier::query()->whereHas('translations', fn ($q) => $q->where('name', 'Sec Supplier'))->value('logo_path');
        $this->assertLogoSafe($path, $clientName);
        $this->assertSame([], array_values(array_filter(
            Storage::disk($disk)->allFiles('suppliers'),
            fn (string $f) => ! str_ends_with($f, '.gif'),
        )));
    }

    /** @return array<string, array{0: string}> */
    public static function reviewStatusProvider(): array
    {
        return [
            'rejected' => ['?status=rejected'],
            'disapproved' => ['?status=disapproved'],
            'pending' => ['?status=pending'],
            'unknown' => ['?status=x'],
            'empty' => ['?status='],
        ];
    }

    // M22: the public reviews endpoint only lists approved reviews.
    #[DataProvider('reviewStatusProvider')]
    public function test_public_reviews_endpoint_only_returns_approved(string $query): void
    {
        $product = $this->productWithReviews();

        $rows = $this->getJson('/api/v1/store/products/'.$product->id.'/reviews'.$query)->assertOk()->json();

        $this->assertSame(['Approved one'], array_column($rows, 'title'));
    }

    public function test_public_graphql_reviews_only_return_approved(): void
    {
        $product = $this->productWithReviews();

        foreach (['pending', 'rejected', ''] as $status) {
            $res = $this->postJson('/api/v1/graphql', [
                'query' => 'query ($pid: Int!, $s: String) { productReviews(product_id: $pid, status: $s, first: 10) { edges { node { title } } } }',
                'variables' => ['pid' => (int) $product->id, 's' => $status],
            ])->assertOk();
            $titles = collect($res->json('data.productReviews.edges') ?? [])->pluck('node.title')->all();
            $this->assertSame(['Approved one'], $titles, 'status='.$status);
        }
    }

    private function productWithReviews(): Product
    {
        ShopSetting::put('api.require_storefront_key', false);
        $storeId = app(StoreContext::class)->requireId();
        $product = Product::query()->where('sku', 'DEMO-001')->firstOrFail();
        foreach ([
            ['Approved one', Review::STATUS_APPROVED],
            ['Pending one', Review::STATUS_PENDING],
            ['Rejected one', Review::STATUS_REJECTED],
        ] as [$title, $status]) {
            Review::query()->create([
                'product_id' => $product->id,
                'customer_id' => Customer::factory()->create(['store_id' => $storeId])->id,
                'rating' => 4,
                'title' => $title,
                'body' => $title,
                'is_approved' => $status === Review::STATUS_APPROVED,
                'status' => $status,
            ]);
        }

        return $product;
    }
}
