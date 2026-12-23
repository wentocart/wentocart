<?php

namespace Modules\Weblytic\Wtspaypal\Support;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\PluginManifest;

class PaypalLog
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

    public static function error(
        PluginManifest $manifest,
        string $operation,
        string $message,
        ?Order $order = null,
        ?string $reference = null,
    ): void {
        $parts = [$operation];
        if ($order) {
            $parts[] = 'order='.$order->number;
        }
        if ($reference) {
            $parts[] = 'ref='.$reference;
        }
        $parts[] = $message;
        self::append($manifest, implode(' | ', $parts));
    }

    public static function sanitize(string $message): string
    {
        foreach ([
            'access_token',
            'accessToken',
            'client_secret',
            'clientSecret',
            'test_secret',
            'live_secret',
            'secret',
        ] as $key) {
            $message = preg_replace(
                '/("?'.$key.'"?\s*[:=]\s*)("?)([^"\s,&}]+)\2/i',
                '$1$2[redacted]$2',
                $message
            ) ?? $message;
        }

        $message = preg_replace(
            '/\bAuthorization\s*:\s*Bearer\s+[A-Za-z0-9._\-]+\b/i',
            'Authorization: Bearer [redacted]',
            $message
        ) ?? $message;
        $message = preg_replace('/\bBearer\s+[A-Za-z0-9._\-]+\b/i', 'Bearer [redacted]', $message) ?? $message;
        // Basic auth user:pass blobs sometimes appear in debug dumps.
        $message = preg_replace(
            '/\bBasic\s+[A-Za-z0-9+\/=]{12,}\b/i',
            'Basic [redacted]',
            $message
        ) ?? $message;

        return $message;
    }
}
