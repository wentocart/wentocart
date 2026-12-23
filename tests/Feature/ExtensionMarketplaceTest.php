<?php

namespace Tests\Feature;

use App\Domain\Plugin\ExtensionMarketplace;
use App\Domain\Plugin\PluginRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExtensionMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_marketplace_catalog_endpoint(): void
    {
        $this->seed();

        $response = $this->getJson('/api/v1/extensions/marketplace');
        $response->assertOk()
            ->assertJsonStructure([
                'version',
                'count',
                'extensions',
                'local_available',
            ]);

        $ids = collect($response->json('extensions'))->pluck('id')->filter()->values()->all();
        $this->assertContains('weblytic/wtsstripe', $ids);
        $this->assertContains('weblytic/mainmenu', $ids);
        $this->assertSame(count($response->json('extensions')), (int) $response->json('count'));
        $this->assertSame($this->expectedIds(), $ids);
        // Intentionally small seed shelf — do not require a 200+ seed.
        $this->assertLessThan(20, $this->seedCatalogCount());
    }

    public function test_marketplace_discovers_on_disk_packages(): void
    {
        $payload = app(ExtensionMarketplace::class)->payload();
        $ids = collect($payload['extensions'])->pluck('id')->filter()->values()->all();
        $this->assertContains('weblytic/wtsstripe', $ids);
        $this->assertContains('weblytic/mainmenu', $ids);
        $this->assertSame(count($payload['extensions']), (int) $payload['count']);
        // Every on-disk package (bundled weblytic apps included) is listed once.
        $this->assertSame($this->expectedIds(), $ids);
        $this->assertLessThan(20, $this->seedCatalogCount());
    }

    /**
     * Seed catalog rows plus on-disk packages, de-duplicated and sorted like the payload.
     *
     * @return list<string>
     */
    private function expectedIds(): array
    {
        $ids = [];
        foreach ($this->seedCatalogRows() as $row) {
            $ids[] = strtolower($row['vendor'].'/'.$row['name']);
        }
        foreach (app(PluginRegistry::class)->discover() as $manifest) {
            $ids[] = $manifest->id();
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $ids;
    }

    private function seedCatalogCount(): int
    {
        return count($this->seedCatalogRows());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function seedCatalogRows(): array
    {
        $path = app(ExtensionMarketplace::class)->catalogPath();
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];

        return array_values(array_filter(
            $decoded['extensions'] ?? [],
            fn ($row) => is_array($row) && ! empty($row['vendor']) && ! empty($row['name'])
        ));
    }
}
