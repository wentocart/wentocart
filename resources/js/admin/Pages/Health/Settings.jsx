import { useForm } from '@inertiajs/react';
import Layout from '../Layout';
import { Button, Card, Checkbox, Input, PageHeader, Select, ui, t } from '../../ui';
import HealthShell from './HealthShell';

export default function Settings({ settings = {}, pagespeedKeySet = false }) {
    const form = useForm({
        enabled: settings.enabled ?? true,
        scan_schedule: settings.scan_schedule || 'weekly',
        notify_critical: settings.notify_critical ?? true,
        notify_score_drop: settings.notify_score_drop ?? true,
        ai_enabled: settings.ai_enabled ?? true,
        ai_require_approval: settings.ai_require_approval ?? true,
        ai_tone: settings.ai_tone || 'professional',
        images_auto_webp: settings.images_auto_webp ?? true,
        images_keep_original: settings.images_keep_original ?? true,
        images_max_edge: settings.images_max_edge || 2048,
        retention_days: settings.retention_days || 90,
        pagespeed_enabled: settings.pagespeed_enabled ?? false,
        pagespeed_api_key: '',
        pagespeed_api_key_clear: false,
    });

    return (
        <Layout>
            <HealthShell>
                <PageHeader title={t('admin.health.settings', 'Settings')} description={t('admin.health.settings_hint', 'Schedule, notifications, AI approval, and image optimization defaults.')} />
                <form onSubmit={(e) => { e.preventDefault(); form.put('/admin/health/settings'); }} className="space-y-4">
                    <Card className="space-y-3">
                        <Checkbox checked={!!form.data.enabled} onChange={(e) => form.setData('enabled', e.target.checked)} label={t('admin.health.enable', 'Enable Store Health')} />
                        <div>
                            <label className={ui.label}>{t('admin.health.scan_schedule', 'Scan schedule')}</label>
                            <Select value={form.data.scan_schedule} onChange={(e) => form.setData('scan_schedule', e.target.value)}>
                                <option value="manual">Manual</option>
                                <option value="daily">Daily</option>
                                <option value="weekly">Weekly</option>
                                <option value="monthly">Monthly</option>
                            </Select>
                        </div>
                        <Checkbox checked={!!form.data.notify_critical} onChange={(e) => form.setData('notify_critical', e.target.checked)} label={t('admin.health.notify_critical_email', 'Email me when a new critical issue appears')} />
                        <Checkbox checked={!!form.data.notify_score_drop} onChange={(e) => form.setData('notify_score_drop', e.target.checked)} label={t('admin.health.notify_drop_email', 'Email me when the score drops by 5 points or more')} />
                    </Card>
                    <Card className="space-y-3">
                        <h3 className={ui.sectionTitle}>{t('admin.health.pagespeed_settings', 'Google speed scores')}</h3>
                        <Checkbox checked={!!form.data.pagespeed_enabled} onChange={(e) => form.setData('pagespeed_enabled', e.target.checked)} label={t('admin.health.pagespeed_enable', 'Measure the home and product page with Google PageSpeed Insights during each scan')} />
                        <p className={ui.muted}>{t('admin.health.pagespeed_privacy', 'Free Google service. Only the page addresses are sent to Google, and Google loads them like a visitor. It works only when your shop is reachable on the internet, not on localhost. A scan takes up to a minute longer.')}</p>
                        <div>
                            <label className={ui.label}>{t('admin.health.pagespeed_key', 'PageSpeed API key (optional)')}</label>
                            <Input value={form.data.pagespeed_api_key} autoComplete="off" placeholder={pagespeedKeySet ? t('admin.health.pagespeed_key_saved', 'Saved. Leave empty to keep it.') : 'AIza…'} onChange={(e) => form.setData('pagespeed_api_key', e.target.value)} />
                            <p className={ui.muted}>{t('admin.health.pagespeed_key_hint', 'Without a key Google may refuse checks when it is busy. A free key from Google Cloud (PageSpeed Insights API) avoids that.')}</p>
                            {pagespeedKeySet ? <Checkbox checked={!!form.data.pagespeed_api_key_clear} onChange={(e) => form.setData('pagespeed_api_key_clear', e.target.checked)} label={t('admin.health.pagespeed_key_clear', 'Remove the saved key')} /> : null}
                            {form.errors.pagespeed_api_key ? <p className="text-sm text-red-600">{form.errors.pagespeed_api_key}</p> : null}
                        </div>
                    </Card>
                    <Card className="space-y-3">
                        <h3 className={ui.sectionTitle}>{t('admin.health.ai_settings', 'AI settings')}</h3>
                        <Checkbox checked={!!form.data.ai_enabled} onChange={(e) => form.setData('ai_enabled', e.target.checked)} label={t('admin.health.ai_enable', 'Enable AI suggestions')} />
                        <Checkbox checked={!!form.data.ai_require_approval} onChange={(e) => form.setData('ai_require_approval', e.target.checked)} label={t('admin.health.ai_approval', 'Require approval before applying AI')} />
                        <div>
                            <label className={ui.label}>{t('admin.health.ai_tone', 'Default tone')}</label>
                            <Input value={form.data.ai_tone} onChange={(e) => form.setData('ai_tone', e.target.value)} />
                        </div>
                    </Card>
                    <Card className="space-y-3">
                        <h3 className={ui.sectionTitle}>{t('admin.health.image_settings', 'Image optimization')}</h3>
                        <Checkbox checked={!!form.data.images_auto_webp} onChange={(e) => form.setData('images_auto_webp', e.target.checked)} label={t('admin.health.auto_webp', 'Prefer WebP output')} />
                        <Checkbox checked={!!form.data.images_keep_original} onChange={(e) => form.setData('images_keep_original', e.target.checked)} label={t('admin.health.keep_original', 'Keep originals when optimizing')} />
                        <div>
                            <label className={ui.label}>{t('admin.health.max_edge', 'Max edge (px)')}</label>
                            <Input type="number" value={form.data.images_max_edge} onChange={(e) => form.setData('images_max_edge', e.target.value)} />
                        </div>
                    </Card>
                    <Button type="submit" icon="check" busy={form.processing}>{t('admin.common.save', 'Save')}</Button>
                </form>
            </HealthShell>
        </Layout>
    );
}
