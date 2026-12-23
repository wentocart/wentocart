<?php

namespace App\Domain\Marketing\Support;

use App\Domain\Customer\Models\Customer;
use App\Domain\Marketing\Models\NewsletterSubscriber;
use Illuminate\Support\Facades\URL;

/**
 * Proof-of-ownership for newsletter unsubscribe.
 *
 * Security: unsubscribe used to accept any email and answer differently for
 * "not subscribed" / "already unsubscribed" / "unsubscribed", so anyone could
 * opt other people out and probe the subscriber list. Now an address is only
 * unsubscribed when the caller is the signed-in owner, or presents the token
 * that newsletter emails carry. Callers answer with {@see self::MESSAGE} no matter
 * whether a row existed.
 */
final class NewsletterUnsubscribe
{
    public const MESSAGE = 'If this address was subscribed, it has been unsubscribed.';

    public static function token(string $email): string
    {
        return hash_hmac('sha256', 'newsletter-unsubscribe|'.self::normalize($email), (string) config('app.key'));
    }

    public static function verify(string $email, ?string $token): bool
    {
        $token = trim((string) $token);

        return $token !== '' && self::normalize($email) !== '' && hash_equals(self::token($email), $token);
    }

    /** Signed link to the unsubscribe page; added to every newsletter email. */
    public static function url(NewsletterSubscriber $subscriber): string
    {
        return URL::signedRoute('newsletter.unsubscribe', ['subscriber' => (int) $subscriber->id]);
    }

    /**
     * Adds the unsubscribe link to a campaign body: replaces {{unsubscribe_url}} if the
     * template has it, else appends a footer. {{unsubscribe_token}} is replaced with the
     * API token for headless storefronts that post to /store/unsubscribe-newsletters.
     */
    public static function decorate(string $html, NewsletterSubscriber $subscriber): string
    {
        $html = str_replace('{{unsubscribe_token}}', self::token((string) $subscriber->email), $html);
        $url = e(self::url($subscriber));
        if (str_contains($html, '{{unsubscribe_url}}')) {
            return str_replace('{{unsubscribe_url}}', $url, $html);
        }

        return $html.'<p style="font-size:12px;color:#6b7280;margin-top:24px">'
            .'<a href="'.$url.'">Unsubscribe</a> from these emails.</p>';
    }

    /**
     * Allowed when the signed-in customer owns the address, or the token matches.
     */
    public static function authorized(string $email, ?string $token, ?Customer $customer): bool
    {
        $email = self::normalize($email);
        if ($email === '') {
            return false;
        }
        if ($customer instanceof Customer && self::normalize((string) $customer->email) === $email) {
            return true;
        }

        return self::verify($email, $token);
    }

    /** Marks the row unsubscribed if it exists; silent otherwise. */
    public static function apply(string $email, ?Customer $customer = null): void
    {
        $email = self::normalize($email);
        NewsletterSubscriber::query()->where('email', $email)->update(['is_subscribed' => false]);
        if ($customer instanceof Customer && self::normalize((string) $customer->email) === $email) {
            $customer->newsletter = false;
            $customer->save();
        }
    }

    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }
}
