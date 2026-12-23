<?php

namespace Tests\Unit;

use App\Domain\Plugin\CertifiedApps;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\SecurityScanner;
use App\Domain\Plugin\StructureValidator;
use Tests\TestCase;

class CertifiedAppsStripeAllowlistTest extends TestCase
{
    public function test_wtsstripe_capabilities_are_allowed_unsigned(): void
    {
        $path = base_path('extensions/weblytic/wtsstripe');
        $raw = json_decode((string) file_get_contents($path.'/app.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifest = PluginManifest::fromArray($raw, $path, false);

        $this->assertTrue(CertifiedApps::communityUnsignedAllowed($manifest));
        $this->assertTrue(CertifiedApps::mayInstall($manifest));
    }

    public function test_wtsstripe_tree_passes_structure_and_security_scan(): void
    {
        $path = base_path('extensions/weblytic/wtsstripe');
        $raw = json_decode((string) file_get_contents($path.'/app.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifest = PluginManifest::fromArray($raw, $path, false);

        app(StructureValidator::class)->assertStandardTree($path, $manifest);
        app(SecurityScanner::class)->assertSafeTree($path, $manifest);
        $this->assertTrue(true);
    }
}