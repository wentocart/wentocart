<?php

namespace App\Jobs;

use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\Support\ExtensionRuntime;
use App\Domain\Plugin\Support\ModuleBuses;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs one extension job registered with $ctx->queue()->handle(). Skipped (not failed) when the app was
 * disabled or uninstalled after the job was queued.
 */
class ExtensionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $vendor,
        public string $name,
        public string $key,
        public array $payload = [],
        public ?int $storeId = null,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(PluginKernel $kernel): void
    {
        if ($this->storeId) {
            $store = \App\Domain\Store\Models\Store::query()->find($this->storeId);
            if ($store) {
                app(\App\Domain\Store\StoreContext::class)->bind($store, false);
            }
        }
        $kernel->boot();
        if (! ExtensionRuntime::isActive($this->vendor.'/'.$this->name)) {
            return;
        }
        $handler = ModuleBuses::findJob($this->vendor, $this->name, $this->key);
        if ($handler === null) {
            \Illuminate\Support\Facades\Log::warning("Extension job {$this->vendor}/{$this->name}:{$this->key} has no handler.");

            return;
        }
        $handler($this->payload);
    }
}
