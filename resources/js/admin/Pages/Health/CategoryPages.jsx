import { router } from '@inertiajs/react';
import Layout from '../Layout';
import { Badge, Button, Card, PageHeader, ui, cx, t } from '../../ui';
import HealthShell, { healthScoreDisk, healthSeverityTone } from './HealthShell';

function CategoryView({ title, hint, category, issues = [], extra }) {
    return (
        <Layout>
            <HealthShell>
                <PageHeader title={title} description={hint} actions={<Button href="/admin/health/fix-center" variant="secondary">{t('admin.health.open_fix_center', 'Open Fix Center')}</Button>} />
                <div className="mb-5 flex flex-wrap items-center gap-4">
                    <div className={cx(ui.scoreDisk, healthScoreDisk(category?.score))}>{category?.score ?? '—'}</div>
                    <div>
                        <p className="font-semibold">{category?.label || t('admin.health.not_scanned', 'Not scanned')}</p>
                        <p className={ui.muted}>{category?.open ?? 0} {t('admin.health.open_short', 'open')} · {category?.checks ?? 0} {t('admin.health.checks', 'checks')}</p>
                    </div>
                </div>
                {extra}
                <div className="space-y-3">
                    {issues.length ? issues.map((row) => (
                        <Card key={row.id} className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div className="mb-1 flex gap-2"><Badge tone={healthSeverityTone(row.severity)}>{row.severity}</Badge><span className={ui.muted}>{row.affected_count || ''}</span></div>
                                <p className="font-medium">{row.title}</p>
                                <p className={ui.muted}>{row.recommendation}</p>
                            </div>
                            <Button href={`/admin/health/issues/${row.id}`} variant="secondary">{t('admin.common.view', 'View')}</Button>
                        </Card>
                    )) : <Card><p>{t('admin.health.no_open', 'No open issues')}</p></Card>}
                </div>
            </HealthShell>
        </Layout>
    );
}

export function Seo({ overview, seo, issues }) {
    return (
        <CategoryView
            title={t('admin.health.seo_center', 'SEO Center')}
            hint={t('admin.health.seo_hint', 'Search visibility, metadata, indexing and structured data.')}
            category={seo}
            issues={issues}
            extra={(
                <>
                    <div className="mb-4 flex flex-wrap gap-2">
                        <Button href="/admin/seo" variant="secondary">{t('admin.health.open_seo_studio', 'Open SEO studio')}</Button>
                        <Button href="/admin/seo?tab=pages" variant="secondary">{t('admin.health.edit_page_meta', 'Edit page meta')}</Button>
                    </div>
                    <div className="mb-4 grid gap-3 sm:grid-cols-4">
                        <Card><p className={ui.muted}>{t('admin.health.products', 'Products')}</p><p className="text-xl font-semibold">{overview?.counts?.products ?? 0}</p></Card>
                        <Card><p className={ui.muted}>{t('admin.health.categories', 'Categories')}</p><p className="text-xl font-semibold">{overview?.counts?.categories ?? 0}</p></Card>
                        <Card><p className={ui.muted}>{t('admin.health.cms', 'CMS pages')}</p><p className="text-xl font-semibold">{overview?.counts?.cms ?? 0}</p></Card>
                        <Card><p className={ui.muted}>{t('admin.health.open_short', 'open')}</p><p className="text-xl font-semibold">{seo?.open ?? 0}</p></Card>
                    </div>
                </>
            )}
        />
    );
}

export function Content({ category, issues }) {
    return <CategoryView title={t('admin.health.content_center', 'Content Health')} hint={t('admin.health.content_hint', 'Product and CMS content quality.')} category={category} issues={issues} />;
}

export function Performance({ category, issues, pagespeed }) {
    return (
        <CategoryView
            title={t('admin.health.perf_center', 'Performance')}
            hint={t('admin.health.perf_hint', 'Page weight and response time measured on your live pages, plus Google speed scores when turned on.')}
            category={category}
            issues={issues}
            extra={<PageSpeedPanel pagespeed={pagespeed} />}
        />
    );
}

const fmtSeconds = (ms) => (ms == null ? '—' : `${(ms / 1000).toFixed(1)} s`);
const vitalTone = (category) => ({ FAST: 'success', AVERAGE: 'warning', SLOW: 'danger' }[category] || 'neutral');
const vitalLabel = (category) => ({ FAST: t('admin.health.cwv_good', 'Good'), AVERAGE: t('admin.health.cwv_avg', 'Needs improvement'), SLOW: t('admin.health.cwv_poor', 'Poor') }[category] || '');
const scoreTone = (score) => (score >= 90 ? 'success' : score >= 50 ? 'warning' : 'danger');

