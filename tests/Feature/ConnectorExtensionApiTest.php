<?php

namespace Tests\Feature;

use App\Domain\Catalog\Models\Product;
use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\ModuleCatalogWrite;
use App\Domain\Plugin\Support\ModuleQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ConnectorExtensionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_module_query_allows_connector_tables_and_strips_secret_columns(): void
    {
        // orders.read is a certified-only capability since 1.1.0.
        $manifest = PluginManifest::fromArray([
            'vendor' => 'wentocart',
            'name' => 'connector-test',
            'version' => '1.0.0',
            'type' => 'certified',
            'capabilities' => [Capabilities::CATALOG_READ, Capabilities::ORDERS_READ],
        ], sys_get_temp_dir());

        $query = new class($manifest) extends ModuleQuery
        {
            public function exposeCleanColumns(array $columns): array
            {
                return $this->cleanColumns($columns);
            }
        };

        $clean = $query->exposeCleanColumns(['id', 'code', 'name', 'config', 'secret', 'api_key', 'password']);
        $this->assertSame(['id', 'code', 'name'], $clean);
    }

    public function test_attach_remote_image_rejects_non_https_and_private_ips(): void
    {
        // Fetching a remote URL needs http.outbound, which only certified apps may declare.
        $manifest = PluginManifest::fromArray([
            'vendor' => 'wentocart',
            'name' => 'connector-test',
            'version' => '1.0.0',
            'type' => 'certified',
            'capabilities' => [Capabilities::CATALOG_WRITE, Capabilities::HTTP_OUTBOUND],
        ], sys_get_temp_dir());

        $product = Product::query()->create([
            'type' => 'simple',
            'sku' => 'CONN-'.uniqid(),
            'price' => 10,
            'is_enabled' => true,
        ]);

        $catalog = new ModuleCatalogWrite($manifest);

        try {
            $catalog->attachRemoteImage((int) $product->id, 'http://127.0.0.1/test.jpg');
            $this->fail('A non-https image URL must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('url', $e->errors());
        }

        try {
            $catalog->attachRemoteImage((int) $product->id, 'https://127.0.0.1/test.jpg');
            $this->fail('A private-address image URL must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('url', $e->errors());
        }
    }
}
