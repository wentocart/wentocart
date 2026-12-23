<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Throwable;

/**
 * The Swagger UI page for an API's OpenAPI file. Swagger UI comes from the shop's own build
 * (resources/js/api-playground.js), not a CDN, so it runs under the shop's Content-Security-Policy:
 * no outside scripts and no inline script (settings travel as data- attributes).
 */
final class ApiPlayground
{
    public const ENTRY = 'resources/js/api-playground.js';

    /**
     * A person opening an OpenAPI address in a browser gets the readable reference page; Postman,
     * code generators and Swagger UI itself get the JSON (they do not ask for text/html first).
     */
    public static function wantsReferencePage(Request $request): bool
    {
        $format = strtolower((string) $request->query('format', ''));
        if ($format !== '') {
            return $format === 'html';
        }

        return $request->prefers(['application/json', 'text/html']) === 'text/html';
    }

    /** The readable, read-only reference for an OpenAPI file. */
    public static function reference(string $title, string $jsonUrl, string $playgroundUrl, string $intro): string
    {
        $json = e($jsonUrl);
        $play = e($playgroundUrl);
        $banner = '<strong>'.$title.' reference</strong> — '.$intro
            .'<div class="wento-actions">'
            .'<a class="wento-button" href="'.$json.'" download>Download JSON (OpenAPI 3)</a>'
            .'<a class="wento-button secondary" href="'.$play.'">Open the Playground to try requests</a>'
            .'</div>';

        return self::html($title, $jsonUrl, $banner, '', 'reference');
    }

    /**
     * @param  string  $title  already HTML-escaped
     * @param  string  $bannerHtml  trusted HTML (built by the caller from escaped values)
     */
    public static function html(string $title, string $specUrl, string $bannerHtml, string $storefrontKey = '', string $mode = 'playground'): string
    {
        $titleEsc = $title;
        $pageName = $mode === 'reference' ? 'Reference' : 'Playground';
        $modeAttr = $mode === 'reference' ? ' data-mode="reference"' : '';
        $specAttr = e($specUrl);
        $keyAttr = $storefrontKey !== '' ? ' data-storefront-key="'.e($storefrontKey).'"' : '';
        try {
            // Vite::useCspNonce() is set by SecurityHeaders, so these tags carry the nonce.
            $assets = Vite::__invoke([self::ENTRY])->toHtml();
        } catch (Throwable) {
            $assets = '';
        }
        $missing = $assets === ''
            ? '<p class="wento-banner">The playground assets are not built. Run <code>npm run build</code>, or use the OpenAPI file: <a href="'.$specAttr.'">'.$specAttr.'</a>.</p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1"/>
  <meta name="robots" content="noindex,nofollow"/>
  <title>{$titleEsc} {$pageName}</title>
  {$assets}
</head>
<body>
  <div class="wento-banner">{$bannerHtml}</div>
  {$missing}
  <div id="swagger-ui" data-spec="{$specAttr}"{$keyAttr}{$modeAttr}></div>
</body>
</html>
HTML;
    }
}
