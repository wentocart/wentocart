import { router } from '@inertiajs/react';
import { useState } from 'react';
import Layout from '../Layout';
import { Badge, Button, Card, Input, PageHeader, ui, t } from '../../ui';
import HealthShell from './HealthShell';

const cut = (text, max) => (text && text.length > max ? `${text.slice(0, max - 1).trimEnd()}…` : text);

const checkTone = { ok: 'success', warn: 'warning', bad: 'danger', info: 'info' };
const checkLabel = {
    ok: () => t('admin.health.check_ok', 'OK'),
    warn: () => t('admin.health.check_warn', 'Improve'),
    bad: () => t('admin.health.check_bad', 'Problem'),
    info: () => t('admin.health.check_info', 'Note'),
};

function Breadcrumb({ url }) {
    try {
        const u = new URL(url);
        const parts = u.pathname.split('/').filter(Boolean);
        return <span>{u.host}{parts.length ? ` › ${parts.join(' › ')}` : ''}</span>;
    } catch {
        return <span>{url}</span>;
    }
}

function GooglePreview({ page }) {
    return (
        <div className="max-w-[600px] rounded-lg border border-slate-200 bg-white p-4" style={{ fontFamily: 'Arial, sans-serif' }}>
            <p className="truncate text-sm text-slate-700"><Breadcrumb url={page.url} /></p>
            <p className="mt-1 text-xl leading-snug" style={{ color: '#1a0dab' }}>{cut(page.title, 60) || t('admin.health.preview_no_title', '(no title)')}</p>
            <p className="mt-1 text-sm leading-relaxed" style={{ color: '#4d5156' }}>{cut(page.description, 158) || t('admin.health.preview_no_desc', 'No description: Google picks text from the page.')}</p>
        </div>
    );
}

function SocialPreview({ social }) {
    return (
        <div className="max-w-[500px] overflow-hidden rounded-lg border border-slate-200 bg-white">
            {social.image ? (
                <img src={social.image} alt="" className="aspect-[1.91/1] w-full object-cover" />
            ) : (
                <div className="flex aspect-[1.91/1] w-full items-center justify-center bg-slate-100 text-sm text-slate-500">{t('admin.health.preview_no_image', 'No share image')}</div>
            )}
            <div className="border-t border-slate-200 bg-slate-50 px-3 py-2">
                <p className="truncate text-xs text-slate-500">{social.site}</p>
                <p className="truncate font-semibold text-slate-900">{social.title || t('admin.health.preview_no_title', '(no title)')}</p>
                <p className="line-clamp-2 text-sm text-slate-600">{social.description}</p>
            </div>
        </div>
    );
}

export default function PageInspector({ q = '', page, error }) {
    const [value, setValue] = useState(q);

    return (
        <Layout>
            <HealthShell>
                <PageHeader
                    title={t('admin.health.inspector', 'Page Inspector')}
                    description={t('admin.health.inspector_preview_hint', 'See how a page looks in Google results and when shared on Facebook, WhatsApp or LinkedIn. The page is loaded live, so this shows what visitors and search engines really get.')}
                />
                <form className="mb-4 flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); router.get('/admin/health/inspector', { q: value }); }}>
                    <Input className="min-w-[320px] flex-1" value={value} onChange={(e) => setValue(e.target.value)} placeholder={t('admin.health.inspector_placeholder_url', 'Product ID, SKU or page address (for example /1-electronics)')} />
                    <Button type="submit">{t('admin.health.analyze', 'Analyze')}</Button>
                </form>
                {error ? <Card className="mb-4"><p role="alert">{error}</p></Card> : null}
                {page ? (
                    <div className="space-y-4">
                        <div className="grid gap-4 lg:grid-cols-2">
                            <Card className="space-y-2">
                                <h3 className={ui.sectionTitle}>{t('admin.health.preview_google', 'Google search result')}</h3>
                                <GooglePreview page={page} />
                                <p className={ui.muted}>{t('admin.health.preview_google_note', 'Google may rewrite the title or description; this is what the page asks for.')}</p>
                            </Card>
                            <Card className="space-y-2">
                                <h3 className={ui.sectionTitle}>{t('admin.health.preview_social', 'Shared on social media')}</h3>
                                <SocialPreview social={page.social} />
                            </Card>
                        </div>
                        <Card className="space-y-2">
                            <h3 className={ui.sectionTitle}>{t('admin.health.preview_checks', 'Checks')}</h3>
                            <ul className="space-y-2">
                                {page.checks.map((check) => (
                                    <li key={check.text} className="flex items-start gap-2">
                                        <Badge tone={checkTone[check.level]}>{checkLabel[check.level]()}</Badge>
                                        <span>{check.text}</span>
                                    </li>
                                ))}
                            </ul>
                            <div className="flex flex-wrap gap-2 pt-2">
                                <Button href={page.url} target="_blank" rel="noreferrer" variant="secondary">{t('admin.health.preview_open', 'Open page')}</Button>
                                {page.edit_href ? <Button href={page.edit_href} variant="secondary">{t('admin.health.open_resource', 'Open in admin')}</Button> : null}
                            </div>
                        </Card>
                    </div>
                ) : !error ? (
                    <Card><p className={ui.muted}>{t('admin.health.inspector_empty_url', 'Enter a product ID, SKU or any page address of your shop.')}</p></Card>
                ) : null}
            </HealthShell>
        </Layout>
    );
}
