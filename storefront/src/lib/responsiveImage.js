/**
 * srcset helpers. The API sends `{ src, srcset, width, height }` objects (product
 * `cover_image`, gallery `images[].responsive`, category `image_responsive`) and the
 * boot payload maps theme setting image URLs to the same shape in `theme.images`.
 * When the object is missing (copies not generated yet) callers keep the original URL.
 */

function withoutQuery(url) {
    const value = String(url || '');
    const q = value.indexOf('?');

    return q >= 0 ? value.slice(0, q) : value;
}

function themeImages() {
    return window.__WENTO__?.theme?.images || {};
}

/** srcset data for a theme-settings image URL (hero slides, banners, promo tiles). */
export function themeImageMeta(url) {
    if (!url) {
        return null;
    }
    const map = themeImages();
    const raw = String(url);

    return map[raw] || map[withoutQuery(raw)] || null;
}

/**
 * Attributes for <img>: srcset/sizes when copies exist, plus the intrinsic width/height so
 * the browser reserves space (no layout shift). `fallbackSrc` is used when `meta` is null.
 */
export function responsiveImgProps(meta, fallbackSrc, { sizes, width, height } = {}) {
    if (meta && meta.srcset) {
        return {
            src: meta.src || fallbackSrc,
            srcSet: meta.srcset,
            sizes: sizes || '100vw',
            width: meta.width || width,
            height: meta.height || height,
        };
    }

    return { src: fallbackSrc, width, height };
}

/**
 * `priority`: false → lazy (below the fold), true → eager (above the fold),
 * 'high' → eager + fetchpriority=high. Use 'high' only for the page's main image
 * (PDP main photo, first hero slide) so it does not compete with other requests.
 */
export function loadingProps(priority) {
    if (priority === 'high') {
        return { loading: 'eager', decoding: 'async', fetchPriority: 'high' };
    }

    return priority ? { loading: 'eager', decoding: 'async' } : { loading: 'lazy', decoding: 'async' };
}
