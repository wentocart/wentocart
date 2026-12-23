<?php

namespace App\Domain\Plugin;

use App\Domain\Payment\Models\PaymentMethod;
use App\Domain\Plugin\Models\InstalledPlugin;
use App\Domain\Store\Models\PluginStore;
use App\Domain\Plugin\Support\ExtensionRuntime;
use App\Domain\Store\StoreContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stripe and PayPal ship inside the release and are installed + enabled on every new shop,
 * so a merchant can take card and PayPal payments right after install. Neither shows at
 * checkout until its keys are saved (the extensions only sync an enabled payment method
 * once credentials exist).
 */
final class BundledPaymentExtensions
{
    /** @var array<string, array{label: string, driver: string, blurb: string}> */
    public const EXTENSIONS = [
        'weblytic/wtsstripe' => [
            'label' => 'Stripe',
            'driver' => 'stripe',
            'blurb' => 'Cards, Apple Pay, Google Pay, Link, subscriptions and refunds.',
        ],
        'weblytic/wtspaypal' => [
            'label' => 'PayPal',
            'driver' => 'paypal',
            'blurb' => 'PayPal, Pay Later, Venmo, cards, subscriptions and refunds.',
        ],
    ];

    public function __construct(
        protected PluginRegistry $registry,
        protected PluginInstaller $installer,
    ) {}

    /**
     * Install and enable each bundled payment extension that is on disk and not installed yet. Installed ones are
     * refreshed from the shipped copy but keep their on/off state.
     *
     * @return list<string> ids installed now
     */
    public function installAll(?callable $say = null): array
    {
        $done = [];
        foreach (array_keys(self::EXTENSIONS) as $id) {
            [$vendor, $name] = explode('/', $id, 2);
            try {
                if ($this->registry->find($vendor, $name) === null) {
                    continue;
                }
                $row = InstalledPlugin::query()->where('vendor', $vendor)->where('name', $name)->first();
                $firstInstall = ! $row;
                if ($firstInstall) {
                    $this->installer->installFromSource($vendor, $name);
                    $row = InstalledPlugin::query()->where('vendor', $vendor)->where('name', $name)->first();
                } elseif ($this->installer->refreshShippedFromSource($vendor, $name)) {
                    // Platform upgrade brought a newer copy: new version, permissions and hooks are live now.
                    $row = $row->fresh();
                    $say && $say('  '.self::EXTENSIONS[$id]['label'].' updated to '.$row->version.'.');
                }
                if (! $firstInstall) {
                    // Already installed: keep whatever the merchant chose. A disabled gateway stays off across upgrades.
                    if ($row) {
                        $done[] = $id;
                    }

                    continue;
                }
                if ($row && ! $row->is_enabled) {
                    $row->update(['is_enabled' => true]);
                    ExtensionRuntime::syncMethods($row, true);
                }
                if ($row) {
                    $storeId = app(StoreContext::class)->id();
                    if ($storeId) {
                        PluginStore::query()->updateOrCreate(
                            ['store_id' => $storeId, 'plugin' => $row->idKey()],
                            ['is_enabled' => true]
                        );
                    }
                    $done[] = $id;
                    $say && $say('  '.self::EXTENSIONS[$id]['label'].' ready (add your keys in the admin to switch it on).');
                }
            } catch (Throwable $e) {
                Log::warning('Bundled payment extension '.$id.' could not be installed: '.$e->getMessage());
                $say && $say('  WARNING: '.$id.' could not be installed: '.$e->getMessage());
            }
        }
        PluginKernel::reset();

        return $done;
    }

