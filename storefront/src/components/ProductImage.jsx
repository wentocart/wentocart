import { useEffect, useState } from 'react';
import { defaultImageUrl, mediaUrlOrDefault } from '../lib/format.js';
import { loadingProps, responsiveImgProps } from '../lib/responsiveImage.js';

/** Slot width hints for srcset: cards are ~1/2 of a phone and ~1/4–1/5 of a desktop row. */
const SIZES = {
    sm: '96px',
    md: '(min-width: 1280px) 20vw, (min-width: 768px) 30vw, 50vw',
    lg: '(min-width: 1024px) 50vw, 100vw',
};

export default function ProductImage({ product, alt, className = '', priority = false, fit = 'contain', size = 'md', width, height, sizes }) {
    const fallback = defaultImageUrl(size);
    const label = alt || product?.name || '';
    const original = mediaUrlOrDefault(product?.cover_url || product?.cover, size);
    const [src, setSrc] = useState(original);
    const [failed, setFailed] = useState(false);
    const objectFit = fit === 'cover' ? 'object-cover' : 'object-contain';
    const dims = {
        sm: { width: 160, height: 160 },
        md: { width: 320, height: 320 },
        lg: { width: 640, height: 640 },
    }[size] || { width: 320, height: 320 };

    useEffect(() => {
        setSrc(original);
        setFailed(false);
    }, [original, product?.cover_image?.srcset]);

    const responsive = failed ? null : product?.cover_image;
    const props = responsiveImgProps(responsive, src, {
        sizes: sizes || SIZES[size] || SIZES.md,
        width: width ?? dims.width,
        height: height ?? dims.height,
    });

    return (
        <img
            {...props}
            width={width ?? props.width}
            height={height ?? props.height}
            alt={label}
            className={`h-full w-full ${objectFit} ${className}`}
            {...loadingProps(priority)}
            onError={() => {
                if (!failed && responsive) {
                    setFailed(true);

                    return;
                }
                setSrc(fallback);
            }}
        />
    );
}
