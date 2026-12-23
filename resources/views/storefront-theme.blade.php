<!DOCTYPE html>
<?php $isRtl = \App\Domain\Localization\Models\Language::isCurrentRtl(); ?>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}" class="theme-{{ $theme['name'] ?? 'classic' }} {{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $seo['title'] }}</title>
    <meta name="description" content="{{ $seo['description'] }}">
    <meta name="robots" content="{{ $seo['robots'] ?? 'index,follow' }}">
    @if(!empty($seo['keywords']))
    <meta name="keywords" content="{{ $seo['keywords'] }}">
    @endif
    <link rel="canonical" href="{{ $seo['canonical'] }}">
    <meta property="og:title" content="{{ $seo['title'] }}">
    <meta property="og:description" content="{{ $seo['description'] }}">
    <meta property="og:url" content="{{ $seo['canonical'] }}">
    <meta property="og:type" content="{{ $seo['og_type'] ?? 'website' }}">
    <meta property="og:site_name" content="{{ $boot['shop'] ?? config('app.name') }}">
    @if(!empty($seo['og_price']))
    <meta property="product:price:amount" content="{{ $seo['og_price']['amount'] }}">
    <meta property="product:price:currency" content="{{ $seo['og_price']['currency'] }}">
    <meta property="og:price:amount" content="{{ $seo['og_price']['amount'] }}">
    <meta property="og:price:currency" content="{{ $seo['og_price']['currency'] }}">
    @endif
    @if(!empty($seo['og_image']))
    <meta property="og:image" content="{{ $seo['og_image'] }}">
    @endif
    <meta name="twitter:card" content="{{ $seo['twitter_card'] ?? 'summary' }}">
    <meta name="twitter:title" content="{{ $seo['title'] }}">
    <meta name="twitter:description" content="{{ $seo['description'] }}">
    @if(!empty($seo['og_image']))
    <meta name="twitter:image" content="{{ $seo['og_image'] }}">
    @endif
    @foreach($seo['hreflang'] ?? [] as $row)
    <link rel="alternate" hreflang="{{ $row['lang'] }}" href="{{ $row['url'] }}">
    @endforeach
    @foreach($theme['css'] ?? [] as $href)
    <link rel="stylesheet" href="{{ $href }}">
    @endforeach
    <script type="application/ld+json" nonce="{{ $cspNonce ?? '' }}">{!! json_encode($seo['json_ld'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
</head>
<body>
    @if(!empty($seo['crawl_html']))
    <noscript>
        <section id="wento-crawl-content" class="wento-seo-fallback max-w-4xl mx-auto p-4 bg-white text-slate-800">
            {!! $seo['crawl_html'] !!}
        </section>
    </noscript>
    @if(\App\Domain\Seo\StorefrontSeoPolicy::isCrawler())
    <section id="wento-crawl-crawler" class="wento-seo-crawler" style="display:none;" aria-hidden="false">
        {!! $seo['crawl_html'] !!}
    </section>
    @endif
    @endif
    <div id="storefront"></div>
    @if(!empty($theme['bundle_error']))
    <div id="wento-theme-fallback" style="max-width:640px;margin:48px auto;padding:24px;border:1px solid #e2e8f0;border-radius:12px;font-family:system-ui,-apple-system,sans-serif;background:#fff;color:#0f172a;">
        <h1 style="font-size:20px;font-weight:600;margin:0 0 8px;">Storefront Theme Unavailable</h1>
        <p style="margin:0 0 12px;color:#475569;line-height:1.5;">The active storefront theme could not be loaded cleanly. Please try again shortly.</p>
        @if(auth('admin')->check())
        <p style="margin:0;padding:10px 12px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;color:#991b1b;font-size:13px;">
            <strong>Admin diagnostic:</strong> {{ $theme['bundle_error'] }}
        </p>
        @endif
    </div>
    @else
    @include('partials.storefront-missing')
    <script nonce="{{ $cspNonce ?? '' }}">window.__WENTO__ = @json($boot);</script>
    @if(!empty($i18nScriptUrl))
    <script nonce="{{ $cspNonce ?? '' }}" src="{{ $i18nScriptUrl }}"></script>
    @endif
    @foreach($theme['js'] ?? [] as $src)
    <script type="module" nonce="{{ $cspNonce ?? '' }}" src="{{ $src }}" crossorigin="anonymous"></script>
    @endforeach
    @endif
</body>
</html>