    /**
     * Keys typed in the installer's optional "Take payments right away" box. Only well-formed keys are
     * saved; the mode (sandbox/live) follows the key. Never throws: a bad key just leaves that provider
     * to be set up in the admin.
     *
     * @param  array{stripe_publishable_key?: string, stripe_secret_key?: string, paypal_client_id?: string, paypal_secret?: string, paypal_mode?: string}  $keys
     * @return list<string> labels of the providers switched on
     */
    public function applyInstallerKeys(array $keys, ?callable $say = null): array
    {
        $on = [];
        $pk = trim((string) ($keys['stripe_publishable_key'] ?? ''));
        $sk = trim((string) ($keys['stripe_secret_key'] ?? ''));
        if ($pk !== '' && $sk !== '') {
            $live = str_starts_with($pk, 'pk_live_') && (str_starts_with($sk, 'sk_live_') || str_starts_with($sk, 'rk_live_'));
            $test = str_starts_with($pk, 'pk_test_') && (str_starts_with($sk, 'sk_test_') || str_starts_with($sk, 'rk_test_'));
            if ($live || $test) {
                $prefix = $live ? 'live_' : 'test_';
                if ($this->saveSettings('weblytic', 'wtsstripe', [
                    'stripe_mode' => $live ? 'production' : 'sandbox',
                    $prefix.'publishable_key' => $pk,
                    $prefix.'secret_key' => $sk,
                    'method_enabled' => true,
                ])) {
                    $on[] = 'Stripe';
                }
            } else {
                $say && $say('  Stripe keys skipped: use a matching pk_test_/sk_test_ or pk_live_/sk_live_ pair.');
            }
        }

        $clientId = trim((string) ($keys['paypal_client_id'] ?? ''));
        $secret = trim((string) ($keys['paypal_secret'] ?? ''));
        if ($clientId !== '' && $secret !== '') {
            $live = ($keys['paypal_mode'] ?? 'sandbox') === 'production';
            $prefix = $live ? 'live_' : 'test_';
            if (preg_match('/^[A-Za-z0-9_-]{20,200}$/', $clientId) && preg_match('/^[A-Za-z0-9_-]{20,200}$/', $secret)) {
                if ($this->saveSettings('weblytic', 'wtspaypal', [
                    'paypal_mode' => $live ? 'production' : 'sandbox',
                    $prefix.'client_id' => $clientId,
                    $prefix.'secret' => $secret,
                    'method_enabled' => true,
                ])) {
                    $on[] = 'PayPal';
                }
            } else {
                $say && $say('  PayPal keys skipped: they do not look like a PayPal Client ID and Secret.');
            }
        }

        if ($on !== []) {
            PluginKernel::reset();
            $say && $say('  Taking payments with '.implode(' and ', $on).'.');
        }

        return $on;
    }

    /** @param  array<string, mixed>  $values */
    private function saveSettings(string $vendor, string $name, array $values): bool
    {
        try {
            $manifest = $this->registry->find($vendor, $name);
            $row = InstalledPlugin::query()->where('vendor', $vendor)->where('name', $name)->first();
            if (! $manifest || ! $row) {
                return false;
            }
            (new \App\Domain\Plugin\Support\PluginSettings($manifest))->fill($values);
            ExtensionRuntime::syncMethods($row->fresh(), true);

            return true;
        } catch (Throwable $e) {
            Log::warning('Installer could not save keys for '.$vendor.'/'.$name.': '.$e->getMessage());

            return false;
        }
    }

    /**
     * Setup state for the admin "Get paid" prompt.
     *
     * @return list<array{id: string, label: string, blurb: string, installed: bool, ready: bool, settings_url: string}>
     */
    public function setupStatus(): array
    {
        $out = [];
        foreach (self::EXTENSIONS as $id => $meta) {
            [$vendor, $name] = explode('/', $id, 2);
            $installed = InstalledPlugin::query()
                ->where('vendor', $vendor)->where('name', $name)->where('is_enabled', true)->exists();
            $onDisk = $installed || $this->registry->find($vendor, $name) !== null;
            if (! $onDisk) {
                continue;
            }
            $ready = PaymentMethod::query()->where('driver', $meta['driver'])->where('is_enabled', true)->exists();
            $out[] = [
                'id' => $id,
                'label' => $meta['label'],
                'blurb' => $meta['blurb'],
                'installed' => $installed,
                'ready' => $ready,
                'settings_url' => '/admin/extensions/'.$vendor.'/'.$name,
            ];
        }

        return $out;
    }
}
