import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import {
    Button,
    Icon,
    Loader,
    Pagination,
    Select,
    ui,
    cx,
    t,
} from '../../ui';
import { adminUrl } from '../../webPath';
import { categoryTone, iconForCategory } from './extensionManager';
import { ExtensionCardSkeleton } from './ExtensionCard';
import { EXTENSION_RELOAD_PROPS } from './extensionBusy';

const MARKETPLACE_FALLBACK = 'https://marketplace.wentocart.com';

/** Remote links and images: only absolute http(s) URLs (the server checks this too). */
function safeHttpUrl(value) {
    if (typeof value !== 'string' || !/^https?:\/\//i.test(value)) {
        return null;
    }
    try {
        const url = new URL(value);
        return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
    } catch {
        return null;
    }
}

function useDebounced(value, delay) {
    const [debounced, setDebounced] = useState(value);
    useEffect(() => {
        const timer = window.setTimeout(() => setDebounced(value), delay);
        return () => window.clearTimeout(timer);
    }, [value, delay]);
    return debounced;
}

function HowToInstallModal({ item, website, onClose, onUpload }) {
    if (!item) {
        return null;
    }
    const isTheme = item.kind === 'theme';
    const productUrl = safeHttpUrl(item.url) || website;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-neutral-900/40 p-4" role="dialog" aria-modal="true" aria-labelledby="mkt-howto-title">
            <div className="w-full max-w-lg rounded-2xl border border-neutral-200 bg-white p-5 shadow-xl">
                <div className="mb-4 flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id="mkt-howto-title" className="text-lg font-semibold text-neutral-900">
                            {t('admin.apps.mkt_howto_title', 'How to install')}
                        </h2>
                        <p className={cx(ui.muted, 'truncate')}>{item.name}</p>
                    </div>
                    <Button type="button" variant="ghost" icon="x" aria-label={t('admin.common.close', 'Close')} onClick={onClose} />
                </div>
                <ol className="list-decimal space-y-2 pl-5 text-sm leading-relaxed text-neutral-700">
                    <li>{t('admin.apps.mkt_howto_step1', 'Click Get it to open the extension on the marketplace and download its zip file.')}</li>
                    {isTheme ? (
                        <li>{t('admin.apps.mkt_howto_step2_theme', 'Go to Design → Themes and choose the zip under Install from zip.')}</li>
                    ) : (
                        <li>{t('admin.apps.mkt_howto_step2', 'Come back to this page, click Install Extension and choose the zip.')}</li>
                    )}
                    <li>{isTheme
                        ? t('admin.apps.mkt_howto_step3_theme', 'Preview the theme, then enable it when you are happy.')
                        : t('admin.apps.mkt_howto_step3', 'The extension installs and is enabled. Open Configure to set it up.')}
                    </li>
                </ol>
                <p className={cx(ui.muted, 'mt-3 text-xs')}>
                    {isTheme
                        ? t('admin.apps.mkt_howto_folder_theme', 'You can also unzip it and upload the theme folder to themes/ on your server. It then shows under Design → Themes.')
                        : t('admin.apps.mkt_howto_folder', 'You can also unzip it and upload the folder to extensions/{vendor}/{name}/ on your server. Reload this page and the card shows Install.')}
                </p>
                <p className={cx(ui.muted, 'mt-2 text-xs')}>
                    {t('admin.apps.mkt_howto_php', 'Extensions that contain PHP code can only be installed by a super admin.')}
                </p>
                <div className="mt-5 flex flex-wrap justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        {t('admin.common.close', 'Close')}
                    </Button>
                    <Button href={productUrl} native target="_blank" rel="noopener noreferrer" variant="secondary" icon="link">
                        {t('admin.apps.mkt_get_it', 'Get it')}
                    </Button>
                    {isTheme ? (
                        <Button href="/admin/themes" icon="palette">
                            {t('admin.apps.mkt_go_themes', 'Go to Themes')}
                        </Button>
                    ) : (
                        <Button type="button" icon="upload" onClick={() => { onClose(); onUpload(); }}>
                            {t('admin.apps.install_extension', 'Install extension')}
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}

function MarketplaceCard({ item, oneClick, busy, onInstall, onHowTo }) {
    const [imageOk, setImageOk] = useState(true);
    const image = safeHttpUrl(item.image);
    const productUrl = safeHttpUrl(item.url);
    const tone = categoryTone(item.category_slug);
    const canOneClick = oneClick && item.remote_id && !item.installed;

    let primary;
    if (item.installed && item.installed_id && oneClick && item.update_version) {
        primary = (
            <div className="flex w-full gap-2">
                <Button type="button" icon="download" busy={busy} className="flex-1 justify-center" onClick={() => onInstall(item, 'update')}>
                    {t('admin.apps.mkt_update_to', 'Update to')} v{item.update_version}
                </Button>
                <Button href={`/admin/extensions/${item.installed_id}`} variant="secondary" icon="settings" className="justify-center" aria-label={t('admin.apps.mkt_manage', 'Manage')} />
            </div>
        );
    } else if (item.installed && item.manage_url) {
        primary = (
            <Button href={item.manage_url} variant="secondary" icon={item.kind === 'theme' ? 'palette' : 'settings'} className="w-full justify-center">
                {item.kind === 'theme' ? t('admin.apps.mkt_go_themes', 'Go to Themes') : t('admin.apps.mkt_manage', 'Manage')}
            </Button>
        );
    } else if (item.local_id) {
        primary = (
            <Button type="button" icon="download" busy={busy} className="w-full justify-center" onClick={() => onInstall(item, 'local')}>
                {t('admin.apps.mkt_install', 'Install')}
            </Button>
        );
    } else if (canOneClick) {
        primary = (
            <Button type="button" icon="download" busy={busy} className="w-full justify-center" onClick={() => onInstall(item, 'remote')}>
                {t('admin.apps.mkt_install', 'Install')}
            </Button>
        );
    } else {
        primary = (
            <Button type="button" variant="secondary" icon="help" className="w-full justify-center" onClick={() => onHowTo(item)}>
                {t('admin.apps.mkt_how_to_install', 'How to install')}
            </Button>
        );
    }

    return (
        <article className={cx(ui.card, 'flex h-full min-h-[16rem] flex-col p-4 transition hover:shadow-[0_16px_48px_-28px_rgba(15,23,42,0.42)]')}>
            <div className="flex items-start gap-3">
                <div className={cx(
                    'flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-xl border',
                    image && imageOk ? 'border-neutral-200 bg-neutral-50' : tone.tile,
                )}
                >
                    {image && imageOk ? (
                        <img
                            src={image}
                            alt=""
                            className="h-full w-full object-cover"
                            loading="lazy"
                            decoding="async"
                            referrerPolicy="no-referrer"
                            onError={() => setImageOk(false)}
                        />
                    ) : (
                        <Icon name={item.kind === 'theme' ? 'palette' : iconForCategory(item.category_slug)} className="h-6 w-6" />
                    )}
                </div>
                <div className="min-w-0 flex-1">
                    <h3 className="line-clamp-2 text-sm font-semibold text-neutral-900">{item.name}</h3>
                    <p className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-neutral-500">
                        {item.category ? <span>{item.category}</span> : null}
                        {item.category ? <span aria-hidden="true">·</span> : null}
                        <span className={item.free ? 'font-medium text-emerald-700' : 'font-medium text-neutral-700'}>
                            {item.free ? t('admin.apps.mkt_free', 'Free') : item.price_label}
                        </span>
                    </p>
                </div>
            </div>

            <p className="mt-3 line-clamp-3 flex-1 text-sm leading-relaxed text-neutral-600">
                {item.short_description || t('admin.apps.no_description', 'No description provided.')}
            </p>

            {item.local_problem ? (
                <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-2 text-xs leading-relaxed text-amber-900" role="status">
                    {t('admin.apps.mkt_folder_problem', 'Found in :path, but it cannot be installed:').replace(':path', item.local_path || '')}
                    {' '}
                    {item.local_problem}
                </p>
            ) : null}

            {item.installed ? (
                <div className="mt-3">
                    <span className={cx(ui.badge, ui.badgeSuccess)}>
                        <span className={cx(ui.badgeDot, 'bg-emerald-500')} aria-hidden="true" />
                        {t('admin.apps.status_installed', 'Installed')}
                    </span>
                </div>
            ) : null}

            <div className="mt-4 flex gap-2">
                <div className="min-w-0 flex-1">{primary}</div>
                {productUrl ? (
                    <Button
                        href={productUrl}
                        native
                        target="_blank"
                        rel="noopener noreferrer"
                        variant="secondary"
                        icon="link"
                        aria-label={t('admin.apps.mkt_get_it_on_marketplace', 'Get :name on the marketplace').replace(':name', item.name)}
                    >
                        {t('admin.apps.mkt_get_it', 'Get it')}
                    </Button>
                ) : null}
            </div>
        </article>
    );
}

function OfflineState({ website, disabled }) {
    const href = safeHttpUrl(website) || MARKETPLACE_FALLBACK;
    return (
        <div className={ui.empty}>
            <Icon name="store" className="mx-auto mb-3 h-8 w-8 text-neutral-300" />
            <p className="font-medium text-neutral-700">
                {disabled
                    ? t('admin.apps.mkt_disabled', 'Marketplace browsing is turned off on this shop.')
                    : t('admin.apps.mkt_offline', 'We could not reach the marketplace right now.')}
            </p>
            <p className="mx-auto mt-1 max-w-md">
                {disabled
                    ? t('admin.apps.mkt_disabled_hint', 'You can still browse every extension on the marketplace website and install the zip with Install Extension.')
                    : t('admin.apps.mkt_offline_hint', 'Check your internet connection and try again, or browse the marketplace website and install the zip with Install Extension.')}
            </p>
            <div className="mt-4 flex justify-center">
                <Button href={href} native target="_blank" rel="noopener noreferrer" variant="secondary" icon="link">
                    {t('admin.apps.mkt_open_website', 'Open the marketplace website')}
                </Button>
            </div>
        </div>
    );
}

export default function MarketplaceBrowse({ onUpload, active = true, enabled = true, website: websiteProp = null }) {
    const [search, setSearch] = useState('');
    const [category, setCategory] = useState('');
    const [page, setPage] = useState(1);
    const [state, setState] = useState({ loading: enabled, data: null, failed: false });
    const [howTo, setHowTo] = useState(null);
    const [installing, setInstalling] = useState(null);
    const [refreshKey, setRefreshKey] = useState(0);
    const query = useDebounced(search.trim(), 400);
    const requestId = useRef(0);

    useEffect(() => {
        setPage(1);
    }, [query, category]);

    useEffect(() => {
        // Privacy: nothing is fetched until the admin opens this tab, and never when browsing is off.
        if (!active || !enabled) {
            return;
        }
        const id = ++requestId.current;
        setState((prev) => ({ ...prev, loading: true }));
        const params = new URLSearchParams();
        if (query) params.set('q', query);
        if (category) params.set('category', category);
        if (page > 1) params.set('page', String(page));
        const qs = params.toString();

        fetch(adminUrl(`/admin/extensions/marketplace${qs ? `?${qs}` : ''}`), {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then((data) => {
                if (id === requestId.current) {
                    setState({ loading: false, data, failed: false });
                }
            })
            .catch(() => {
                if (id === requestId.current) {
                    setState({ loading: false, data: null, failed: true });
                }
            });
    }, [active, enabled, query, category, page, refreshKey]);

    const install = useCallback((item, source) => {
        if (installing) {
            return;
        }
        setInstalling(item.sku);
        const done = {
            preserveScroll: true,
            preserveState: true,
            only: EXTENSION_RELOAD_PROPS,
            onFinish: () => {
                setInstalling(null);
                setRefreshKey((n) => n + 1);
            },
        };
        if (source === 'local' && item.local_id) {
            router.post(`/admin/extensions/catalog/${item.local_id}`, {}, done);
            return;
        }
        const [vendor, name] = String((source === 'update' ? item.installed_id : item.remote_id) || '').split('/');
        router.post('/admin/extensions/marketplace/install', { vendor, name }, done);
    }, [installing]);

    const data = state.data;
    const categories = Array.isArray(data?.categories) ? data.categories : [];
    const items = Array.isArray(data?.items) ? data.items : [];
    const website = safeHttpUrl(data?.website) || safeHttpUrl(websiteProp) || MARKETPLACE_FALLBACK;
    const disabled = !enabled || (data && data.enabled === false);
    const offline = state.failed || (data && data.enabled !== false && data.ok === false);

    return (
        <div className="space-y-3 p-3">
            <div className={cx(ui.filterBar, 'gap-2')}>
                <label className={cx(ui.filterSearch, 'min-w-[220px] flex-1')}>
                    <span className={ui.filterSearchIcon}>
                        <Icon name="search" />
                    </span>
                    <input
                        type="search"
                        value={search}
                        maxLength={80}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('admin.apps.mkt_search', 'Search the marketplace…')}
                        className={ui.filterSearchInput}
                        aria-label={t('admin.apps.mkt_search', 'Search the marketplace…')}
                        disabled={disabled}
                    />
                </label>
                <Select
                    filter
                    value={category}
                    onChange={(e) => setCategory(e.target.value)}
                    aria-label={t('admin.apps.filter_category', 'Category')}
                    className="w-[11rem]"
                    disabled={disabled || categories.length === 0}
                >
                    <option value="">{t('admin.apps.all_categories', 'All categories')}</option>
                    {categories.map((option) => (
                        <option key={option.id} value={String(option.id)}>{option.name}</option>
                    ))}
                </Select>
                <Button href={website} native target="_blank" rel="noopener noreferrer" variant="secondary" icon="store">
                    {t('admin.apps.mkt_website', 'Marketplace website')}
                </Button>
            </div>

            {!disabled && !offline ? (
                <div className="flex items-start gap-2 rounded-xl border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900">
                    <Icon name="info" className="mt-0.5 h-4 w-4 shrink-0" />
                    <p>
                        {data?.one_click
                            ? t('admin.apps.mkt_intro_one_click', 'Click Install to add an extension, or download its zip from the marketplace and use Install Extension.')
                            : t('admin.apps.mkt_intro', 'Click Get it to download the zip from the marketplace, then use Install Extension. Already copied an extension folder into extensions/? Its card shows Install.')}
                    </p>
                </div>
            ) : null}

            {state.loading && !data ? (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                    {Array.from({ length: 8 }).map((_, i) => <ExtensionCardSkeleton key={i} />)}
                </div>
            ) : disabled || offline ? (
                <OfflineState website={website} disabled={disabled} />
            ) : items.length === 0 ? (
                <div className={ui.empty}>
                    <Icon name="search" className="mx-auto mb-3 h-8 w-8 text-neutral-300" />
                    {t('admin.apps.mkt_no_results', 'No marketplace extensions match this search.')}
                </div>
            ) : (
                <div className="relative">
                    {state.loading ? (
                        <div className="absolute inset-0 z-10 flex items-start justify-center bg-white/60 pt-10" role="status" aria-live="polite">
                            <Loader inline />
                        </div>
                    ) : null}
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                        {items.map((item) => (
                            <MarketplaceCard
                                key={`${item.id}-${item.sku}`}
                                item={item}
                                oneClick={Boolean(data?.one_click)}
                                busy={installing === item.sku}
                                onInstall={install}
                                onHowTo={setHowTo}
                            />
                        ))}
                    </div>
                </div>
            )}

            {!disabled && !offline && data && Number(data.last_page) > 1 ? (
                <Pagination
                    paginator={{
                        current_page: data.page,
                        last_page: data.last_page,
                        per_page: data.per_page,
                        total: data.total,
                        from: (data.page - 1) * data.per_page + 1,
                        to: (data.page - 1) * data.per_page + items.length,
                    }}
                    showPerPage={false}
                    onPageChange={(next) => {
                        setPage(next);
                        if (typeof window !== 'undefined') {
                            window.scrollTo(0, 0);
                        }
                    }}
                />
            ) : null}

            <HowToInstallModal item={howTo} website={website} onClose={() => setHowTo(null)} onUpload={onUpload} />
        </div>
    );
}
