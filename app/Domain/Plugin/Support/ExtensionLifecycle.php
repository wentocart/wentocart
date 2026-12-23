<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\PluginManifest;
use App\Domain\Settings\Models\EmailTemplate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Install / upgrade / uninstall callbacks and the email templates an extension ships.
 *
 * Callbacks (optional overrides on BasePlugin):
 * - installed(): right after a fresh install; throwing undoes the install.
 * - upgraded(string $fromVersion): once, on the first request after an update (the request that applied the
 *   update still has the old code loaded). Errors are logged and shown as the app's health.
 * - uninstalling(): before core removes the app's tables, settings and data; errors are logged, uninstall goes on.
 *
 * Email templates: mail/{template}.json in the package, {"name", "subject", "body"} (HTML, {{placeholders}}).
 * They are added as "{app name}.{template}" (for example wtsloyalty.points-earned), the merchant can edit
 * them under Configure → Email, and $ctx->mail()->sendTemplate() creates a missing one on first use in a store.
 */
final class ExtensionLifecycle
{
    public static function installed(PluginManifest $manifest): void
    {
        self::syncMailTemplates($manifest);
        $plugin = self::instance($manifest);
        $plugin?->installed();
    }

    /** Remember the old version; the new code's upgraded() runs on the next boot. */
    public static function scheduleUpgraded(PluginManifest $manifest, string $fromVersion): void
    {
        self::syncMailTemplates($manifest);
        try {
            Cache::forever(self::upgradeKey($manifest->vendor, $manifest->name), $fromVersion);
        } catch (Throwable) {
        }
    }

    /** Called by PluginKernel after the app booted. */
    public static function runPendingUpgrade(BasePlugin $plugin, PluginManifest $manifest): void
    {
        try {
            $from = Cache::pull(self::upgradeKey($manifest->vendor, $manifest->name));
        } catch (Throwable) {
            return;
        }
        if (is_string($from) && $from !== '') {
            $plugin->upgraded($from);
        }
    }

    public static function uninstalling(PluginManifest $manifest): void
    {
        try {
            self::instance($manifest)?->uninstalling();
        } catch (Throwable $e) {
            Log::warning('Extension '.$manifest->id().' uninstalling() failed: '.$e->getMessage());
        }
        try {
            Cache::forget(self::upgradeKey($manifest->vendor, $manifest->name));
            EmailTemplate::withoutGlobalScopes()->where('code', 'like', $manifest->name.'.%')->delete();
        } catch (Throwable) {
        }
    }

    /**
     * Add this app's templates that the current store does not have yet. Existing ones (maybe edited by the
     * merchant) are never overwritten.
     */
    public static function syncMailTemplates(PluginManifest $manifest): void
    {
        foreach (self::shippedTemplates($manifest) as $code => $template) {
            if (! EmailTemplate::query()->where('code', $code)->exists()) {
                EmailTemplate::query()->create([
                    'code' => $code,
                    'name' => $template['name'],
                    'subject' => $template['subject'],
                    'body' => $template['body'],
                    'is_enabled' => true,
                    'recipient' => $template['recipient'],
                    'is_custom' => true,
                ]);
            }
        }
    }

    /** True when $code is one of this app's shipped templates and is now present in the current store. */
    public static function ensureMailTemplate(PluginManifest $manifest, string $code): bool
    {
        if (! array_key_exists($code, self::shippedTemplates($manifest))) {
            return false;
        }
        self::syncMailTemplates($manifest);

        return EmailTemplate::query()->where('code', $code)->exists();
    }

    /**
     * @return array<string, array{name: string, subject: string, body: string, recipient: string}>
     */
    public static function shippedTemplates(PluginManifest $manifest): array
    {
        $dir = rtrim($manifest->path, '/\\').DIRECTORY_SEPARATOR.'mail';
        if (! is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (File::files($dir) as $file) {
            if ($file->getExtension() !== 'json' || $file->getSize() > 262144) {
                continue;
            }
            $slug = strtolower($file->getFilenameWithoutExtension());
            if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $slug)) {
                continue;
            }
            $data = json_decode((string) File::get($file->getPathname()), true);
            if (! is_array($data) || ! is_string($data['subject'] ?? null) || ! is_string($data['body'] ?? null)) {
                continue;
            }
            $code = $manifest->name.'.'.$slug;
            if (strlen($code) > 64) {
                continue;
            }
            $out[$code] = [
                'name' => mb_substr(strip_tags((string) ($data['name'] ?? $manifest->displayName.': '.$slug)), 0, 120),
                'subject' => mb_substr(strip_tags($data['subject']), 0, 200),
                'body' => \App\Domain\Security\HtmlSanitizer::clean($data['body']),
                'recipient' => in_array($data['recipient'] ?? 'customer', ['customer', 'admin'], true) ? (string) ($data['recipient'] ?? 'customer') : 'customer',
            ];
        }

        return $out;
    }

    private static function instance(PluginManifest $manifest): ?BasePlugin
    {
        $class = $manifest->className();
        if (! class_exists($class)) {
            return null;
        }
        $plugin = new $class(new PluginContext($manifest));

        return $plugin instanceof BasePlugin ? $plugin : null;
    }

    private static function upgradeKey(string $vendor, string $name): string
    {
        return 'wento.ext_upgraded_from.'.strtolower($vendor).'.'.strtolower($name);
    }
}
