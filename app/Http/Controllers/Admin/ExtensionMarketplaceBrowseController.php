<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Plugin\LocalExtensionCatalog;
use App\Domain\Plugin\MarketplaceCatalogClient;
use App\Domain\Plugin\MarketplaceUpdateChannel;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Plugin\PluginInstaller;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\PluginRegistry;
use App\Domain\Theme\ThemeRegistry;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Extensions → Browse marketplace.
 *
 * Lists the public marketplace catalog inside the admin and marks what this shop
 * already has. Installing always goes through PluginInstaller (zip upload rules,
 * super-admin gate for PHP code); nothing here relaxes those checks.
 */
class ExtensionMarketplaceBrowseController extends Controller
{
    public function __construct(
        protected MarketplaceCatalogClient $catalog,
        protected MarketplaceUpdateChannel $channel,
        protected PluginInstaller $installer,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'category' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $website = $this->catalog->baseUrl();
        if (! $this->catalog->enabled()) {
            return response()->json([
                'enabled' => false,
                'ok' => false,
                'items' => [],
                'categories' => [],
                'page' => 1,
                'per_page' => MarketplaceCatalogClient::PER_PAGE,
                'total' => 0,
                'last_page' => 1,
                'website' => $website,
                'one_click' => false,
            ]);
        }

        $result = $this->catalog->browse(
            (string) ($data['q'] ?? ''),
            isset($data['category']) ? (int) $data['category'] : null,
            (int) ($data['page'] ?? 1),
        );

        $oneClick = $this->oneClickAvailable($request);
        $remote = $oneClick ? $this->channel->remoteCatalog() : [];
        $remoteByProduct = [];
        foreach ($remote as $row) {
            if (! empty($row['product_id'])) {
                $remoteByProduct[(int) $row['product_id']] = $row;
            }
        }
        $remoteIds = array_column($remote, 'id');
        $remoteById = array_column($remote, null, 'id');
        $installed = $this->installedIds();
        $versions = $this->installedVersions();
        $disk = $this->onDisk();
        $onDisk = array_keys(array_filter($disk, fn (array $row) => $row['problem'] === null));
        $themes = $this->themesOnDisk();

        $result['items'] = array_map(function (array $item) use ($installed, $disk, $onDisk, $themes, $remoteIds, $remoteById, $remoteByProduct, $versions) {
            if (($item['kind'] ?? 'extension') === 'theme') {
                return $item + $this->themeState($item, $themes);
            }

            // The marketplace product this card is (by product id first, then SKU).
            $entry = $remoteByProduct[(int) ($item['id'] ?? 0)] ?? null;
            if ($entry === null) {
                $matched = $this->match($item['sku'], $remoteIds);
                $entry = $matched !== null ? ($remoteById[$matched] ?? null) : null;
            }

            $installedId = $entry !== null && in_array($entry['id'], $installed, true) ? $entry['id'] : $this->match($item['sku'], $installed);
            // A folder copied into extensions/ by hand: by the product id its app.json declares, then by folder name.
            $folder = $installedId === null ? $this->folderFor($item, $disk) : null;
            $localId = $folder !== null && in_array($folder, $onDisk, true) ? $folder : null;
            $localProblem = $folder !== null && $localId === null ? $disk[$folder]['problem'] : null;
            $remoteId = $installedId === null && $localId === null && $entry !== null && ! empty($entry['free']) ? $entry['id'] : null;

            $updateVersion = null;
            if ($installedId !== null && $entry !== null && $entry['id'] === $installedId && ! empty($entry['free'])
                && isset($versions[$installedId]) && version_compare($entry['version'], $versions[$installedId], '>')) {
                $updateVersion = $entry['version'];
            }

            return $item + [
                'installed' => $installedId !== null,
                'installed_id' => $installedId,
                'installed_version' => $installedId !== null ? ($versions[$installedId] ?? null) : null,
                'local_id' => $localId,
                'local_problem' => $localProblem,
                'local_path' => $folder !== null ? 'extensions/'.$folder : null,
                'manage_url' => $installedId !== null ? '/admin/extensions/'.$installedId : null,
                'remote_id' => $remoteId,
                'remote_version' => $entry['version'] ?? null,
                'update_version' => $updateVersion,
            ];
        }, $result['items']);

        return response()->json($result + [
            'enabled' => true,
            // Only promise one-click when the marketplace actually offers it.
            'one_click' => $oneClick && $remote !== [],
        ]);
    }

