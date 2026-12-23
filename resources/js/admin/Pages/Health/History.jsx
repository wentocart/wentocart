import { Link, router } from '@inertiajs/react';
import Layout from '../Layout';
import { Badge, Button, Card, EmptyState, ListPanel, PageHeader, Pagination, Table, THead, Th, Tr, Td, ui, t } from '../../ui';
import HealthShell from './HealthShell';

export default function History({ scans, fixes = [], trend = [] }) {
    const rows = scans?.data || [];

    return (
        <Layout>
            <HealthShell>
                <PageHeader
                    title={t('admin.health.history', 'History')}
                    description={t('admin.health.history_page_hint', 'Scan history and applied fixes. Score trend shows whether the store is improving.')}
                />
                {trend.length ? (
                    <Card className="mb-4">
                        <p className="mb-2 font-medium">{t('admin.health.score_trend', 'Score trend')}</p>
                        <p className={ui.muted}>{trend.map((p) => `${p.date}: ${p.score}`).join(' → ')}</p>
                    </Card>
                ) : null}
                <h2 className={`${ui.sectionTitle} mb-2`}>{t('admin.health.scan_history', 'Scan History')}</h2>
                <ListPanel>
                    <Table>
                        {rows.length === 0 ? (
                            <tbody><EmptyState colSpan={6}>{t('admin.health.no_scans', 'No scans yet')}</EmptyState></tbody>
                        ) : (
                            <>
                                <THead>
                                    <Th>{t('admin.activity.when', 'When')}</Th>
                                    <Th>{t('admin.health.score', 'Score')}</Th>
                                    <Th>{t('admin.health.critical', 'Critical')}</Th>
                                    <Th>{t('admin.health.warnings', 'Warnings')}</Th>
                                    <Th>{t('admin.activity.status', 'Status')}</Th>
                                    <Th>{t('admin.common.actions', 'Actions')}</Th>
                                </THead>
                                <tbody>
                                    {rows.map((row) => (
                                        <Tr key={row.id}>
                                            <Td>{row.completed_at || row.started_at}</Td>
                                            <Td>{row.overall_score ?? '—'}</Td>
                                            <Td>{row.critical_count}</Td>
                                            <Td>{row.warning_count}</Td>
                                            <Td><Badge>{row.status}</Badge></Td>
                                            <Td><Link href={`/admin/health/scan/${row.id}`}>{t('admin.common.view', 'View')}</Link></Td>
                                        </Tr>
                                    ))}
                                </tbody>
                            </>
                        )}
                    </Table>
                </ListPanel>
                <Pagination paginator={scans} />
                <h2 className={`${ui.sectionTitle} mt-6 mb-2`}>{t('admin.health.fix_history', 'Fix History')}</h2>
                <div className="space-y-2">
                    {fixes.length === 0 ? <p className={ui.muted}>{t('admin.health.no_fixes', 'No automatic fixes yet.')}</p> : null}
                    {fixes.map((f) => (
                        <Card key={f.id} className="space-y-2">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <p className="font-medium">
                                        {f.finding_id ? <Link href={`/admin/health/issues/${f.finding_id}`} className="hover:underline">{f.name}</Link> : f.name}
                                    </p>
                                    <p className={ui.muted}>{f.created_at} · {f.message || f.error || f.fix_type} · {f.changed} {t('admin.health.changes', 'changes')}</p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Badge tone={f.status === 'completed' ? 'success' : f.status === 'failed' ? 'danger' : 'neutral'}>
                                        {{ completed: 'Applied', rolled_back: 'Undone', failed: 'Failed' }[f.status] || f.status}
                                    </Badge>
                                    {f.can_undo ? (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            icon="refresh"
                                            onClick={() => {
                                                if (window.confirm(t('admin.health.undo_confirm', 'Put back the old values for every change this fix made?'))) {
                                                    router.post(`/admin/health/fixes/${f.id}/undo`, {}, { preserveScroll: true });
                                                }
                                            }}
                                        >
                                            {t('admin.health.undo', 'Undo this fix')}
                                        </Button>
                                    ) : null}
                                </div>
                            </div>
                            {f.changes.length ? (
                                <details>
                                    <summary className="cursor-pointer text-sm text-violet-700">{t('admin.health.show_changes', 'Show what changed (old → new)')}</summary>
                                    <ul className="mt-2 space-y-1 text-sm">
                                        {f.changes.map((c, i) => (
                                            <li key={i} className={c.undone ? 'opacity-50' : ''}>
                                                <span className="font-medium">{c.label}</span>: <span className="text-neutral-500">{c.before}</span> → {c.after}
                                            </li>
                                        ))}
                                        {f.changed > f.changes.length ? <li className={ui.muted}>… {f.changed - f.changes.length} more</li> : null}
                                    </ul>
                                </details>
                            ) : null}
                        </Card>
                    ))}
                </div>
            </HealthShell>
        </Layout>
    );
}
