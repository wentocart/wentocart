import '@vitejs/plugin-react/preamble';
import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import '../../css/admin.css';
import { setI18nMessages, notify, t } from './ui';
import { adminUrl } from './webPath';

/** Apply UI strings + document direction before page components call t(). */
function applyAdminI18n(page) {
    const i18n = page?.props?.i18n;
    setI18nMessages(i18n?.messages);
    if (typeof document === 'undefined') {
        return;
    }
    const code = String(i18n?.locale || 'en').toLowerCase();
    document.documentElement.lang = code;
    document.documentElement.dir = code.startsWith('ar') ? 'rtl' : 'ltr';
}

router.on('navigate', (event) => applyAdminI18n(event.detail.page));
router.on('success', (event) => applyAdminI18n(event.detail.page));

const visit = router.visit.bind(router);
router.visit = (url, options) => visit(adminUrl(url), options);

const nativeFetch = window.fetch.bind(window);
window.fetch = (input, init) => {
    if (typeof input === 'string') {
        return nativeFetch(adminUrl(input), init);
    }
    if (input instanceof Request) {
        const next = adminUrl(input.url);
        if (next && next !== input.url) {
            return nativeFetch(new Request(next, input), init);
        }
    }

    return nativeFetch(input, init);
};

function publishAdminLinks(root) {
    if (!(root instanceof Element)) {
        return;
    }
    const links = root.matches('a[href]') ? [root] : [];
    root.querySelectorAll('a[href]').forEach((link) => links.push(link));
    links.forEach((link) => {
        // Editable content (rich-text editors, visual builders) owns its DOM.
        // Rewriting hrefs inside it fights the editor: the editor reverts the
        // change, the watcher rewrites it again, and the tab hangs forever.
        if (link.closest('[contenteditable], .ProseMirror, .email-canvas, .page-canvas-frame, .gjs-canvas')) {
            return;
        }
        const href = link.getAttribute('href');
        const next = adminUrl(href);
        if (!next || next === href) {
            return;
        }
        link.setAttribute('href', next);
    });
}

function watchAdminLinks() {
    publishAdminLinks(document.documentElement);
    const observer = new MutationObserver((records) => {
        records.forEach((record) => {
            if (record.type === 'attributes' && record.target instanceof Element) {
                publishAdminLinks(record.target);
                return;
            }
            record.addedNodes.forEach((node) => {
                if (node instanceof Element) {
                    publishAdminLinks(node);
                }
            });
        });
    });
    observer.observe(document.documentElement, {
        subtree: true,
        childList: true,
        attributes: true,
        attributeFilter: ['href'],
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', watchAdminLinks);
} else {
    watchAdminLinks();
}

document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    const target = event.target;
    const link = target instanceof Element ? target.closest('a[href]') : null;
    if (!link || link.target === '_blank' || link.hasAttribute('download')) {
        return;
    }
    const href = link.getAttribute('href');
    const next = adminUrl(href);
    if (!next || next === href) {
        return;
    }
    event.preventDefault();
    window.location.assign(next);
});

const pages = import.meta.glob('./Pages/**/*.jsx');

let adminDebug = false;
router.on('navigate', (event) => {
    adminDebug = Boolean(event.detail.page?.props?.app?.debug);
});

function httpErrorMessage(status) {
    switch (status) {
        case 403:
            return t('admin.errors.forbidden', 'You do not have permission to do that. Ask a shop owner for access.');
        case 404:
            return t('admin.errors.not_found', 'That item no longer exists. It may have been deleted. Refresh the page.');
        case 413:
            return t('admin.errors.too_large', 'The upload is too large. Try a smaller file.');
        case 419:
            return t('admin.errors.session_expired', 'Your session expired. Refresh the page and try again.');
        case 429:
            return t('admin.errors.too_many', 'Too many requests. Wait a minute and try again.');
        case 503:
            return t('admin.errors.unavailable', 'The shop is busy or in maintenance. Try again in a minute.');
        default:
            return t('admin.errors.server', 'Something went wrong and the change was not saved. Try again. If it keeps happening, check Advanced → Logs.');
    }
}

function showError(message) {
    if (!notify('error', message)) {
        window.alert(message);
    }
}

