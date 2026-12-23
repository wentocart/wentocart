<?php

namespace Modules\Weblytic\Wtsstripe\Support;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\PluginManifest;

class StripeLog
{
    public static function path(PluginManifest $manifest): string
    {
        return storage_path(
            'app/plugin-logs/'.$manifest->vendor.'/'.$manifest->name.'/error_log.txt'
        );
    }

    public static function ensureFile(PluginManifest $manifest): string
    {
        $path = self::path($manifest);
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        if (! is_file($path)) {
            $handle = fopen($path, 'c');
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return $path;
    }

    public static function append(PluginManifest $manifest, string $message): void
    {
        try {
            $path = self::ensureFile($manifest);
            $line = date('d-m-Y H:i:s').'  ----  '.self::sanitize($message)."\r\n";
            $handle = fopen($path, 'a');
            if (! is_resource($handle)) {
                return;
            }
            try {
                if (flock($handle, LOCK_EX)) {
                    fwrite($handle, $line);
                    flock($handle, LOCK_UN);
                }
            } finally {
                fclose($handle);
            }
        } catch (\Throwable) {
            // Never break payment flow because logging failed.
        }
    }

    public static function error(PluginManifest $manifest, string $operation, string $message, ?Order $order = null, ?string $stripeId = null): void
    {
        $parts = [$operation];
        if ($order) {
            $parts[] = 'order='.$order->number;
        }
        if ($stripeId) {
            $parts[] = 'stripe='.$stripeId;
        }
        $parts[] = $message;
        self::append($manifest, implode(' | ', $parts));
    }

    protected static function sanitize(string $message): string
    {
        $message = preg_replace('/\bsk_(test|live)_[A-Za-z0-9]+\b/', '[redacted_secret]', $message) ?? $message;
        $message = preg_replace('/\bwhsec_[A-Za-z0-9]+\b/', '[redacted_webhook]', $message) ?? $message;
        $message = preg_replace('/\bpi_[A-Za-z0-9]+_secret_[A-Za-z0-9]+\b/', '[redacted_client_secret]', $message) ?? $message;

        return $message;
    }
}
