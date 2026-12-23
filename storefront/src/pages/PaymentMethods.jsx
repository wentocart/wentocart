import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../api.js';
import { EmptyState, PageSkeleton } from '../components/Feedback.jsx';
import { Icon } from '../components/Icons.jsx';
import { t } from '../i18n.js';

function errorMessage(error, fallback) {
    return error?.response?.data?.message || fallback;
}

function subscriptionsLine(count) {
    if (!count) return null;
    if (count === 1) {
        return t('storefront.payment_methods.used_for_one', 'Used for 1 subscription');
    }

    return t('storefront.payment_methods.used_for_many', 'Used for :count subscriptions').replace(':count', String(count));
}

export default function PaymentMethods() {
    const [rows, setRows] = useState(null);
    const [busyId, setBusyId] = useState(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    const load = useCallback(() => {
        api.get('/account/payment-methods')
            .then((r) => setRows(r.data.payment_methods || []))
            .catch(() => setRows([]));
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    const makeDefault = async (row) => {
        setBusyId(row.id);
        setError('');
        setNotice('');
        try {
            const r = await api.post(`/account/payment-methods/${row.id}/default`);
            setRows(r.data.payment_methods || []);
            setNotice(t('storefront.payment_methods.default_saved', 'Default payment method updated.'));
        } catch (e) {
            setError(errorMessage(e, t('storefront.payment_methods.default_failed', 'Could not change the default payment method.')));
        } finally {
            setBusyId(null);
        }
    };

    const remove = async (row) => {
        if (!window.confirm(t('storefront.payment_methods.remove_confirm', 'Remove this payment method?'))) {
            return;
        }
        setBusyId(row.id);
        setError('');
        setNotice('');
        try {
            let r;
            try {
                r = await api.delete(`/account/payment-methods/${row.id}`);
            } catch (e) {
                if (e?.response?.status !== 409 || !e.response.data?.needs_confirmation) {
                    throw e;
                }
                const ok = window.confirm(t(
                    'storefront.payment_methods.remove_last_confirm',
                    'This is the only payment method for an active subscription. If you remove it, we will email you a payment link at each renewal instead. Remove it anyway?',
                ));
                if (!ok) {
                    return;
                }
                r = await api.delete(`/account/payment-methods/${row.id}`, { params: { confirm: 1 } });
            }
            setRows(r.data.payment_methods || []);
            setNotice(t('storefront.payment_methods.removed', 'Payment method removed.'));
        } catch (e) {
            setError(errorMessage(e, t('storefront.payment_methods.remove_failed', 'Could not remove the payment method.')));
        } finally {
            setBusyId(null);
        }
    };

    if (rows === null) {
        return <PageSkeleton />;
    }

    return (
        <div className="shop-addresses shop-payment-methods">
            <header className="shop-addresses-head">
                <div>
                    <h1>{t('storefront.account.payment_methods', 'Payment methods')}</h1>
                    <p>
                        {t(
                            'storefront.payment_methods.body',
                            'Cards and wallets saved when you started a subscription. Renewals are charged to your default method for that payment provider.',
                        )}
                    </p>
                </div>
            </header>

            {error ? <p className="shop-notice shop-notice--error" role="alert">{error}</p> : null}
            {notice ? <p className="shop-notice" role="status">{notice}</p> : null}

            {rows.length === 0 ? (
                <div className="shop-addresses-empty">
                    <EmptyState
                        className="shop-addresses-empty-flat"
                        title={t('storefront.payment_methods.empty', 'No saved payment methods')}
                        body={t(
                            'storefront.payment_methods.empty_body',
                            'When you buy a subscription, the card or wallet you pay with is kept here for renewals. Without one, we email you a payment link each period.',
                        )}
                        action={(
                            <Link to="/account/subscriptions" className="shop-btn shop-btn-primary">
                                {t('storefront.account.subscriptions', 'Subscriptions')}
                            </Link>
                        )}
                    />
                </div>
            ) : (
                <div className="shop-addresses-grid">
                    {rows.map((row) => {
                        const busy = busyId === row.id;
                        const used = subscriptionsLine(row.subscriptions);

                        return (
                            <article
                                key={row.id}
                                className={`shop-address-card${row.is_default ? ' is-default' : ''}${busy ? ' is-busy' : ''}`}
                            >
                                <div className="shop-address-card-top">
                                    <div className="shop-address-badges">
                                        {row.is_default ? (
                                            <span className="shop-address-badge is-ship">
                                                <Icon name="star" className="h-3.5 w-3.5" />
                                                {t('storefront.payment_methods.default', 'Default')}
                                            </span>
                                        ) : null}
                                        {row.is_expired ? (
                                            <span className="shop-address-badge is-bill">
                                                {t('storefront.payment_methods.expired', 'Expired')}
                                            </span>
                                        ) : null}
                                    </div>
                                    <button
                                        type="button"
                                        className={`shop-address-star${row.is_default ? ' is-on' : ''}`}
                                        title={t('storefront.payment_methods.set_default', 'Set as default')}
                                        disabled={busy || row.is_default || row.is_expired}
                                        onClick={() => makeDefault(row)}
                                    >
                                        <Icon name={row.is_default ? 'star' : 'starOutline'} className="h-4 w-4" />
                                    </button>
                                </div>

                                <div className="shop-address-card-body">
                                    <span className="shop-address-type">
                                        <Icon name="card" className="h-5 w-5" />
                                    </span>
                                    <div>
                                        <h2>{row.label}</h2>
                                        {row.expiry ? (
                                            <p>
                                                {row.is_expired
                                                    ? t('storefront.payment_methods.expired_on', 'Expired :date').replace(':date', row.expiry)
                                                    : t('storefront.payment_methods.expires', 'Expires :date').replace(':date', row.expiry)}
                                            </p>
                                        ) : null}
                                        {used ? <p>{used}</p> : null}
                                        {row.pending_action_url ? (
                                            <p className="shop-notice shop-notice--error">
                                                {t('storefront.payment_methods.action_needed', 'Action needed — confirm your payment')}
                                                {' '}
                                                <a href={row.pending_action_url} rel="noopener noreferrer">
                                                    {t('storefront.payment_methods.confirm_now', 'Confirm now')}
                                                </a>
                                            </p>
                                        ) : null}
                                    </div>
                                </div>

                                <div className="shop-address-card-actions">
                                    {!row.is_default && !row.is_expired ? (
                                        <button type="button" disabled={busy} onClick={() => makeDefault(row)}>
                                            <Icon name="star" className="h-3.5 w-3.5" />
                                            {t('storefront.payment_methods.set_default', 'Set as default')}
                                        </button>
                                    ) : null}
                                    <button type="button" disabled={busy} onClick={() => remove(row)}>
                                        <Icon name="trash" className="h-3.5 w-3.5" />
                                        {t('storefront.payment_methods.remove', 'Remove')}
                                    </button>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