function PageSpeedPanel({ pagespeed }) {
    const report = pagespeed?.report;
    if (!pagespeed?.enabled) {
        return (
            <Card className="mb-4">
                <p className="font-semibold">{t('admin.health.pagespeed_title', 'Google speed scores')}</p>
                <p className={ui.muted}>{t('admin.health.pagespeed_off', 'Turn on Google PageSpeed Insights in Store health → Settings to get Google\'s mobile speed score and real-visitor Core Web Vitals (LCP, INP, CLS) with each scan.')}</p>
            </Card>
        );
    }
    if (!report) {
        return <Card className="mb-4"><p className={ui.muted}>{t('admin.health.pagespeed_pending', 'Google speed scores appear after the next scan.')}</p></Card>;
    }
    return (
        <Card className="mb-4 space-y-3">
            <div>
                <p className="font-semibold">{t('admin.health.pagespeed_title', 'Google speed scores')}</p>
                <p className={ui.muted}>{t('admin.health.pagespeed_source', 'Measured by Google PageSpeed Insights on a simulated phone. Real-visitor numbers come from the Chrome UX Report when your shop has enough traffic.')}</p>
            </div>
            {!report.measured ? <p role="alert">{report.reason}</p> : null}
            {(report.pages || []).map((page) => (
                <div key={page.url} className="rounded-lg border border-slate-200 p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <a href={page.url} target="_blank" rel="noreferrer" className="font-medium">{page.label}</a>
                        {page.score != null ? <Badge tone={scoreTone(page.score)}>{t('admin.health.pagespeed_score', 'Mobile score')} {page.score}/100</Badge> : null}
                    </div>
                    {page.error ? <p className={ui.muted}>{page.error}</p> : null}
                    {page.score != null ? (
                        <p className={ui.muted}>{t('admin.health.pagespeed_lab', 'Test load')}: LCP {fmtSeconds(page.lab?.lcp_ms)} · {t('admin.health.pagespeed_tbt', 'blocking time')} {page.lab?.tbt_ms ?? '—'} ms · CLS {page.lab?.cls ?? '—'}</p>
                    ) : null}
                    {page.field ? (
                        <div className="mt-2 flex flex-wrap gap-2">
                            <span className={ui.muted}>{page.field.origin_fallback ? t('admin.health.cwv_site', 'Real visitors (whole site)') : t('admin.health.cwv_page', 'Real visitors (this page)')}:</span>
                            {page.field.lcp_ms ? <Badge tone={vitalTone(page.field.lcp_ms.category)}>LCP {fmtSeconds(page.field.lcp_ms.value)} {vitalLabel(page.field.lcp_ms.category)}</Badge> : null}
                            {page.field.inp_ms ? <Badge tone={vitalTone(page.field.inp_ms.category)}>INP {page.field.inp_ms.value} ms {vitalLabel(page.field.inp_ms.category)}</Badge> : null}
                            {page.field.cls ? <Badge tone={vitalTone(page.field.cls.category)}>CLS {page.field.cls.value} {vitalLabel(page.field.cls.category)}</Badge> : null}
                        </div>
                    ) : page.score != null ? <p className={ui.muted}>{t('admin.health.cwv_none', 'Not enough Chrome visitors yet for real-visitor Core Web Vitals.')}</p> : null}
                    {page.score != null ? <a className="text-sm underline" href={`https://pagespeed.web.dev/analysis?url=${encodeURIComponent(page.url)}`} target="_blank" rel="noreferrer">{t('admin.health.pagespeed_full', 'Full report on PageSpeed Insights')}</a> : null}
                </div>
            ))}
        </Card>
    );
}

function ExposedFilesPanel({ report }) {
    const exposed = report?.exposed || [];
    return (
        <Card className="mb-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p className="font-semibold">{t('admin.health.exposed_title', 'Private files over HTTP')}</p>
                    <p className={ui.muted}>{t('admin.health.exposed_hint', 'Checks that /.env, error logs and the install draft cannot be downloaded from the shop URL.')}</p>
                </div>
                <Button type="button" variant="secondary" onClick={() => router.post('/admin/health/exposed-files-check', {}, { preserveScroll: true })}>{t('admin.health.exposed_run', 'Check now')}</Button>
            </div>
            {report?.checked_at ? (
                exposed.length ? (
                    <div className="mt-3" role="alert">
                        <Badge tone="danger">{t('admin.health.exposed_bad', 'Exposed')}</Badge>
                        <ul className="mt-2 list-disc pl-5">{exposed.map((label) => <li key={label}>{label}</li>)}</ul>
                        <p className="mt-2">{report.fix}</p>
                    </div>
                ) : (
                    <p className="mt-3"><Badge tone="success">{t('admin.health.exposed_ok', 'Not exposed')}</Badge> <span className={ui.muted}>{report.checked_at}</span></p>
                )
            ) : <p className={cx('mt-3', ui.muted)}>{t('admin.health.exposed_never', 'Not checked yet.')}</p>}
        </Card>
    );
}

export function Technical({ category, issues, exposedFiles }) {
    return <CategoryView title={t('admin.health.tech_center', 'Technical')} hint={t('admin.health.tech_hint', 'HTTPS, sitemap, robots, mail, payments and configuration.')} category={category} issues={issues} extra={<ExposedFilesPanel report={exposedFiles} />} />;
}

export function Cleanup({ category, issues }) {
    return <CategoryView title={t('admin.health.cleanup_center', 'Store Cleanup')} hint={t('admin.health.cleanup_hint', 'Review unused or stale data before deleting. Never blind-delete.')} category={category} issues={issues} />;
}

export default function ContentPage(props) {
    return <Content {...props} />;
}
