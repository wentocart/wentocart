import { Link, router } from '@inertiajs/react';
import Layout from '../Layout';
import { Badge, Button, Card, PageHeader, ui, t } from '../../ui';
import HealthShell, { healthSeverityTone } from './HealthShell';

const KIND_LABEL = {
    products: 'products',
    pages: 'pages',
    categories: 'categories',
    brands: 'brands',
    images: 'images',
    emails: 'emails',
};

function AffectedCard({ affected, finding }) {
    const items = affected?.items || [];
    const total = affected?.total ?? 0;
    const kind = KIND_LABEL[affected?.kind] || 'items';
    const samples = finding.samples || [];

    return (
        <Card className="space-y-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h3 className={ui.sectionTitle}>{t('admin.health.affected_title', 'Where the problem is')}</h3>
                {items.length ? (
                    <span className={ui.muted}>
                        {total > items.length
                            ? t('admin.health.affected_some', 'Showing the first {shown} of {total} {kind}').replace('{shown}', items.length).replace('{total}', total).replace('{kind}', kind)
                            : t('admin.health.affected_all', '{total} {kind} right now').replace('{total}', total).replace('{kind}', kind)}
                    </span>
                ) : null}
            </div>
            {items.length ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-neutral-200 text-left text-neutral-500">
                                <th className="py-2 pr-3 font-medium">{t('admin.health.affected_item', 'Item')}</th>
                                <th className="py-2 pr-3 font-medium">{t('admin.health.affected_problem', 'What is wrong')}</th>
                                <th className="py-2 font-medium" />
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((item, i) => (
                                <tr key={`${item.href}-${i}`} className="border-b border-neutral-100 align-top">
                                    <td className="py-2 pr-3 font-medium">{item.label}</td>
                                    <td className="py-2 pr-3 text-neutral-600">{item.detail}</td>
                                    <td className="whitespace-nowrap py-2 text-right">
                                        {item.href ? <Link href={item.href} className="text-violet-700 hover:underline">{t('admin.common.edit', 'Edit')}</Link> : null}
                                        {item.inspect ? (
                                            <Link href={item.inspect} className="ml-3 text-violet-700 hover:underline">{t('admin.health.inspect', 'Inspect')}</Link>
                                        ) : null}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="space-y-2">
                    {affected?.kind === 'setting' || !affected ? (
                        <p>{t('admin.health.affected_setting', 'This is a shop-wide check, not a list of records.')}</p>
                    ) : (
                        <p>{t('admin.health.affected_none', 'Nothing matches this check any more. Run a new scan to update the issue.')}</p>
                    )}
                    {samples.length ? (
                        <div>
                            <p className={ui.muted}>{t('admin.health.affected_scan', 'Found in the last scan:')}</p>
                            <ul className="list-disc pl-5 text-sm">{samples.map((s) => <li key={s}>{s}</li>)}</ul>
                        </div>
                    ) : null}
                    {affected?.where ? (
                        <p>
                            {t('admin.health.affected_where', 'Change it in')}{' '}
                            {affected.where.href
                                ? <Link href={affected.where.href} className="text-violet-700 hover:underline">{affected.where.label}</Link>
                                : <span className="font-medium">{affected.where.label}</span>}.
                        </p>
                    ) : null}
                </div>
            )}
        </Card>
    );
}

function LastFixCard({ job }) {
    const undo = () => {
        if (window.confirm(t('admin.health.undo_confirm', 'Put back the old values for every change this fix made?'))) {
            router.post(`/admin/health/fixes/${job.id}/undo`, {}, { preserveScroll: true });
        }
    };
    const statusLabel = { completed: 'Applied', rolled_back: 'Undone', failed: 'Failed', running: 'Running' }[job.status] || job.status;

    return (
        <Card className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 className={ui.sectionTitle}>{t('admin.health.last_fix', 'Last automatic fix')}</h3>
                    <p className={ui.muted}>{job.created_at} · {job.message || job.error}</p>
                </div>
                <div className="flex items-center gap-2">
                    <Badge tone={job.status === 'completed' ? 'success' : job.status === 'failed' ? 'danger' : 'neutral'}>{statusLabel}</Badge>
                    {job.can_undo ? <Button type="button" variant="secondary" icon="refresh" onClick={undo}>{t('admin.health.undo', 'Undo this fix')}</Button> : null}
                </div>
            </div>
            {job.changes.length ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-neutral-200 text-left text-neutral-500">
                                <th className="py-2 pr-3 font-medium">{t('admin.health.change_item', 'Changed')}</th>
                                <th className="py-2 pr-3 font-medium">{t('admin.health.change_before', 'Before (backup)')}</th>
                                <th className="py-2 font-medium">{t('admin.health.change_after', 'After')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {job.changes.map((c, i) => (
                                <tr key={i} className={`border-b border-neutral-100 align-top ${c.undone ? 'opacity-50' : ''}`}>
                                    <td className="py-2 pr-3 font-medium">{c.label}</td>
                                    <td className="py-2 pr-3 text-neutral-600">{c.before}</td>
                                    <td className="py-2 text-neutral-900">{c.after}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {job.changed > job.changes.length ? (
                        <p className={`${ui.muted} mt-2`}>{t('admin.health.change_more', 'And {n} more changes. Undo restores all of them.').replace('{n}', job.changed - job.changes.length)}</p>
                    ) : null}
                </div>
            ) : (
                <p className={ui.muted}>{t('admin.health.change_none', 'This fix did not change any record.')}</p>
            )}
        </Card>
    );
}

export default function IssueShow({ finding, rule, affected, fix, lastFix }) {
    const caps = finding.fix_capabilities || [];
    const canAuto = !!fix && (caps.includes('AUTO_FIX') || caps.includes('BULK_FIX'));
    const canAi = caps.includes('AI_FIX') || caps.includes('AI_BULK_FIX');
    const runFix = () => {
        const count = affected?.total || finding.affected_count;
        const question = count
            ? t('admin.health.fix_confirm_n', 'Change {n} records as described under "What Fix automatically does"? The old values are saved so you can undo it.').replace('{n}', count)
            : t('admin.health.fix_confirm', 'Apply this fix? The old values are saved so you can undo it.');
        if (window.confirm(question)) {
            router.post(`/admin/health/issues/${finding.id}/fix`, {}, { preserveScroll: true });
        }
    };

    return (
        <Layout>
            <HealthShell>
                <PageHeader
                    title={finding.name || finding.title}
                    crumbs={[
                        { href: '/admin/health', label: t('admin.health.title', 'Store Health') },
                        { href: '/admin/health/issues', label: t('admin.health.issues_title', 'Issues') },
                        { label: `#${finding.id}` },
                    ]}
                    actions={(
                        <>
                            {canAuto ? (
                                <Button type="button" onClick={runFix}>
                                    {t('admin.health.fix_auto', 'Fix automatically')}
                                </Button>
                            ) : null}
                            {canAi ? (
                                <Button type="button" variant="secondary" onClick={() => router.post(`/admin/health/issues/${finding.id}/ai`)}>
                                    {t('admin.health.fix_ai', 'Fix with AI')}
                                </Button>
                            ) : null}
                            <Button type="button" variant="secondary" onClick={() => router.post(`/admin/health/issues/${finding.id}/ignore`, { mode: 'snooze_7' })}>
                                {t('admin.health.snooze', 'Snooze 7 days')}
                            </Button>
                        </>
                    )}
                />
                <div className="mb-4 flex flex-wrap gap-2">
                    <Badge tone={healthSeverityTone(finding.severity)}>{finding.severity}</Badge>
                    <Badge>{finding.category}</Badge>
                    {finding.affected_count > 0 ? <Badge tone="info">{finding.affected_count} affected</Badge> : null}
                    {finding.status !== 'open' ? <Badge tone="neutral">{finding.status}</Badge> : null}
                </div>
                <div className="space-y-4">
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card>
                            <h3 className={ui.sectionTitle}>{t('admin.health.what_found', 'What we found')}</h3>
                            <p>{finding.title}</p>
                            <p className={`${ui.muted} mt-2`}>{finding.detail}</p>
                        </Card>
                        <Card>
                            <h3 className={ui.sectionTitle}>{t('admin.health.why_matters', 'Why it matters')}</h3>
                            <p>{finding.impact || rule?.impact}</p>
                        </Card>
                    </div>
                    <AffectedCard affected={affected} finding={finding} />
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card>
                            <h3 className={ui.sectionTitle}>{t('admin.health.recommended', 'Recommended fix')}</h3>
                            <p>{finding.recommendation || rule?.recommendation}</p>
                        </Card>
                        <Card>
                            <h3 className={ui.sectionTitle}>{t('admin.health.fix_does', 'What Fix automatically does')}</h3>
                            {fix ? (
                                <>
                                    <p>{fix.explain}</p>
                                    <p className={`${ui.muted} mt-2`}>{t('admin.health.fix_backup', 'Before changing anything it saves the current values. After the fix, the changes are listed here with an Undo button (also in History).')}</p>
                                </>
                            ) : (
                                <p className={ui.muted}>{t('admin.health.fix_manual', 'There is no automatic fix for this check. Use the Edit links above, or the place named there.')}</p>
                            )}
                        </Card>
                    </div>
                    {lastFix ? <LastFixCard job={lastFix} /> : null}
                </div>
            </HealthShell>
        </Layout>
    );
}
