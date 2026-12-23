import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Button, Card, Icon, cx, t } from '../../ui';

const MISSING_LABELS = {
    name: () => t('admin.launch.missing_name', 'shop name'),
    email: () => t('admin.launch.missing_email', 'contact email'),
    address: () => t('admin.launch.missing_address', 'address and country'),
    currency: () => t('admin.launch.missing_currency', 'default currency'),
};

function stepCopy(step) {
    const detail = step.detail || {};
    switch (step.key) {
        case 'store': {
            const missing = (detail.missing || []).map((key) => (MISSING_LABELS[key] ? MISSING_LABELS[key]() : key));
            return {
                icon: 'store',
                title: t('admin.launch.store_title', 'Add your store details'),
                text: step.done
                    ? t('admin.launch.store_done', 'Name, email, address and currency are set.')
                    : missing.length
                        ? t('admin.launch.still_missing', 'Still missing: {items}.', { items: missing.join(', ') })
                        : t('admin.launch.store_text', 'Shoppers see these on invoices, emails and your footer.'),
                action: t('admin.launch.store_action', 'Edit store details'),
            };
        }
        case 'logo':
            return {
                icon: 'photo',
                title: t('admin.launch.logo_title', 'Upload your logo'),
                text: step.done
                    ? t('admin.launch.logo_done', 'Your logo is on the storefront.')
                    : t('admin.launch.logo_text', 'Replace the starter logo so the shop looks like yours.'),
                action: t('admin.launch.logo_action', 'Upload logo'),
            };
        case 'payments':
            return {
                icon: 'card',
                title: t('admin.launch.payments_title', 'Take payments'),
                text: step.done
                    ? t('admin.launch.payments_done', 'Customers can pay at checkout.')
                    : detail.offline_only
                        ? t('admin.launch.payments_offline_only', 'Only offline payments are on. Connect Stripe or PayPal to accept cards online.')
                        : t('admin.launch.payments_text', 'Connect Stripe or PayPal so customers can pay by card.'),
                action: t('admin.launch.payments_action', 'Set up payments'),
            };
        case 'shipping':
            return {
                icon: 'truck',
                title: t('admin.launch.shipping_title', 'Set up shipping'),
                text: step.done
                    ? t('admin.launch.shipping_done', 'At least one shipping method is on.')
                    : t('admin.launch.shipping_text', 'Turn on a shipping method so orders can be delivered.'),
                action: t('admin.launch.shipping_action', 'Set up shipping'),
            };
        case 'product':
            return {
                icon: 'package',
                title: t('admin.launch.product_title', 'Add your first product'),
                text: step.done
                    ? t('admin.launch.product_done', 'You have products for sale.')
                    : detail.demo
                        ? t('admin.launch.product_demo', 'Demo products do not count. Add one of your own.')
                        : t('admin.launch.product_text', 'Add a product with a photo and a price, or import a CSV.'),
                action: t('admin.launch.product_action', 'Add products'),
            };
        case 'domain':
            return {
                icon: 'globe',
                title: t('admin.launch.domain_title', 'Use your own domain with HTTPS'),
                text: step.done
                    ? t('admin.launch.domain_done', 'Your shop runs at {url}', { url: detail.url || '' })
                    : detail.local
                        ? t('admin.launch.domain_local', 'Your shop runs at {url}. That is fine for testing; point your own domain with HTTPS here before you sell.', { url: detail.url || '' })
                        : t('admin.launch.domain_http', 'Your shop runs at {url}. Turn on HTTPS so checkout is secure.', { url: detail.url || '' }),
                action: t('admin.launch.domain_action', 'Check shop URL'),
            };
        case 'legal':
            return {
                icon: 'shield',
                title: t('admin.launch.legal_title', 'Publish terms and privacy pages'),
                text: step.done
                    ? t('admin.launch.legal_done', 'Your terms and privacy policy are published.')
                    : (detail.missing || []).length
                        ? t('admin.launch.legal_missing', 'Create and publish a Terms page and a Privacy policy page.')
                        : t('admin.launch.legal_starter', 'Your terms and privacy pages still have starter text. Replace it with your own.'),
                action: t('admin.launch.legal_action', 'Edit pages'),
            };
        case 'live':
            return {
                icon: 'rocket',
                title: t('admin.launch.live_title', 'Go live'),
                text: step.done
                    ? t('admin.launch.live_done', 'Your shop is open to shoppers.')
                    : t('admin.launch.live_text', 'Maintenance mode is on, so shoppers cannot see your shop yet.'),
                action: t('admin.launch.live_action', 'Open the shop'),
            };
        default:
            return { icon: 'check', title: step.key, text: '', action: t('admin.common.open', 'Open') };
    }
}

function setHidden(hidden, setBusy) {
    setBusy(true);
    router.post('/admin/dashboards/launch-checklist', { hidden }, {
        preserveScroll: true,
        onFinish: () => setBusy(false),
    });
}

function markStep(step, done, setBusy) {
    setBusy(step);
    router.post('/admin/dashboards/launch-checklist/steps', { step, done }, {
        preserveScroll: true,
        onFinish: () => setBusy(''),
    });
}

export function ShowLaunchChecklist({ launch }) {
    const [busy, setBusy] = useState(false);
    if (!launch || !launch.hidden || launch.complete) {
        return null;
    }

    return (
        <Button variant="secondary" icon="rocket" type="button" busy={busy} onClick={() => setHidden(false, setBusy)}>
            {t('admin.launch.show', 'Launch checklist')} ({launch.done}/{launch.total})
        </Button>
    );
}

