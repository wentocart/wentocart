import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import Layout from '../Layout';
import { Button, Card, EmptyState, Input, ListPanel, PageHeader, Pagination, Table, THead, Th, Tr, Td, ui, cx, t } from '../../ui';
import HealthShell from './HealthShell';

const TABS = [
    { status: 'open', label: 'To fix', key: 'admin.health.nf_tab_open' },
    { status: 'redirected', label: 'Redirected', key: 'admin.health.nf_tab_redirected' },
    { status: 'ignored', label: 'Ignored', key: 'admin.health.nf_tab_ignored' },
];

function RedirectForm({ row }) {
    const [to, setTo] = useState(row.suggestions?.[0] || '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const listId = `nf-suggest-${row.id}`;

    const submit = (event) => {
        event.preventDefault();
        setBusy(true);
        setError(null);
        router.post(`/admin/health/not-found/${row.id}/redirect`, { to }, {
            preserveScroll: true,
            onError: (errors) => setError(errors.to || Object.values(errors)[0] || null),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <form onSubmit={submit} className="flex min-w-[18rem] flex-col gap-1">
            <div className="flex gap-2">
                <Input
                    value={to}
                    onChange={(e) => setTo(e.target.value)}
                    placeholder={t('admin.health.nf_to_placeholder', '/existing-page')}
                    list={row.suggestions?.length ? listId : undefined}
                    aria-label={t('admin.health.nf_to_label', 'Redirect :path to').replace(':path', row.path)}
                    className="min-w-0 flex-1"
                />
                <Button type="submit" icon="arrow-right" busy={busy} disabled={to.trim() === ''}>
                    {t('admin.health.nf_redirect', 'Redirect')}
                </Button>
            </div>
            {row.suggestions?.length ? (
                <datalist id={listId}>
                    {row.suggestions.map((s) => <option key={s} value={s} />)}
                </datalist>
            ) : null}
            {error ? <p className="text-xs text-red-700" role="alert">{error}</p> : null}
        </form>
    );
}

export default function NotFound({ rows, status = 'open', counts = {}, ready = true }) {
    const data = rows?.data || [];

    const toggleIgnore = (row) => router.post(`/admin/health/not-found/${row.id}/ignore`, {}, { preserveScroll: true });
    const clear = () => {
        if (window.confirm(t('admin.health.nf_clear_confirm', 'Remove every entry in this list? New 404s will still be recorded.'))) {
            router.post('/admin/health/not-found/clear', { status });
        }
    };

    return (
        <Layout>
            <HealthShell>
                <PageHeader
                    title={t('admin.health.nf_title', 'Not found (404)')}
                    description={t('admin.health.nf_hint', 'Addresses on your shop that visitors or search engines opened but that do not exist. Redirect each one to the right page so the visit and any links to it are not lost.')}
                />

                {!ready ? (
                    <Card>
                        <p className={ui.muted}>{t('admin.health.nf_not_ready', 'The 404 log is not set up yet. Finish the shop upgrade under Advanced → Upgrade.')}</p>
                    </Card>
                ) : (
                    <>
                        <div className="mb-3 flex flex-wrap items-center gap-2">
                            {TABS.map((tab) => (
                                <Link
                                    key={tab.status}
                                    href={`/admin/health/not-found?status=${tab.status}`}
                                    className={cx(
                                        'rounded-full border px-3 py-1 text-sm',
                                        status === tab.status ? 'border-neutral-900 bg-neutral-900 text-white' : 'border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-50',
                                    )}
                                    preserveScroll
                                >
                                    {t(tab.key, tab.label)} ({counts[tab.status] || 0})
                                </Link>
                            ))}
                            {status !== 'open' && data.length ? (
                                <Button type="button" variant="ghost" icon="trash" className="ml-auto" onClick={clear}>
                                    {t('admin.health.nf_clear', 'Clear list')}
                                </Button>
                            ) : null}
                        </div>

                        <ListPanel>
                            <Table>
                                {data.length === 0 ? (
                                    <tbody>
                                        <EmptyState colSpan={5}>
                                            {status === 'open'
                                                ? t('admin.health.nf_empty', 'No missing pages recorded. When a visitor opens an address that does not exist, it shows up here.')
                                                : t('admin.health.nf_empty_other', 'Nothing here.')}
                                        </EmptyState>
                                    </tbody>
                                ) : (
                                    <>
                                        <THead>
                                            <Th>{t('admin.health.nf_address', 'Missing address')}</Th>
                                            <Th>{t('admin.health.nf_visits', 'Visits')}</Th>
                                            <Th>{t('admin.health.nf_last_seen', 'Last seen')}</Th>
                                            <Th>{status === 'redirected' ? t('admin.health.nf_redirects_to', 'Redirects to') : t('admin.health.nf_from', 'Came from')}</Th>
                                            <Th>{status === 'open' ? t('admin.health.nf_fix', 'Redirect to') : t('admin.common.actions', 'Actions')}</Th>
                                        </THead>
                                        <tbody>
                                            {data.map((row) => (
                                                <Tr key={row.id}>
                                                    <Td>
                                                        <a href={row.url} target="_blank" rel="noopener noreferrer" className="break-all font-medium text-neutral-900 hover:underline">
                                                            {row.path}
                                                        </a>
                                                    </Td>
                                                    <Td>{row.hits}</Td>
                                                    <Td className="whitespace-nowrap">{row.last_seen_at}</Td>
                                                    <Td className="break-all">{status === 'redirected' ? row.redirect_to : (row.referrer_host || t('admin.health.nf_direct', 'Direct or unknown'))}</Td>
                                                    <Td>
                                                        {status === 'open' ? (
                                                            <div className="flex items-start gap-2">
                                                                <RedirectForm row={row} />
                                                                <Button type="button" variant="ghost" onClick={() => toggleIgnore(row)}>
                                                                    {t('admin.health.nf_ignore', 'Ignore')}
                                                                </Button>
                                                            </div>
                                                        ) : status === 'ignored' ? (
                                                            <Button type="button" variant="secondary" onClick={() => toggleIgnore(row)}>
                                                                {t('admin.health.nf_unignore', 'Show again')}
                                                            </Button>
                                                        ) : null}
                                                    </Td>
                                                </Tr>
                                            ))}
                                        </tbody>
                                    </>
                                )}
                            </Table>
                        </ListPanel>
                        {rows ? <Pagination paginator={rows} /> : null}
                        <p className={cx(ui.muted, 'mt-3 text-xs')}>
                            {t('admin.health.nf_privacy', 'Only the address and the referring site are kept, never the visitor\'s IP. Files such as images or scripts are not recorded.')}
                        </p>
                    </>
                )}
            </HealthShell>
        </Layout>
    );
}
