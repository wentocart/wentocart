<?php

namespace App\Domain\Plugin\Support;

use App\Domain\Plugin\Capabilities;
use App\Domain\Plugin\PluginManifest;
use App\Jobs\ExtensionJob;
use InvalidArgumentException;

/**
 * Background work for extensions (sync a catalog, send a batch, call a slow API). Needs `queue.jobs`.
 *
 *   $ctx->queue()->handle('sync-feed', fn (array $payload) => ...);   // in boot()
 *   $ctx->queue()->dispatch('sync-feed', ['page' => 1], 60);         // anywhere
 *
 * The payload is plain data (scalars and arrays, at most 64 KB). A job that throws is retried twice.
 * With QUEUE_CONNECTION=sync (the installer default) the job runs right after the response is sent and the
 * delay is ignored; with a database queue the shop scheduler works the queue every minute.
 */
class ModuleQueue
{
    public function __construct(protected PluginManifest $manifest) {}

    public function handle(string $key, callable $handler): void
    {
        $this->assertCan();
        ModuleBuses::registerJob($this->manifest, ModuleWebhooks::normalizeKey($key), $handler);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(string $key, array $payload = [], int $delaySeconds = 0): void
    {
        $this->assertCan();
        $key = ModuleWebhooks::normalizeKey($key);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (strlen($encoded) > 65536) {
            throw new InvalidArgumentException('A queued job payload is at most 64 KB.');
        }
        $payload = json_decode($encoded, true) ?: [];
        $storeId = app(\App\Domain\Store\StoreContext::class)->id() ?: null;
        $job = new ExtensionJob($this->manifest->vendor, $this->manifest->name, $key, $payload, $storeId);

        if (config('queue.default') === 'sync') {
            dispatch($job)->afterResponse();

            return;
        }
        $pending = dispatch($job);
        if ($delaySeconds > 0) {
            $pending->delay(now()->addSeconds(min($delaySeconds, 86400 * 7)));
        }
    }

    protected function assertCan(): void
    {
        if (! $this->manifest->can(Capabilities::QUEUE_JOBS)) {
            throw new InvalidArgumentException('This app did not declare queue.jobs.');
        }
    }
}
