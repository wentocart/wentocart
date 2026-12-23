<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Marketing\Models\NewsletterSubscriber;
use App\Domain\Marketing\Support\NewsletterUnsubscribe;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Signed unsubscribe link carried by newsletter emails (see NewsletterUnsubscribe::url()).
 * GET shows a confirm button (so link scanners do not opt people out); POST unsubscribes.
 */
class NewsletterUnsubscribeController extends Controller
{
    public function confirm(Request $request, int $subscriber): Response
    {
        if (! $request->hasValidSignature()) {
            return response(self::page('Invalid link', '<p>This unsubscribe link is invalid.</p>'), 403);
        }

        $action = route('newsletter.unsubscribe.submit', ['subscriber' => $subscriber]);
        $query = $request->getQueryString();
        if ($query) {
            $action .= (str_contains($action, '?') ? '&' : '?').$query;
        }

        $body = '<p>Stop receiving newsletter emails from this shop?</p>'
            .'<form method="post" action="'.e($action).'">'
            .'<input type="hidden" name="_token" value="'.e(csrf_token()).'">'
            .'<button type="submit" style="background:#111827;color:#fff;border:0;padding:10px 16px;border-radius:6px;cursor:pointer">'
            .'Unsubscribe</button>'
            .'</form>';

        return response(self::page('Unsubscribe', $body));
    }

    public function submit(Request $request, int $subscriber): Response
    {
        if (! $request->hasValidSignature()) {
            return response(self::page('Invalid link', '<p>This unsubscribe link is invalid.</p>'), 403);
        }

        $row = NewsletterSubscriber::query()->whereKey($subscriber)->first();
        if ($row) {
            NewsletterUnsubscribe::apply((string) $row->email);
        }

        return response(self::page('Unsubscribed', '<p>'.e(NewsletterUnsubscribe::MESSAGE).'</p>'));
    }

    protected static function page(string $title, string $body): string
    {
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex">'
            .'<title>'.e($title).'</title></head>'
            .'<body style="font-family:system-ui,sans-serif;max-width:520px;margin:40px auto;padding:0 16px;line-height:1.5">'
            .'<h1 style="font-size:20px">'.e($title).'</h1>'
            .$body
            .'</body></html>';
    }
}
