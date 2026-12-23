<?php

namespace App\Domain\Plugin;

use App\Domain\Customer\Models\Review;
use App\Domain\Marketing\Models\NewsletterSubscriber;
use Illuminate\Database\Eloquent\Model;

/**
 * Published after-actions for reviews and newsletter sign-ups, from every path (storefront, admin, API,
 * CSV import): action.review.status.after when a review is approved, rejected or reset, and
 * action.newsletter.subscribe.after / action.newsletter.unsubscribe.after.
 */
class EngagementActionObserver
{
    public function created(Model $model): void
    {
        if ($model instanceof Review) {
            $this->reviewStatus($model, null);
        } elseif ($model instanceof NewsletterSubscriber && (bool) $model->is_subscribed) {
            $this->newsletter($model);
        }
    }

    public function updated(Model $model): void
    {
        // wasRecentlyCreated stays true on the instance after later saves, so creation and updates are split.
        if ($model instanceof Review && $model->wasChanged('status')) {
            $this->reviewStatus($model, (string) ($model->getPrevious()['status'] ?? ''));
        } elseif ($model instanceof NewsletterSubscriber && $model->wasChanged('is_subscribed')) {
            $this->newsletter($model);
        }
    }

    protected function reviewStatus(Review $review, ?string $from): void
    {
        wento_action('review.status', 'after', [
            'id' => (int) $review->id,
            'product_id' => $review->product_id !== null ? (int) $review->product_id : null,
            'customer_id' => $review->customer_id !== null ? (int) $review->customer_id : null,
            'rating' => $review->rating !== null ? (int) $review->rating : null,
            'status' => (string) $review->status,
            'from' => $from,
        ]);
    }

    protected function newsletter(NewsletterSubscriber $subscriber): void
    {
        wento_action((bool) $subscriber->is_subscribed ? 'newsletter.subscribe' : 'newsletter.unsubscribe', 'after', [
            'id' => (int) $subscriber->id,
            'email' => (string) $subscriber->email,
        ]);
    }
}
