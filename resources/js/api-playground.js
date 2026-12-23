/**
 * Swagger UI for /api/v1/store/playground and /api/v1/console/playground, served from the shop's
 * own build (no CDN), so it works under the shop's Content-Security-Policy. The page passes its
 * settings on #swagger-ui as data- attributes; there is no inline script.
 */
import SwaggerUIBundle from 'swagger-ui-dist/swagger-ui-bundle.js';
import 'swagger-ui-dist/swagger-ui.css';
import './api-playground.css';

const el = document.getElementById('swagger-ui');
if (el) {
    const storefrontKey = el.dataset.storefrontKey || '';
    // "reference": the readable API docs page. Nothing can be sent from it (no Try it out,
    // no Authorize); the playground is the place for live calls.
    const reference = el.dataset.mode === 'reference';
    if (reference) {
        document.body.classList.add('wento-reference');
    }
    window.ui = SwaggerUIBundle({
        url: el.dataset.spec,
        dom_id: '#swagger-ui',
        deepLinking: true,
        persistAuthorization: true,
        tryItOutEnabled: !reference,
        ...(reference ? { supportedSubmitMethods: [], docExpansion: 'list', defaultModelsExpandDepth: 0 } : {}),
        displayRequestDuration: true,
        filter: true,
        ...(storefrontKey
            ? {
                requestInterceptor: (req) => {
                    req.headers = req.headers || {};
                    req.headers['X-STOREFRONT-KEY'] = storefrontKey;
                    return req;
                },
            }
            : {}),
    });
}
