<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Proves project-local pdo_pgsql binaries under tools/php-ext can load
 * (API CI has pdo_pgsql; host apt install may be blocked by sudo).
 */
class PdoPgsqlExtensionTest extends TestCase
{
    public function test_project_local_pdo_pgsql_extension_files_exist(): void
    {
        $this->requireRepoPath('tools/php-ext');
        $dir = base_path('tools/php-ext');
        $this->assertFileExists($dir.'/pdo_pgsql.so');
        $this->assertFileExists($dir.'/pgsql.so');
        $this->assertFileExists(base_path('tools/php-with-pgsql'));
    }

    public function test_wrapper_loads_pdo_pgsql(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('tools/php-with-pgsql is a bash wrapper for Linux builds.');
        }
        $wrapper = base_path('tools/php-with-pgsql');
        $cmd = escapeshellarg($wrapper).' -r '.escapeshellarg(
            'echo extension_loaded("pdo_pgsql") ? "yes" : "no";'
        );
        $out = trim((string) shell_exec($cmd.' 2>/dev/null'));
        $this->assertSame('yes', $out, 'Expected tools/php-with-pgsql to load pdo_pgsql');
    }
}