export default function LaunchChecklist({ launch }) {
    const [busy, setBusy] = useState(false);
    const [stepBusy, setStepBusy] = useState('');
    if (!launch || launch.hidden || !launch.steps?.length) {
        return null;
    }

    if (launch.complete) {
        return (
            <Card className="mb-5 flex flex-wrap items-center gap-4">
                <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-emerald-50 text-emerald-600">
                    <Icon name="check-circle" className="h-5 w-5" />
                </span>
                <div className="min-w-0 flex-1">
                    <h2 className="text-base font-semibold text-neutral-900">{t('admin.launch.ready_title', 'Your shop is ready')}</h2>
                    <p className="text-sm text-neutral-500">{t('admin.launch.ready_text', 'Every launch step is done. Share your shop and watch the first orders come in.')}</p>
                </div>
                {launch.shop_url ? (
                    <Button variant="secondary" icon="eye" href={launch.shop_url} native target="_blank" rel="noopener noreferrer">
                        {t('admin.launch.view_shop', 'View shop')}
                    </Button>
                ) : null}
                <Button variant="ghost" type="button" busy={busy} onClick={() => setHidden(true, setBusy)}>
                    {t('admin.launch.dismiss', 'Dismiss')}
                </Button>
            </Card>
        );
    }

    const pct = Math.round((launch.done / Math.max(1, launch.total)) * 100);
    // Open steps first so the next thing to do is at the top.
    const steps = [...launch.steps].sort((a, b) => Number(a.done) - Number(b.done));

    return (
        <Card className="mb-5" aria-labelledby="launch-checklist-title">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 id="launch-checklist-title" className="text-base font-semibold text-neutral-900">
                        {t('admin.launch.title', 'Launch your shop')}
                    </h2>
                    <p className="text-sm text-neutral-500">
                        {t('admin.launch.subtitle_mark', 'A few steps to get ready for your first sale. Each one ticks itself when it is done, or mark a step done if it is fine as it is.')}
                    </p>
                </div>
                <Button variant="ghost" type="button" busy={busy} onClick={() => setHidden(true, setBusy)}>
                    {t('admin.launch.hide', 'Hide checklist')}
                </Button>
            </div>

            <div className="mt-4 flex items-center gap-3">
                <div
                    className="h-2 flex-1 overflow-hidden rounded-full bg-neutral-100"
                    role="progressbar"
                    aria-valuemin={0}
                    aria-valuemax={launch.total}
                    aria-valuenow={launch.done}
                    aria-label={t('admin.launch.progress', 'Launch progress')}
                >
                    <div className="h-full rounded-full bg-violet-600 transition-all" style={{ width: `${pct}%` }} />
                </div>
                <span className="shrink-0 text-sm font-medium text-neutral-700">
                    {t('admin.launch.progress_count', '{done} of {total} done', { done: launch.done, total: launch.total })}
                </span>
            </div>

            <ul className="mt-4 divide-y divide-neutral-100">
                {steps.map((step) => {
                    const copy = stepCopy(step);
                    return (
                        <li key={step.key} className="flex items-center gap-3 py-3">
                            <span
                                className={cx(
                                    'grid h-8 w-8 shrink-0 place-items-center rounded-full',
                                    step.done ? 'bg-emerald-50 text-emerald-600' : 'bg-violet-50 text-violet-700',
                                )}
                                aria-hidden="true"
                            >
                                <Icon name={step.done ? 'check' : copy.icon} />
                            </span>
                            <div className="min-w-0 flex-1">
                                <div className={cx('text-sm font-semibold', step.done ? 'text-neutral-500 line-through' : 'text-neutral-900')}>
                                    {copy.title}
                                    <span className="sr-only"> — {step.done ? t('admin.launch.step_done', 'done') : t('admin.launch.step_todo', 'to do')}</span>
                                </div>
                                {step.marked ? (
                                    <p className="text-xs text-neutral-500">{t('admin.launch.marked_by_you', 'Marked as done by you.')}</p>
                                ) : copy.text ? <p className="text-xs text-neutral-500 break-words">{copy.text}</p> : null}
                            </div>
                            {step.marked ? (
                                <div className="flex shrink-0 items-center gap-3">
                                    <Link href={step.href} className="text-xs font-medium text-neutral-500 hover:text-violet-700">
                                        {t('admin.launch.review', 'Review')}
                                    </Link>
                                    <button
                                        type="button"
                                        className="text-xs font-medium text-violet-700 hover:underline disabled:opacity-50"
                                        disabled={stepBusy !== ''}
                                        onClick={() => markStep(step.key, false, setStepBusy)}
                                    >
                                        {t('admin.launch.undo', 'Undo')}
                                    </button>
                                </div>
                            ) : step.done ? (
                                <Link href={step.href} className="shrink-0 text-xs font-medium text-neutral-500 hover:text-violet-700">
                                    {t('admin.launch.review', 'Review')}
                                </Link>
                            ) : (
                                <div className="flex shrink-0 flex-wrap items-center justify-end gap-2">
                                    <Button
                                        variant="ghost"
                                        type="button"
                                        busy={stepBusy === step.key}
                                        disabled={stepBusy !== '' && stepBusy !== step.key}
                                        onClick={() => markStep(step.key, true, setStepBusy)}
                                    >
                                        {t('admin.launch.mark_done', 'Mark as done')}
                                    </Button>
                                    <Button variant="secondary" href={step.href}>
                                        {copy.action}
                                    </Button>
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}
