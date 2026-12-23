import { useEffect } from 'react';

/**
 * Puts extension <meta> tags and JSON-LD (from the storefront.head slot) into <head> while the page is shown.
 * Blocks arrive already checked by the server: meta has a plain name/property and content, json_ld is encoded JSON.
 * The same block from the shop and a page (an app that ignores ctx.page) is added once.
 */
export default function ModuleHead({ blocks = [] }) {
    const key = JSON.stringify(blocks || []);

    useEffect(() => {
        const doc = window.document;
        const added = [];
        const seen = new Set();
        (blocks || []).forEach((block) => {
            const id = JSON.stringify(block);
            if (seen.has(id) || doc.head.querySelector(`[data-wento-module-head="${CSS.escape(id)}"]`)) {
                return;
            }
            seen.add(id);
            let node = null;
            if (block?.type === 'meta' && block.key && (block.attribute === 'name' || block.attribute === 'property')) {
                node = doc.createElement('meta');
                node.setAttribute(block.attribute, block.key);
                node.setAttribute('content', String(block.content || ''));
            } else if (block?.type === 'json_ld' && typeof block.json === 'string') {
                node = doc.createElement('script');
                node.type = 'application/ld+json';
                node.textContent = block.json;
            }
            if (node) {
                node.dataset.wentoModuleHead = id;
                doc.head.appendChild(node);
                added.push(node);
            }
        });

        return () => added.forEach((node) => node.remove());
    }, [key]);

    return null;
}