    /**
     * One-click install from the marketplace download API (only when that API is connected).
     * Super admins only; the zip then takes the same path as a manual upload.
     */
    public function install(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vendor' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,63}$/'],
            'name' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,63}$/'],
        ]);

        $actor = $request->user('admin');
        if (! $actor instanceof Admin || ! $actor->isSuperAdmin()) {
            abort(403, 'Only a super admin can install extensions straight from the marketplace. Download the zip and use Install Extension instead.');
        }

        $file = null;
        try {
            if (! $this->channel->connected()) {
                throw ValidationException::withMessages([
                    'app' => 'One-click install is not available. Download the zip from the marketplace and use Install Extension.',
                ]);
            }
            $file = $this->channel->downloadZip($data['vendor'], $data['name']);
            $result = $this->installer->receiveUpload($file);
            PluginKernel::reset();
            $manifest = $result['manifest'];

            $message = match ($result['action']) {
                'staged' => $manifest->displayName.' v'.$result['pending_version'].' is ready. Click Upgrade on the extension to apply it. Settings will be kept.',
                'noop' => $manifest->displayName.' is already installed (v'.$manifest->version.'). Nothing to change.',
                default => $manifest->displayName.' is installed and enabled.',
            };

            return back()->with(['success' => $message, 'toast' => true]);
        } catch (ValidationException $e) {
            return back()->with([
                'error' => collect($e->errors())->flatten()->first() ?: 'Failed to install extension.',
                'toast' => true,
            ]);
        } catch (\Throwable $e) {
            return back()->with([
                'error' => 'Installation failed: '.$e->getMessage(),
                'toast' => true,
            ]);
        } finally {
            if ($file !== null && is_file($file->getPathname())) {
                @unlink($file->getPathname());
            }
        }
    }

    protected function oneClickAvailable(Request $request): bool
    {
        $actor = $request->user('admin');

        return $actor instanceof Admin
            && $actor->isSuperAdmin()
            && $this->channel->connected();
    }

    /**
     * @return array<string, string> vendor/name => installed version
     */
    protected function installedVersions(): array
    {
        return InstalledPlugin::query()->get(['vendor', 'name', 'version'])
            ->mapWithKeys(fn (InstalledPlugin $row) => [strtolower($row->vendor.'/'.$row->name) => (string) $row->version])
            ->all();
    }

    /**
     * @return list<string>
     */
    protected function installedIds(): array
    {
        return InstalledPlugin::query()->get(['vendor', 'name'])
            ->map(fn (InstalledPlugin $row) => strtolower($row->vendor.'/'.$row->name))
            ->values()->all();
    }

    /**
     * Extension folders in extensions/{vendor}/{name} that are not installed yet, including ones
     * the merchant uploaded by hand that cannot be installed (and why).
     *
     * @return array<string, array{problem: ?string, product_id: ?int}> vendor/name => state
     */
    protected function onDisk(): array
    {
        $out = [];
        try {
            foreach (app(LocalExtensionCatalog::class)->available() as $row) {
                $out[strtolower((string) $row['id'])] = [
                    'problem' => ($row['installable'] ?? false) === true ? null : ((string) ($row['blocked'] ?? '') ?: 'This extension needs marketplace certification before it can be installed.'),
                    'product_id' => null,
                ];
            }

            $registry = app(PluginRegistry::class);
            $installed = $this->installedIds();
            $root = $registry->root();
            foreach (is_dir($root) ? File::directories($root) : [] as $vendorDir) {
                foreach (File::directories($vendorDir) as $appDir) {
                    $id = strtolower(basename($vendorDir).'/'.basename($appDir));
                    if (in_array($id, $installed, true) || ! preg_match('#^[a-z0-9][a-z0-9-]{0,63}/[a-z0-9][a-z0-9-]{0,63}$#', $id)) {
                        continue;
                    }
                    $raw = is_file($appDir.DIRECTORY_SEPARATOR.'app.json')
                        ? json_decode((string) file_get_contents($appDir.DIRECTORY_SEPARATOR.'app.json'), true)
                        : null;
                    $productId = is_array($raw) && is_int($raw['marketplace_id'] ?? null) && $raw['marketplace_id'] > 0 ? $raw['marketplace_id'] : null;
                    if (isset($out[$id])) {
                        $out[$id]['product_id'] = $productId;

                        continue;
                    }
                    $out[$id] = ['problem' => $this->folderProblem($registry, $appDir, $id, $raw), 'product_id' => $productId];
                }
            }
        } catch (\Throwable) {
            // Browsing must never fail because of one odd folder.
        }

        return $out;
    }

    /** Why a folder in extensions/ was not picked up as an installable extension. */
    protected function folderProblem(PluginRegistry $registry, string $appDir, string $id, mixed $raw): string
    {
        if (! is_file($appDir.DIRECTORY_SEPARATOR.'app.json')) {
            return 'The folder has no app.json. Upload the whole extension folder, with app.json at its top.';
        }
        if (! is_array($raw)) {
            return 'app.json is not valid JSON.';
        }
        try {
            $manifest = $registry->read($appDir, false);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        if ($manifest->id() !== $id) {
            return 'app.json is for '.$manifest->id().', so the folder must be extensions/'.$manifest->id().'.';
        }

        return 'This extension cannot be installed on this shop.';
    }

    /**
     * The extensions/ folder for a marketplace card, if any.
     *
     * @param  array<string, array{problem: ?string, product_id: ?int}>  $disk
     */
    protected function folderFor(array $item, array $disk): ?string
    {
        $productId = (int) ($item['id'] ?? 0);
        if ($productId > 0) {
            foreach ($disk as $id => $row) {
                if ($row['product_id'] === $productId) {
                    return $id;
                }
            }
        }

        return $this->match((string) ($item['sku'] ?? ''), array_keys($disk));
    }

    /**
     * Theme folders in themes/ or storage/app/themes, with what stops each from being used.
     *
     * @return array<string, list<string>> code => problems (empty when the theme can be enabled)
     */
    protected function themesOnDisk(): array
    {
        $out = [];
        try {
            $registry = app(ThemeRegistry::class);
            foreach ([$registry->bundledRoot(), $registry->installedRoot()] as $root) {
                foreach (is_dir($root) ? File::directories($root) : [] as $dir) {
                    $code = strtolower(basename($dir));
                    if (! isset($out[$code]) && is_file($dir.DIRECTORY_SEPARATOR.'theme.json')) {
                        $out[$code] = $registry->healthCheck($code);
                    }
                }
            }
        } catch (\Throwable) {
            // Same as extensions: a broken theme folder must not break browsing.
        }

        return $out;
    }

    /**
     * A theme card: themes on disk already appear under Design → Themes, so they count as installed.
     *
     * @param  array<string, list<string>>  $themes
     * @return array<string, mixed>
     */
    protected function themeState(array $item, array $themes): array
    {
        $sku = strtolower((string) ($item['sku'] ?? ''));
        $code = null;
        // Marketplace theme SKUs look like "wtmatelier" for the theme folder "atelier".
        foreach ([$sku, preg_replace('/(^wentocart-|^theme-|^wtm|-theme$)/', '', $sku)] as $candidate) {
            if ($candidate !== '' && isset($themes[$candidate])) {
                $code = $candidate;
                break;
            }
        }
        $problems = $code !== null ? $themes[$code] : [];

        return [
            'installed' => $code !== null && $problems === [],
            'installed_id' => null,
            'installed_version' => null,
            'local_id' => null,
            'local_problem' => $problems[0] ?? null,
            'local_path' => $code !== null ? 'themes/'.$code : null,
            'manage_url' => $code !== null && $problems === [] ? '/admin/themes' : null,
            'remote_id' => null,
            'remote_version' => null,
            'update_version' => null,
        ];
    }

    /**
     * Marketplace SKUs are the extension's folder name ("wtsstripe"), sometimes with the vendor
     * ("weblytic-wtsstripe" or "weblytic/wtsstripe").
     *
     * @param  list<string>  $ids  vendor/name
     */
    protected function match(string $sku, array $ids): ?string
    {
        foreach ($ids as $id) {
            [$vendor, $name] = array_pad(explode('/', $id, 2), 2, '');
            if ($sku === $name || $sku === $id || $sku === $vendor.'-'.$name) {
                return $id;
            }
        }

        return null;
    }
}
