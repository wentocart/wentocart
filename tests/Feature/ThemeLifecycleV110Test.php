<?php

namespace Tests\Feature;

use App\Domain\Theme\ThemeInstaller;
use App\Domain\Theme\ThemeManifest;
use App\Domain\Theme\ThemeRouteRegistry;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class ThemeLifecycleV110Test extends TestCase
{
    public function test_theme_route_registry_blocks_reserved_prefixes_and_matches_theme_routes(): void
    {
        $registry = new ThemeRouteRegistry();
        $conflicts = $registry->conflicts(['/admin/custom', '/api/leak', '/lookbook', '/atelier/*']);
        $this->assertCount(2, $conflicts);

        $manifest = ThemeManifest::fromArray([
            'name' => 'atelier',
            'display_name' => 'Atelier',
            'version' => '1.0.0',
            'package_type' => 'spa-dist',
            'engine' => 'spa-dist',
            'routes' => ['/lookbook', '/atelier/*'],
        ], sys_get_temp_dir(), false);

        $this->assertTrue($registry->matches($manifest, 'lookbook'));
        $this->assertTrue($registry->matches($manifest, 'atelier/spring-2026'));
        $this->assertFalse($registry->matches($manifest, 'unknown-page'));
    }

    public function test_theme_installer_rejects_jsx_source_files_in_production_zip(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'theme_bad_').'.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('theme.json', json_encode([
            'name' => 'bad-theme',
            'version' => '1.0.0',
            'package_type' => 'spa-dist',
            'engine' => 'spa-dist',
        ]));
        $zip->addFromString('src/App.jsx', 'export default function App() {}');
        $zip->close();

        $upload = new UploadedFile($zipPath, 'bad-theme.zip', 'application/zip', null, true);
        $installer = app(ThemeInstaller::class);

        $this->expectException(ValidationException::class);
        try {
            $installer->install($upload);
        } finally {
            @unlink($zipPath);
        }
    }
}
