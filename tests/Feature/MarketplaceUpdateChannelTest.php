<?php

namespace Tests\Feature;

use App\Domain\Plugin\MarketplaceUpdateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketplaceUpdateChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_latest_versions_empty_when_not_connected(): void
    {
        config([
            'wento.marketplace.connected' => false,
            'wento.marketplace.url' => '',
        ]);

        $this->assertSame([], app(MarketplaceUpdateChannel::class)->latestVersions());
    }

    public function test_latest_versions_merge_remote_when_connected(): void
    {
        config([
            'wento.marketplace.connected' => true,
            'wento.marketplace.url' => 'https://marketplace.test',
        ]);

        Http::fake([
            // Versions come from the (checksummed) catalog since one-click install shipped.
            'https://marketplace.test/api/v1/extensions/catalog' => Http::response([
                'items' => [['vendor' => 'weblytic', 'name' => 'wtsstripe', 'version' => '9.9.9', 'free' => true, 'sha256' => str_repeat('a', 64)]],
            ], 200),
        ]);

        $latest = app(MarketplaceUpdateChannel::class)->latestVersions();
        $this->assertSame('9.9.9', $latest['weblytic/wtsstripe'] ?? null);
    }

    public function test_download_zip_requires_connection(): void
    {
        config([
            'wento.marketplace.connected' => false,
            'wento.marketplace.url' => '',
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(MarketplaceUpdateChannel::class)->downloadZip('weblytic', 'wtsstripe');
    }

    public function test_download_zip_returns_uploaded_file(): void
    {
        config([
            'wento.marketplace.connected' => true,
            'wento.marketplace.url' => 'https://marketplace.test',
        ]);

        $zipBytes = $this->zipWithManifest('weblytic', 'wtsstripe');
        Http::fake([
            'https://marketplace.test/api/v1/extensions/catalog' => Http::response([
                'items' => [['vendor' => 'weblytic', 'name' => 'wtsstripe', 'version' => '1.1.0', 'free' => true, 'sha256' => hash('sha256', $zipBytes)]],
            ], 200),
            'https://marketplace.test/api/v1/extensions/weblytic/wtsstripe/download' => Http::response($zipBytes, 200, [
                'Content-Type' => 'application/zip',
            ]),
        ]);

        $file = app(MarketplaceUpdateChannel::class)->downloadZip('weblytic', 'wtsstripe');
        $this->assertTrue($file->isValid() || is_file($file->getRealPath()));
        $this->assertStringEndsWith('.zip', $file->getClientOriginalName());
        @unlink($file->getRealPath());
    }

    public function test_download_zip_refuses_a_listing_that_ships_another_extension(): void
    {
        config([
            'wento.marketplace.connected' => true,
            'wento.marketplace.url' => 'https://marketplace.test',
        ]);

        // A free listing "acme/foo" whose zip claims to be the Stripe extension.
        $zipBytes = $this->zipWithManifest('weblytic', 'wtsstripe');
        Http::fake([
            'https://marketplace.test/api/v1/extensions/catalog' => Http::response([
                'items' => [['vendor' => 'acme', 'name' => 'foo', 'version' => '1.0.0', 'free' => true, 'sha256' => hash('sha256', $zipBytes)]],
            ], 200),
            'https://marketplace.test/api/v1/extensions/acme/foo/download' => Http::response($zipBytes, 200, [
                'Content-Type' => 'application/zip',
            ]),
        ]);

        try {
            app(MarketplaceUpdateChannel::class)->downloadZip('acme', 'foo');
            $this->fail('A zip for another extension must be refused.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('not acme/foo', collect($e->errors())->flatten()->first());
        }
    }

    private function zipWithManifest(string $vendor, string $name): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt').'.zip';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString($name.'/app.json', json_encode(['vendor' => $vendor, 'name' => $name, 'version' => '1.1.0']));
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
