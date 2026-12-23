<?php

namespace App\Domain\Health;

use App\Domain\Health\Models\HealthFinding;
use App\Domain\Health\Models\HealthScan;
use App\Domain\Security\AdminPath;
use App\Domain\Settings\ShopMailer;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Emails the store address after a completed scan when the score drops by
 * DROP_POINTS or more since the previous scan, or a critical issue appears that
 * the previous scan did not have. Each is gated by its Store health setting and
 * the "Store health alert" email event. A mail problem never fails the scan.
 */
final class HealthAlerts
{
    public const DROP_POINTS = 5;

    /** @return array{sent: bool, headline: ?string} */
    public function afterScan(HealthScan $scan, ?HealthScan $previous): array
    {
        try {
            $settings = HealthSettings::all();
            if (! ($settings['enabled'] ?? true) || $scan->status !== 'completed') {
                return ['sent' => false, 'headline' => null];
            }
            $score = (int) $scan->overall_score;
            $drop = $previous ? (int) $previous->overall_score - $score : 0;
            $dropped = ($settings['notify_score_drop'] ?? true) && $previous !== null && $drop >= self::DROP_POINTS;

            $newCritical = collect();
            if ($settings['notify_critical'] ?? true) {
                $newCritical = HealthFinding::query()
                    ->where('scan_id', $scan->id)
                    ->where('status', 'open')
                    ->where('severity', 'critical')
                    ->when($scan->started_at, fn ($q) => $q->where('first_detected_at', '>=', $scan->started_at))
                    ->orderBy('id')
                    ->get(['title']);
            }
            if (! $dropped && $newCritical->isEmpty()) {
                return ['sent' => false, 'headline' => null];
            }

            $parts = [];
            if ($dropped) {
                $parts[] = 'score dropped '.$drop.' points to '.$score;
            }
            if ($newCritical->isNotEmpty()) {
                $parts[] = $newCritical->count().' new critical '.($newCritical->count() === 1 ? 'issue' : 'issues');
            }
            $headline = ucfirst(implode(', ', $parts));
            $lines = $newCritical->take(5)->pluck('title')->map(fn ($t) => '• '.$t)->implode(' ');
            $summary = trim(($dropped ? 'The score fell from '.(int) $previous->overall_score.' to '.$score.' since the last scan. ' : '')
                .($lines !== '' ? 'New critical issues: '.$lines : ''));

            app(ShopMailer::class)->storeHealthAlert(
                $headline,
                $score,
                $previous ? (string) (int) $previous->overall_score : '—',
                $summary,
                $this->adminUrl(),
            );

            return ['sent' => true, 'headline' => $headline];
        } catch (Throwable $e) {
            Log::warning('Store health alert email failed: '.$e->getMessage());

            return ['sent' => false, 'headline' => null];
        }
    }

    protected function adminUrl(): string
    {
        return AdminPath::publicAbsolute('/health');
    }
}
