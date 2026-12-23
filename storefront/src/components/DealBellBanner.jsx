import { useEffect, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import api from '../api.js';
import { t } from '../i18n.js';
import { useStore } from '../state/StoreState.jsx';
import { Icon } from './Icons.jsx';
import { isMarketingQuietPath, isMobileViewport, MOBILE_QUERY } from '../lib/marketingQuiet.js';

const DISMISS_KEY = 'wento_deal_bell_dismissed';
// Phones: the toast shows on one page per session, then stays away (no floating bell either).
const MOBILE_SEEN_KEY = 'wento_deal_bell_seen_mobile';
const MOBILE_AUTO_HIDE_MS = 8000;

function readSession(key) {
    try {
        return sessionStorage.getItem(key) === '1';
    } catch {
        return false;
    }
}

function writeSession(key) {
    try {
        sessionStorage.setItem(key, '1');
    } catch {
        /* ignore */
    }
}

function useIsMobile() {
    const [mobile, setMobile] = useState(isMobileViewport);
    useEffect(() => {
        if (!window.matchMedia) {
            return undefined;
        }
        const mq = window.matchMedia(MOBILE_QUERY);
        const onChange = () => setMobile(mq.matches);
        mq.addEventListener?.('change', onChange);
        return () => mq.removeEventListener?.('change', onChange);
    }, []);
    return mobile;
}

function formatRemaining(endsAt) {
    if (!endsAt) {
        return '';
    }
    const ms = new Date(endsAt).getTime() - Date.now();
    if (ms <= 0) {
        return '00:00:00';
    }
    const hrs = String(Math.floor(ms / 3600000)).padStart(2, '0');
    const mins = String(Math.floor((ms % 3600000) / 60000)).padStart(2, '0');
    const secs = String(Math.floor((ms % 60000) / 1000)).padStart(2, '0');
    return `${hrs}:${mins}:${secs}`;
}

export default function DealBellBanner() {
    const store = useStore();
    const location = useLocation();
    const theme = store.shop?.shop?.theme?.settings || window.__WENTO__?.theme?.settings || {};
    const dealEnabled = theme.home?.sections?.deal !== false;

    const [deal, setDeal] = useState(null);
    const [endsAt, setEndsAt] = useState('');
    const [remaining, setRemaining] = useState('');
    const [dismissed, setDismissed] = useState(() => readSession(DISMISS_KEY));
    const isMobile = useIsMobile();
    // Seen on an earlier page load in this session (read once, so the toast is not cut short on this page).
    const [mobileSeenBefore] = useState(() => readSession(MOBILE_SEEN_KEY));
    const [mobileHidden, setMobileHidden] = useState(false);
    const quiet = isMarketingQuietPath(location.pathname);
    const onDealPage = location.pathname === '/deal';
    const mobileToast = isMobile && dealEnabled && !!deal && !dismissed && !mobileSeenBefore && !mobileHidden && !quiet && !onDealPage;

    // Fetch once, after the page has painted, and never on pages that cannot show the banner
    // (dismissed this session, cart/checkout/account). Keeps it off the first-paint request list.
    const wantDeal = dealEnabled && !dismissed && !quiet;
    const fetchedRef = useRef(false);
    useEffect(() => {
        if (!wantDeal || fetchedRef.current) {
            return undefined;
        }
        const load = () => {
            fetchedRef.current = true;
            // The banner lives in the shell and stays mounted, so the answer is kept even if the
            // shopper moved to a quiet page meanwhile.
            api.get('/catalog/deal')
                .then((r) => {
                    setDeal(r.data?.deal || null);
                    setEndsAt(r.data?.deal_ends_at || '');
                })
                .catch(() => setDeal(null));
        };
        const idle = typeof window.requestIdleCallback === 'function'
            ? window.requestIdleCallback(load, { timeout: 2500 })
            : window.setTimeout(load, 1200);
        return () => {
            if (typeof window.cancelIdleCallback === 'function' && typeof window.requestIdleCallback === 'function') {
                window.cancelIdleCallback(idle);
            } else {
                window.clearTimeout(idle);
            }
        };
    }, [wantDeal]);

    useEffect(() => {
        if (!endsAt) {
            return undefined;
        }
        const tick = () => setRemaining(formatRemaining(endsAt));
        tick();
        const id = window.setInterval(tick, 1000);
        return () => window.clearInterval(id);
    }, [endsAt]);

    // Phones: remember the toast was shown, hide it after a few seconds or as soon as the shopper scrolls,
    // so it never sits on top of an add-to-cart or checkout button.
    useEffect(() => {
        if (!mobileToast) {
            return undefined;
        }
        writeSession(MOBILE_SEEN_KEY);
        const hide = () => setMobileHidden(true);
        const timer = window.setTimeout(hide, MOBILE_AUTO_HIDE_MS);
        const onScroll = () => {
            if (window.scrollY > 48) {
                hide();
            }
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => {
            window.clearTimeout(timer);
            window.removeEventListener('scroll', onScroll);
        };
    }, [mobileToast]);

    // Cart, checkout, order and account pages never show marketing popups (see lib/marketingQuiet.js).
    if (!dealEnabled || !deal || onDealPage || quiet) {
        return null;
    }
    if (isMobile && !mobileToast) {
        return null;
    }

    const dismiss = (e) => {
        e.preventDefault();
        e.stopPropagation();
        setDismissed(true);
        writeSession(DISMISS_KEY);
        writeSession(MOBILE_SEEN_KEY);
    };

    if (dismissed) {
        return (
            <Link
                to="/deal"
                className="shop-deal-bell-fab"
                data-wento-marketing="deal"
                aria-label={t('storefront.deal.bell', 'Deal of the Day')}
            >
                <span className="shop-deal-bell-icon shop-deal-bell-ring" aria-hidden="true">
                    <Icon name="bell" className="h-5 w-5" />
                </span>
                <span className="shop-deal-bell-dot" aria-hidden="true" />
            </Link>
        );
    }

    return (
        <Link to="/deal" className="shop-deal-bell-banner" data-wento-marketing="deal">
            <span className="shop-deal-bell-icon shop-deal-bell-ring" aria-hidden="true">
                <Icon name="bell" className="h-5 w-5" />
            </span>
            <span className="min-w-0 flex-1">
                <span className="block text-[11px] font-bold uppercase tracking-wider text-[var(--shop-sale,#ff4d4d)]">
                    {t('storefront.home.deal', 'Deal of the Day')}
                </span>
                <span className="mt-0.5 block truncate text-sm font-semibold text-[var(--shop-ink)]">
                    {deal.name}
                </span>
                {remaining ? (
                    <span className="mt-0.5 block font-mono text-xs text-[var(--shop-muted)]">
                        {t('storefront.deal.ends_in', 'Ends in')} {remaining}
                    </span>
                ) : null}
            </span>
            <span className="shrink-0 text-xs font-semibold text-[var(--shop-accent)]">
                {t('storefront.deal.view', 'View')} →
            </span>
            <button
                type="button"
                className="ml-1 grid h-7 w-7 shrink-0 place-items-center text-[var(--shop-muted)] hover:text-[var(--shop-ink)]"
                aria-label={t('storefront.deal.dismiss', 'Dismiss')}
                onClick={dismiss}
            >
                <Icon name="close" className="h-3.5 w-3.5" />
            </button>
        </Link>
    );
}