// A settings save is a PUT that redirects. When the follow-up response is a
// normal HTML document (no X-Inertia header), Inertia opens a modal and tries
// to render that document in a sandboxed frame. The frame stays white, so the
// admin looks blank until a manual refresh. Reload instead.
// Error pages (4xx/5xx) become a short toast, except with APP_DEBUG on, where
// the developer still gets the full error page in the Inertia modal.
let recoveringHtmlResponse = false;
router.on('httpException', (event) => {
    const response = event.detail?.response;
    const headers = response?.headers || {};
    if (headers['x-inertia']) {
        return;
    }
    const status = Number(response?.status || 0);
    if (status >= 400) {
        if (adminDebug) {
            return;
        }
        event.preventDefault();
        showError(httpErrorMessage(status));
        return false;
    }
    event.preventDefault();
    if (recoveringHtmlResponse) {
        return false;
    }
    const key = 'wento-html-reload';
    const tries = Number(sessionStorage.getItem(key) || '0');
    if (tries >= 1) {
        sessionStorage.removeItem(key);
        showError(t('admin.errors.save_reload', 'This page could not be saved. Refresh and try again.'));
        return false;
    }
    recoveringHtmlResponse = true;
    sessionStorage.setItem(key, '1');
    window.location.reload();
    return false;
});

// No double submits: while a save/delete to a URL is running, ignore a second
// identical one (double click, Enter pressed twice, impatient bulk action).
const writesInFlight = new Map();
const writeKey = (visit) => {
    const method = String(visit?.method || 'get').toLowerCase();
    if (method === 'get' || visit?.prefetch) {
        return null;
    }
    const url = visit?.url instanceof URL ? visit.url.href : String(visit?.url || '');
    // Same URL with a different payload (e.g. two quick reorders) is a new request.
    let payload = '';
    try {
        const data = visit?.data;
        payload = data && !(data instanceof FormData) ? JSON.stringify(data) : '';
    } catch {
        payload = '';
    }

    return `${method} ${url} ${payload.length > 20000 ? payload.length : payload}`;
};
router.on('before', (event) => {
    const key = writeKey(event.detail?.visit);
    if (key && writesInFlight.has(key)) {
        event.preventDefault();
        return false;
    }
    return undefined;
});
router.on('start', (event) => {
    const visit = event.detail?.visit;
    const key = writeKey(visit);
    if (key) {
        writesInFlight.set(key, visit?.id ?? true);
    }
});
router.on('finish', (event) => {
    const key = writeKey(event.detail?.visit);
    if (key) {
        writesInFlight.delete(key);
    }
});

router.on('networkError', () => {
    notify('error', t('admin.errors.network', 'Could not reach the shop server. Check your connection and try again.'));
});

window.addEventListener('vite:preloadError', (event) => {
    const key = 'wento-asset-reload';
    const n = Number(sessionStorage.getItem(key) || '0');
    if (n < 1) {
        // Swallow only while we are about to reload. Always preventDefault()
        // turns a failed import into `undefined`, and Inertia then crashes on
        // `module.default`.
        event.preventDefault();
        sessionStorage.setItem(key, String(n + 1));
        window.location.reload();
    }
});

function showBootError(error) {
    const el = document.getElementById('app');
    const message = error?.message ? String(error.message) : 'Unknown error';
    if (el) {
        el.innerHTML = `<div class="admin-boot-error"><p>Admin failed to start.</p><p>${message.replace(/</g, '&lt;')}</p><p><a href="">Reload</a></p></div>`;
    }
    console.error(error);
}

function unwrapPage(mod, name) {
    if (typeof mod === 'function' || (mod && (mod.default || typeof mod.render === 'function'))) {
        return mod;
    }
    throw new Error(`Admin page failed to load: ${name}`);
}

function loadPage(name) {
    const loader = pages[`./Pages/${name}.jsx`];
    if (!loader) {
        return Promise.reject(new Error(`Admin page not found: ${name}`));
    }

    const load = () => loader().then((mod) => unwrapPage(mod, name));

    return load().catch(() => new Promise((resolve) => {
        window.setTimeout(resolve, 250);
    }).then(() => load()));
}

createInertiaApp({
    resolve: (name) => loadPage(name),
    setup({ el, App, props }) {
        if (!el) {
            throw new Error('Admin root element is missing');
        }
        sessionStorage.removeItem('wento-asset-reload');
        sessionStorage.removeItem('wento-html-reload');
        applyAdminI18n(props.initialPage);
        adminDebug = Boolean(props.initialPage?.props?.app?.debug);
        createRoot(el).render(<App {...props} />);
    },
}).catch(showBootError);
