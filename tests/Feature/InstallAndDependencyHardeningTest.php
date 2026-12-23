<?php

namespace Tests\Feature;

use App\Domain\Installer\ExposedFilesCheck;
use App\Domain\Installer\InstallerService;
use App\Domain\Security\AdminPath;
use App\Models\Admin;
use Composer\InstalledVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class InstallAndDependencyHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('setup/lib.php');
        File::delete(storage_path('app/security/exposed-files-check.json'));
    }

    protected function tearDown(): void
    {
        File::delete(storage_path('app/security/exposed-files-check.json'));
        parent::tearDown();
    }

    // 1. Dependencies: composer audit findings are patched in the lock file and vendor/.
    #[DataProvider('patchedPackages')]
    public function test_dependencies_are_at_patched_versions(string $package, string $minimum): void
    {
        $version = ltrim((string) InstalledVersions::getVersion($package), 'v');
        $this->assertTrue(version_compare($version, $minimum, '>='), "{$package} {$version} < {$minimum}");

        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);
        $all = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);
        $locked = collect($all)->firstWhere('name', $package)['version'] ?? '0';
        $this->assertTrue(version_compare(ltrim($locked, 'v'), $minimum, '>='), "composer.lock pins {$package} {$locked}");
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function patchedPackages(): array
    {
        return [
            'psr-http-message-bridge' => ['symfony/psr-http-message-bridge', '7.4.27'],
            'filesystem' => ['symfony/filesystem', '7.4.23'],
            'octane' => ['laravel/octane', '2.27.0'],
            'diactoros' => ['laminas/laminas-diactoros', '3.10.1'],
            'html5' => ['masterminds/html5', '2.11.1'],
            'predis' => ['predis/predis', '3.8.1'],
            'pint' => ['laravel/pint', '1.32.2'],
        ];
    }

    /**
     * Fake a server whose web root is the project folder and that ignores .htaccess.
     */
    private function fakeLeakyServer(): void
    {
        Http::fake(function (Request $request) {
            $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
            if ($path === '.env') {
                return Http::response("APP_NAME=Shop\nAPP_KEY=base64:secret\nDB_PASSWORD=hunter2\n", 200);
            }
            $file = base_path($path);
            if (str_starts_with($path, 'storage/') && is_file($file)) {
                return Http::response((string) file_get_contents($file), 200);
            }

            return Http::response('Not found', 404);
        });
    }

    // 2. Installer self-test for exposed secrets.
    public function test_exposed_files_check_reports_env_log_and_draft_when_served(): void
    {
        $this->fakeLeakyServer();

        $report = app(ExposedFilesCheck::class)->run('http://shop.test/');

        $this->assertTrue($report['exposed']);
        $this->assertSame(['env', 'log', 'draft'], array_column($report['results'], 'key'));
        foreach ($report['results'] as $row) {
            $this->assertTrue($row['exposed'], $row['key']);
            $this->assertSame(200, $row['status']);
        }
        Http::assertSent(fn (Request $r) => $r->url() === 'http://shop.test/.env');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://shop.test/storage/logs/') && str_ends_with($r->url(), '.log'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://shop.test/storage/framework/'));

        // Probe files are removed and the stored report never keeps the response body.
        $this->assertSame([], glob(storage_path('logs/wento-exposure-probe-*')) ?: []);
        $this->assertSame([], glob(storage_path('framework/wento-exposure-probe-*')) ?: []);
        $stored = (string) file_get_contents(ExposedFilesCheck::resultPath());
        $this->assertStringNotContainsString('hunter2', $stored);
        $this->assertStringNotContainsString('base64:secret', $stored);
        $this->assertSame(['.env (database password, APP_KEY)', 'storage/logs/*.log (error logs)', 'storage/framework/install-draft.json (installer answers)'], ExposedFilesCheck::exposedLabels(ExposedFilesCheck::lastResult()));
    }

    public function test_exposed_files_check_passes_when_server_denies_or_serves_the_storefront(): void
    {
        Http::fake(function (Request $request) {
            // A storefront catch-all answering 200 with HTML is not a leak.
            return str_ends_with($request->url(), '.env')
                ? Http::response('<html>Page not found</html>', 200)
                : Http::response('Forbidden', 403);
        });

        $report = app(ExposedFilesCheck::class)->run('http://shop.test');

        $this->assertFalse($report['exposed']);
        $this->assertSame([], ExposedFilesCheck::exposedLabels($report));
    }

    public function test_exposed_files_check_never_follows_redirects_off_host(): void
    {
        Http::fake([
            'http://shop.test/*' => Http::response('', 302, ['Location' => 'http://evil.test/collect']),
            'http://evil.test/*' => Http::response("APP_KEY=x\n", 200),
        ]);

        $report = app(ExposedFilesCheck::class)->run('http://shop.test');

        $this->assertFalse($report['exposed']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.test'));
    }

    public function test_exposed_files_check_follows_same_host_https_redirect(): void
    {
        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'http://')) {
                return Http::response('', 301, ['Location' => 'https://shop.test'.parse_url($request->url(), PHP_URL_PATH)]);
            }

            return str_ends_with($request->url(), '/.env')
                ? Http::response("APP_KEY=base64:x\n", 200)
                : Http::response('', 404);
        });

        $report = app(ExposedFilesCheck::class)->run('http://shop.test');

        $this->assertSame(['.env (database password, APP_KEY)'], ExposedFilesCheck::exposedLabels($report));
    }

    public function test_exposed_files_check_never_throws_when_the_shop_cannot_be_reached(): void
    {
        Http::fake(fn () => throw new ConnectionException('Operation timed out after 3001 milliseconds'));
        $lines = [];

        $report = app(InstallerService::class)->checkExposedFiles('http://shop.test', function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertIsArray($report);
        $this->assertFalse($report['exposed']);
        $this->assertStringContainsString('timed out', (string) $report['results'][0]['error']);
        $this->assertSame([], $lines);
    }

    public function test_installer_check_warns_with_the_fix_and_install_runs_it(): void
    {
        $this->fakeLeakyServer();
        $lines = [];

        app(InstallerService::class)->checkExposedFiles('http://shop.test', function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $log = implode("\n", $lines);
        $this->assertStringContainsString('WARNING: these private files can be downloaded', $log);
        $this->assertStringContainsString('docs/deploy/nginx-wentocart.conf', $log);
        $this->assertStringContainsString('docs/INSTALL.md', $log);

        // install() runs the check (and drops the saved passwords) after the shop is marked installed.
        $body = $this->methodSource(InstallerService::class, 'install');
        $lock = strpos($body, "writeEnvPairs(['WENTO_INSTALLED' => 'true'])");
        $this->assertNotFalse($lock);
        $this->assertGreaterThan($lock, strpos($body, '$this->checkExposedFiles('));
        $this->assertGreaterThan($lock, strpos($body, '$this->forgetInstallSecrets()'));
    }

    public function test_installed_page_shows_exposed_files_warning_right_after_install(): void
    {
        $this->fakeLeakyServer();
        app(ExposedFilesCheck::class)->run('http://shop.test');
        $lock = (string) config('wento.lock_path');
        $hadLock = is_file($lock);
        File::ensureDirectoryExists(dirname($lock));
        if (! $hadLock) {
            File::put($lock, now()->toIso8601String());
        }
        touch($lock);

        try {
            $this->get('/installed')
                ->assertOk()
                ->assertSee('Security warning: private files can be downloaded')
                ->assertSee('.env (database password, APP_KEY)')
                ->assertSee('docs/deploy/nginx-wentocart.conf');

            // Days later the public page no longer advertises the leak.
            touch($lock, time() - 7200);
            $this->get('/installed')->assertOk()->assertDontSee('Security warning');
        } finally {
            if (! $hadLock) {
                File::delete($lock);
            }
        }
    }

    public function test_admin_technical_health_page_runs_the_exposed_files_check(): void
    {
        $this->fakeLeakyServer();
        $this->actingAs($this->superAdmin(), 'admin');

        $this->post('/admin/health/exposed-files-check')
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertTrue(ExposedFilesCheck::lastResult()['exposed']);

        $this->get('/admin/health/technical')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Health/Technical')
                ->where('exposedFiles.exposed.0', '.env (database password, APP_KEY)'));
    }

    // 3a. The admin address is not disclosed to unauthenticated callers.
    public function test_installed_page_hides_a_custom_admin_path_from_guests(): void
    {
        // Write to a scratch file so the real config/admin-path.php is never touched.
        $file = storage_path('framework/testing/admin-path-'.uniqid().'.php');
        config(['wento.admin_path_file' => $file]);
        AdminPath::write('desk-9f3k');

        try {
            $this->get('/installed')
                ->assertOk()
                ->assertDontSee('desk-9f3k')
                ->assertSee('config/admin-path.php');

            $this->actingAs($this->superAdmin(), 'admin');
            $this->get('/installed')->assertOk()->assertSee('http://localhost/desk-9f3k/login', false);
        } finally {
            AdminPath::write('admin');
            File::delete($file);
        }
    }

    public function test_install_status_never_returns_the_admin_url(): void
    {
        $status = [
            'running' => false, 'phase' => 'finish', 'percent' => 100, 'ok' => true, 'error' => null,
            'log' => "Installation completed.\n", 'shop_url' => 'http://shop.test/',
            'admin_url' => 'http://shop.test/desk-9f3k/login', 'redirect' => 'http://shop.test/installed',
        ];

        // The real endpoint, unauthenticated.
        $path = setup_install_status_path();
        $backup = is_file($path) ? file_get_contents($path) : null;
        file_put_contents($path, json_encode($status));
        try {
            $out = $this->runSetupApi('install-status');
            $json = json_decode($out, true);
            $this->assertIsArray($json, $out);
            $this->assertTrue($json['status']['ok']);
            $this->assertStringNotContainsString('desk-9f3k', $out);
            $this->assertArrayNotHasKey('admin_url', $json['status']);
        } finally {
            $backup === null ? @unlink($path) : file_put_contents($path, $backup);
        }

        $public = setup_public_install_status($status);
        $this->assertArrayNotHasKey('admin_url', $public);
        $this->assertSame('http://shop.test/installed', $public['redirect']);

        $worker = (string) file_get_contents(base_path('setup/install-worker.php'));
        $this->assertStringNotContainsString("'admin_url'", $worker);
    }

    // 3b. Install secrets do not stay on disk.
    public function test_successful_install_deletes_the_draft_and_job_with_passwords(): void
    {
        $draft = storage_path('framework/install-draft.json');
        $job = storage_path('framework/install-job.json');
        File::put($draft, json_encode(['store_name' => 'S', 'db_password' => 'dbpw', 'admin_password' => 'adminpw']));
        File::put($job, json_encode(['db_password' => 'dbpw', 'admin_password' => 'adminpw']));

        try {
            app(InstallerService::class)->forgetInstallSecrets();

            $this->assertFileDoesNotExist($draft);
            $this->assertFileDoesNotExist($job);
        } finally {
            File::delete([$draft, $job]);
        }

        // The browser worker drops the job (and its passwords) as soon as it has read it.
        $worker = (string) file_get_contents(base_path('setup/install-worker.php'));
        $read = strpos($worker, 'json_decode((string) file_get_contents($jobPath), true);');
        $this->assertNotFalse($read);
        $unlink = strpos($worker, '@unlink($jobPath);', $read);
        $this->assertNotFalse($unlink);
        $this->assertLessThan(strpos($worker, '$wantDemo = '), $unlink, 'job file must be removed before the install runs');
    }

    public function test_abandoned_draft_loses_its_passwords_after_the_ttl(): void
    {
        $path = storage_path('framework/test-abandoned-draft.json');
        $draft = ['store_name' => 'S', 'db_password' => 'dbpw', 'admin_password' => 'adminpw'];
        File::put($path, json_encode($draft));

        try {
            touch($path, time() - 60);
            $this->assertSame($draft, setup_expire_draft_secrets($path, $draft));

            touch($path, time() - SETUP_DRAFT_SECRET_TTL - 60);
            $this->assertSame(['store_name' => 'S'], setup_expire_draft_secrets($path, $draft));
            $this->assertSame(['store_name' => 'S'], json_decode((string) file_get_contents($path), true));
        } finally {
            File::delete($path);
        }
    }

    private function superAdmin(): Admin
    {
        $this->seed();

        return Admin::query()->firstOrFail();
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new ReflectionMethod($class, $method);
        $lines = file((string) $ref->getFileName());

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    private function runSetupApi(string $action): string
    {
        $code = '$_GET[\'action\']='.var_export($action, true).';$_SERVER[\'REQUEST_METHOD\']=\'GET\';$_SERVER[\'HTTP_HOST\']=\'localhost\';require '.var_export(base_path('setup/api.php'), true).';';

        return (string) shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' 2>&1');
    }
}
