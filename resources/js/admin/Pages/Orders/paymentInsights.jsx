import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Badge, Button, money, ui, t } from '../../ui';
import { confirmDialog } from '../../ui';

function authorizationLabel(status) {
    const s = String(status || '').toLowerCase();
    if (['authorized', 'authorised', 'requires_capture', 'pending_capture'].includes(s)) {
        return t('admin.orders.auth_authorized', 'Authorized — not captured');
    }
    if (s === 'captured') return t('admin.orders.auth_captured', 'Captured');
    if (s === 'voided' || s === 'canceled' || s === 'cancelled') return t('admin.orders.auth_voided', 'Voided');
    if (s === 'expired') return t('admin.orders.auth_expired', 'Authorization expired');

    return status;
}

function hasAnything(info) {
    if (!info) return false;

    return info.fee != null
        || info.net != null
        || info.refunded_amount != null
        || !!info.dispute
        || !!info.authorization_status
        || info.captured === true;
}

/**
 * Gateway facts for an order (fee, net, dispute, gateway-side refunds, authorization) and
 * Capture / Void buttons for card authorizations that were not captured at checkout.
 */
export default function PaymentInsights({ orderId, info, currency }) {
    const [busy, setBusy] = useState(null);
    if (!hasAnything(info)) {
        return null;
    }
    const cur = info.currency || currency;

    const act = async (kind) => {
        const question = kind === 'capture'
            ? t('admin.orders.capture_confirm', 'Capture this payment now? The customer’s card is charged the authorized amount.')
            : t('admin.orders.void_confirm', 'Void this authorization? The held funds are released and the order can no longer be charged.');
        if (!await confirmDialog({
            message: question,
            tone: kind === 'capture' ? 'info' : 'danger',
            confirmLabel: kind === 'capture'
                ? t('admin.orders.capture_payment', 'Capture payment')
                : t('admin.orders.void_authorization', 'Void authorization'),
        })) {
            return;
        }
        setBusy(kind);
        router.post(`/admin/orders/${orderId}/payment/${kind}`, {}, {
            preserveScroll: true,
            onFinish: () => setBusy(null),
        });
    };

    return (
        <div className="mt-4 rounded-xl border border-neutral-200 px-4 py-3 text-sm">
            <div className="mb-2 font-medium text-neutral-900">
                {t('admin.orders.gateway_details', 'Payment provider details')}
            </div>
            {info.dispute ? (
                <div className="mb-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-red-900">
                    <strong>{t('admin.orders.dispute_open', 'This payment is disputed')}</strong>
                    {info.dispute.status ? ` · ${info.dispute.status}` : ''}
                    {info.dispute.reason ? ` · ${info.dispute.reason}` : ''}
                    {info.dispute.amount != null ? ` · ${money(info.dispute.amount, cur)}` : ''}
                    <div className="mt-1 text-xs">
                        {t('admin.orders.dispute_hint', 'Respond with evidence in your payment provider’s dashboard before the deadline.')}
                    </div>
                </div>
            ) : null}
            <dl className="grid gap-x-8 gap-y-1 sm:grid-cols-2">
                {info.authorization_status || info.captured != null ? (
                    <div className="flex justify-between gap-3">
                        <dt className={ui.metaK}>{t('admin.orders.authorization', 'Authorization')}</dt>
                        <dd>
                            <Badge tone={info.authorized_open ? 'warning' : 'neutral'}>
                                {info.authorization_status
                                    ? authorizationLabel(info.authorization_status)
                                    : (info.captured ? t('admin.orders.auth_captured', 'Captured') : t('admin.orders.auth_not_captured', 'Not captured'))}
                            </Badge>
                        </dd>
                    </div>
                ) : null}
                {info.fee != null ? (
                    <div className="flex justify-between gap-3">
                        <dt className={ui.metaK}>{t('admin.orders.gateway_fee', 'Provider fee')}</dt>
                        <dd>{money(info.fee, cur)}</dd>
                    </div>
                ) : null}
                {info.net != null ? (
                    <div className="flex justify-between gap-3">
                        <dt className={ui.metaK}>{t('admin.orders.gateway_net', 'Net received')}</dt>
                        <dd className="font-medium">{money(info.net, cur)}</dd>
                    </div>
                ) : null}
                {info.refunded_amount != null ? (
                    <div className="flex justify-between gap-3">
                        <dt className={ui.metaK}>{t('admin.orders.gateway_refunded', 'Refunded at provider')}</dt>
                        <dd>{money(info.refunded_amount, cur)}</dd>
                    </div>
                ) : null}
            </dl>
            {info.authorized_open ? (
                <div className="mt-3 flex flex-wrap items-center justify-end gap-2">
                    {!info.can_capture && !info.can_void ? (
                        <span className={ui.muted}>
                            {t('admin.orders.capture_unsupported', 'Capture or void this payment in your payment provider’s dashboard.')}
                        </span>
                    ) : null}
                    {info.can_void ? (
                        <Button type="button" variant="secondary" busy={busy === 'void'} disabled={!!busy} onClick={() => act('void')}>
                            {t('admin.orders.void_authorization', 'Void')}
                        </Button>
                    ) : null}
                    {info.can_capture ? (
                        <Button type="button" busy={busy === 'capture'} disabled={!!busy} onClick={() => act('capture')}>
                            {t('admin.orders.capture_payment', 'Capture payment')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}
