<?php

namespace Tests\Unit;

use App\Domain\Installer\ApacheHtaccess;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Security (audit H10): .env, logs and source must stay private on Apache without
 * mod_rewrite, and older installs pick the rules up on the next ensure().
 */
class ApacheHtaccessDenyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/wento-ht-'.uniqid();
        foreach (['public', 'storage/logs', 'storage/framework', 'config', 'vendor'] as $dir) {
            File::ensureDirectoryExists($this->root.'/'.$dir);
        }
        file_put_contents($this->root.'/public/.htaccess', "RewriteEngine On\nRewriteBase /\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_write_adds_rewrite_independent_denies(): void
    {
        ApacheHtaccess::write($this->root, 'http://shop.test');

        $root = (string) file_get_contents($this->root.'/.htaccess');
        $this->assertStringContainsString('WENTO-DENY-FILES', $root);
        foreach (['storage/logs', 'storage/framework', 'config', 'vendor'] as $dir) {
            $this->assertStringContainsString('Require all denied', (string) file_get_contents($this->root.'/'.$dir.'/.htaccess'), $dir);
        }
    }

    public function test_ensure_upgrades_an_older_install(): void
    {
        ApacheHtaccess::write($this->root, 'http://shop.test');
        $old = str_replace(ApacheHtaccess::denyFilesBlock(), '', (string) file_get_contents($this->root.'/.htaccess'));
        file_put_contents($this->root.'/.htaccess', $old);
        unlink($this->root.'/storage/logs/.htaccess');

        $this->assertTrue(ApacheHtaccess::ensure($this->root, 'http://shop.test'));
        $this->assertStringContainsString('WENTO-DENY-FILES', (string) file_get_contents($this->root.'/.htaccess'));
        $this->assertFileExists($this->root.'/storage/logs/.htaccess');
    }

    public function test_shipped_root_htaccess_has_the_deny_block(): void
    {
        $this->assertStringContainsString('WENTO-DENY-FILES', (string) file_get_contents(base_path('.htaccess')));
        $this->assertStringContainsString('WENTO-DENY-FILES', (string) file_get_contents(base_path('package/preinstall.htaccess')));
    }
}
