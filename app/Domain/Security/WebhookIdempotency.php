<?php

namespace App\Domain\Security;

use App\Domain\Security\Models\InboundWebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class WebhookIdempotency
{
    /** A claim older than this is treated as abandoned (the process died). */
    protected const STALE_CLAIM_MINUTES = 10;

    /**
     * Process an inbound webhook with idempotency and replay protection.
     *
     * @param  callable(): array<string, mixed>  $handler
     * @return array{response: array<string, mixed>, status: int}
     */
    public static function run(string $driver, string $rawBody, array $headers, callable $handler): array
    {
        if (! Schema::hasTable('inbound_webhook_events')) {
            $result = $handler();
            return [
                'response' => $result,
                'status' => ($result['ok'] ?? false) ? 200 : 400,
            ];
        }

        $payloadHash = hash('sha256', $rawBody);
        $eventId = self::extractEventId($driver, $rawBody);

        self::ensureUniqueKeys();

        // Fast-path replay check. The authoritative guard is the unique key
        // claimed on insert below, so concurrent deliveries cannot both run.
        /** @var InboundWebhookEvent|null $existing */
        $existing = self::findExisting($driver, $eventId, $payloadHash);

        if ($existing) {
            $replay = self::replayResponse($existing);
            if ($replay !== null) {
                return $replay;
            }
            // A previous attempt failed: drop the marker so a genuine retry can claim it.
            $existing->delete();
        }

        try {
            $event = InboundWebhookEvent::create([
                'driver' => $driver,
                'event_id' => $eventId,
                'payload_hash' => $payloadHash,
                'status' => 'processing',
                'http_status' => 200,
            ]);
        } catch (QueryException $e) {
            if (! self::isDuplicateKey($e)) {
                throw $e;
            }
            // Lost the race: the winner owns this event — report its state.
            $winner = self::findExisting($driver, $eventId, $payloadHash);
            if ($winner) {
                $replay = self::replayResponse($winner);
                if ($replay !== null) {
                    return $replay;
                }
            }

            return self::processingResponse();
        }

        // Security: the event id comes from the unverified body and the gateway checks
        // the signature inside $handler. Only a successful run is recorded; a failed one
        // (bad signature, unknown order, exception) releases its claim and caches
        // nothing, so a forged body can never answer for the genuine event later.
        try {
            $result = $handler();
        } catch (\Throwable $e) {
            $event->delete();

            throw $e;
        }

        if (! ($result['ok'] ?? false)) {
            $event->delete();

            return [
                'response' => $result,
                'status' => 400,
            ];
        }

        $event->update([
            'status' => 'completed',
            'http_status' => 200,
            'response_payload' => $result,
        ]);

        return [
            'response' => $result,
            'status' => 200,
        ];
    }

    /**
     * Another delivery of this event is running. Not 2xx: the provider retries
     * later and then gets the recorded result (or runs it if that attempt failed).
     *
     * @return array{response: array<string, mixed>, status: int}
     */
    protected static function processingResponse(): array
    {
        return [
            'response' => [
                'ok' => false,
                'message' => 'Event currently processing.',
                'idempotent' => true,
            ],
            'status' => 409,
        ];
    }

    /**
     * @return array{response: array<string, mixed>, status: int}|null
     */
    protected static function replayResponse(InboundWebhookEvent $existing): ?array
    {
        // Only successful runs are replayed. Rows written before this rule (a cached
        // 400/500, or "failed") are dropped by the caller and the delivery runs again.
        if ($existing->status === 'completed' && (int) ($existing->http_status ?: 200) < 400) {
            $cached = (array) $existing->response_payload;
            $cached['idempotent_replay'] = true;

            return [
                'response' => $cached,
                'status' => $existing->http_status ?: 200,
            ];
        }

        if ($existing->status === 'processing'
            && $existing->updated_at
            && $existing->updated_at->gt(now()->subMinutes(self::STALE_CLAIM_MINUTES))) {
            return self::processingResponse();
        }

        return null;
    }

    protected static function findExisting(string $driver, ?string $eventId, string $payloadHash): ?InboundWebhookEvent
    {
        $query = InboundWebhookEvent::query()->where('driver', $driver);
        if ($eventId !== null && $eventId !== '') {
            $query->where('event_id', $eventId);
        } else {
            $query->where('payload_hash', $payloadHash);
        }

        /** @var InboundWebhookEvent|null $existing */
        $existing = $query->first();

        return $existing;
    }

    protected static function isDuplicateKey(QueryException $e): bool
    {
        if ((string) $e->getCode() === '23000') {
            return true;
        }
        $message = strtolower($e->getMessage());

        return str_contains($message, 'duplicate') || str_contains($message, 'unique constraint failed');
    }

    /**
     * Best-effort unique claims for shops created before the constraint shipped.
     */
    protected static function ensureUniqueKeys(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        foreach ([['driver', 'payload_hash'], ['driver', 'event_id']] as $columns) {
            try {
                if (! Schema::hasIndex('inbound_webhook_events', $columns)) {
                    Schema::table('inbound_webhook_events', function (Blueprint $table) use ($columns): void {
                        $table->unique($columns);
                    });
                }
            } catch (\Throwable) {
                // Leave the legacy behaviour; the insert guard applies wherever the key exists.
            }
        }
    }

    protected static function extractEventId(string $driver, string $rawBody): ?string
    {
        $json = json_decode($rawBody, true);
        if (! is_array($json)) {
            return null;
        }

        // Stripe event structure
        if (isset($json['id']) && is_string($json['id'])) {
            return $json['id'];
        }

        // Alternative event id fields
        if (isset($json['event_id']) && is_string($json['event_id'])) {
            return $json['event_id'];
        }

        return null;
    }
}
