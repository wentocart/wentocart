import { router } from '@inertiajs/react';
import { useCallback, useMemo, useState } from 'react';
import Layout from '../Layout';
import { adminUrl } from '../../webPath';
import {
    BulkActions,
    catalogBulkActionItems,
    Badge,
    Button,
    ColumnFilter,
    ColumnRangeFilter,
    GetStartedState,
    FilterReset,
    Icon,
    ListFooter,
    ListPanel,
    ListSettings,
    PageHeader,
    RowActions,
    SelectionCheckbox,
    SortHeader,
    KpiCards,
    statusCountKpis,
    StatusTabs,
    StatusToggle,
    Table,
    THead,
    Th,
    Tr,
    Td,
    useListSelection,
    ui,
    t,
} from '../../ui';

function pageTabs() {
    return [
        { key: 'all', label: t('admin.common.all', 'All') },
        { key: 'active', label: t('admin.common.active', 'Active') },
        { key: 'inactive', label: t('admin.common.inactive', 'Inactive') },
    ];
}

function cleanQuery(payload) {
    const next = { ...payload };
    Object.keys(next).forEach((key) => {
        if (next[key] === '' || next[key] == null || next[key] === 'all') {
            delete next[key];
        }
    });
    return next;
}

export default function Index({ methods, counts = {}, filters = {}, getPaid = [], applePayDomainFile = null }) {
    const rows = methods.data || [];
    const [bulkBusy, setBulkBusy] = useState(false);

    const query = useMemo(() => ({
        status: filters.status || 'all',
        q: filters.q || '',
        name: filters.name || '',
        driver: filters.driver || '',
        description: filters.description || '',
        rules: filters.rules || '',
        id_min: filters.id_min || '',
        id_max: filters.id_max || '',
        sort: filters.sort || 'name',
        dir: filters.dir === 'desc' ? 'desc' : 'asc',
    }), [filters]);

    const apply = useCallback((next) => {
        router.get('/admin/payments', cleanQuery({ ...query, ...next }), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, [query]);

    const applyColumn = useCallback((nameOrPatch, value) => {
        if (typeof nameOrPatch === 'object' && nameOrPatch !== null) {
            apply(nameOrPatch);
            return;
        }
        apply({ [nameOrPatch]: value });
    }, [apply]);

    const sortBy = useCallback((column) => {
        const dir = query.sort === column && query.dir === 'asc' ? 'desc' : 'asc';
        apply({ sort: column, dir });
    }, [apply, query.dir, query.sort]);

    const selection = useListSelection(rows, {
        canSelect: (row) => row.actions?.delete !== false,
    });

    const runBulk = useCallback((url, payload = {}) => {
        const ids = (selection.selectedIds || [])
            .map((id) => Number(id))
            .filter((id) => Number.isFinite(id) && id > 0);
        if (!ids.length || bulkBusy) {
            return;
        }
        setBulkBusy(true);
        router.post(url, { ...payload, ids }, {
            preserveScroll: true,
            onSuccess: () => selection.clear(),
            onFinish: () => setBulkBusy(false),
        });
    }, [bulkBusy, selection.clear, selection.selectedIds]);

    const exportSelected = useCallback(() => {
        const ids = (selection.selectedIds || [])
            .map((id) => Number(id))
            .filter((id) => Number.isFinite(id) && id > 0);
        if (ids.length) {
            window.location.href = adminUrl(`/admin/payments/export?ids=${encodeURIComponent(ids.join(','))}`);
        }
    }, [selection.selectedIds]);

    const tabItems = pageTabs();

    const kpis = statusCountKpis(counts, {
        total: t('admin.payments.all_methods', 'All methods'),
        active: t('admin.common.active', 'Active'),
        inactive: t('admin.common.inactive', 'Inactive'),
        rate: t('admin.common.active_rate', 'Active rate'),
    });

    return (
        <Layout>
            <PageHeader
                title={t('admin.payments.payment_methods', 'Payment methods')}
                total={methods.total}
                crumbs={[
                    { href: '/admin', label: t('admin.nav.dashboard', 'Dashboard') },
                    { label: t('admin.payments.payment_methods', 'Payment methods') },
                ]}
                actions={(
                    <div className={ui.toolbar}>
                        <Button icon="plus" href="/admin/payments/create">
                            {t('admin.common.add_new', 'Add new')}
                        </Button>
                        <ListSettings
                            listUrl="/admin/payments"
                            importUrl="/admin/payments/import"
                            importSampleUrl="/admin/payments/import/sample"
                            exportUrl="/admin/payments/export"
                            query={query}
                        />
                    </div>
                )}
            />

            <GetPaidCards items={getPaid} t={t} />
            <ApplePayDomainFile info={applePayDomainFile} t={t} />

            <KpiCards items={kpis} />

            <ListPanel
                tabs={<StatusTabs tabs={tabItems} value={query.status} onChange={(status) => apply({ status })} />}
                bulk={(
                    <BulkActions
                        count={selection.selectedCount}
                        busy={bulkBusy}
                        items={[
                            ...catalogBulkActionItems({
                                onActive: () => runBulk('/admin/payments/bulk-status', { enabled: 1 }),
                                onDeactivate: () => runBulk('/admin/payments/bulk-status', { enabled: 0 }),
                                onDuplicate: () => runBulk('/admin/payments/bulk-duplicate'),
                                onDelete: () => runBulk('/admin/payments/bulk-delete'),
                                deleteConfirm: t('admin.payments.delete_selected_payment_methods', 'Delete selected payment methods?'),
                            }),
                            {
                                key: 'export',
                                label: t('admin.common.export_selected', 'Export selected'),
                                icon: 'download',
                                onClick: exportSelected,
                            },
                        ]}
                    />
                )}
                footer={<ListFooter pagination={methods} query={query} />}
            >
                <Table>
                    <THead>
                        <tr>
                            <Th check>
                                <SelectionCheckbox
                                    checked={selection.allSelected}
                                    indeterminate={selection.someSelected}
                                    onChange={selection.toggleAll}
                                    ariaLabel={t('admin.payments.select_all_on_this_page', 'Select all on this page')}
                                />
                            </Th>
                            <SortHeader col="id" column="id" label={t('admin.common.id', 'ID')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <SortHeader column="name" label={t('admin.payments.name', 'Name')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <SortHeader column="driver" label={t('admin.payments.driver', 'Gateway / Driver')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <SortHeader column="description" label={t('admin.payments.description', 'Description')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <Th>{t('admin.payments.rules', 'Rules')}</Th>
                            <SortHeader col="status" column="is_enabled" label={t('admin.payments.status', 'Status')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <Th actions>{t('admin.common.action', 'Action')}</Th>
                        </tr>
                        <tr>
                            <Th check className={ui.thFilter} />
                            <Th className={ui.thFilterId}>
                                <ColumnRangeFilter
                                    minName="id_min"
                                    maxName="id_max"
                                    minValue={query.id_min}
                                    maxValue={query.id_max}
                                    onApply={applyColumn}
                                    compact
                                />
                            </Th>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="name" value={query.name} placeholder={t('admin.payments.enter_name', 'Enter name')} onApply={applyColumn} />
                            </Th>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="driver" value={query.driver} placeholder={t('admin.payments.enter_driver', 'Filter gateway…')} onApply={applyColumn} />
                            </Th>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="description" value={query.description} placeholder={t('admin.payments.enter_description', 'Enter description')} onApply={applyColumn} />
                            </Th>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="rules" value={query.rules} placeholder={t('admin.payments.enter_rules', 'Enter rules')} onApply={applyColumn} />
                            </Th>
                            <Th className={ui.thFilterStatus}>
                                <ColumnFilter
                                    name="status"
                                    value={query.status === 'all' ? '' : query.status}
                                    type="select"
                                    placeholder={t('admin.payments.select_status', 'Select status')}
                                    options={[
                                        { value: 'active', label: t('admin.common.active', 'Active') },
                                        { value: 'inactive', label: t('admin.common.inactive', 'Inactive') },
                                    ]}
                                    onApply={applyColumn}
                                    compact
                                />
                            </Th>
                            <Th actions className={ui.thFilter}>
                                <FilterReset query={query} href="/admin/payments" />
                            </Th>
                        </tr>
                    </THead>
                    <tbody>
                        {rows.length === 0 ? (
                            <GetStartedState
                                colSpan={8}
                                query={query}
                                clearHref="/admin/payments"
                                icon="card"
                                noResults={t('admin.payments.no_payment_methods_match', 'No payment methods match these filters.')}
                                title={t('admin.payments.empty_title', 'Choose how customers pay')}
                                text={t('admin.payments.empty_text', 'Checkout needs at least one payment method. Connect Stripe or PayPal to take cards online, or add an offline method such as bank transfer.')}
                                actions={(
                                    <>
                                        {(getPaid || []).map((item) => (
                                            <Button key={item.id} href={item.settings_url} icon="settings">
                                                {t('admin.payments.empty_setup_provider', 'Set up {provider}', { provider: item.label })}
                                            </Button>
                                        ))}
                                        <Button variant="secondary" icon="plus" href="/admin/payments/create">
                                            {t('admin.payments.add_payment_method', 'Add payment method')}
                                        </Button>
                                    </>
                                )}
                            />
                        ) : rows.map((method) => {
                            const canEdit = method.actions?.edit !== false;
                            const canDelete = method.actions?.delete !== false;

                            return (
                                <Tr key={method.id} selected={selection.isSelected(method.id)}>
                                    <Td check>
                                        {canDelete ? (
                                            <SelectionCheckbox
                                                checked={selection.isSelected(method.id)}
                                                onChange={() => selection.toggle(method.id)}
                                                ariaLabel={`Select ${method.name}`}
                                            />
                                        ) : null}
                                    </Td>
                                    <Td col="id">{method.id}</Td>
                                    <Td>
                                        <div className={ui.row}>
                                            <span className={ui.cellIcon}>
                                                <Icon name="orders" />
                                            </span>
                                            <div>
                                                <div className={ui.cellStrong}>{method.name}</div>
                                                {method.extension && !method.extension.complete ? (
                                                    <Badge tone="warning" className="mt-1">
                                                        {t('admin.payments.keys_missing', 'Needs API keys')}
                                                    </Badge>
                                                ) : null}
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        <Badge tone={method.driver === 'offline' ? 'neutral' : 'info'} className="capitalize">
                                            {method.driver || 'offline'}
                                        </Badge>
                                    </Td>
                                    <Td>
                                        <div className="max-w-xs truncate text-sm text-neutral-600">
                                            {method.description || '—'}
                                        </div>
                                    </Td>
                                    <Td>
                                        <span className="text-sm text-neutral-600">{method.rule_summary}</span>
                                    </Td>
                                    <Td col="status">
                                        <StatusToggle
                                            active={!!method.is_enabled}
                                            onToggle={() => {
                                                router.post(`/admin/payments/${method.id}/toggle`, {}, { preserveScroll: true });
                                            }}
                                        />
                                    </Td>
                                    <Td actions>
                                        <RowActions
                                            editHref={`/admin/payments/${method.id}/edit`}
                                            canEdit={canEdit}
                                            canDelete={canDelete}
                                            confirmMessage={`Delete “${method.name}”?`}
                                            onDelete={() => {
                                                router.delete(`/admin/payments/${method.id}`, { preserveScroll: true });
                                            }}
                                        />
                                    </Td>
                                </Tr>
                            );
                        })}
                    </tbody>
                </Table>
            </ListPanel>
        </Layout>
    );
}

/** Stripe and PayPal come with every shop; prompt until each one has keys and is switched on. */
function ApplePayDomainFile({ info, t }) {
    const [open, setOpen] = useState(false);
    const [content, setContent] = useState('');
    const [saving, setSaving] = useState(false);
    if (!info) {
        return null;
    }
    const save = (value) => {
        setSaving(true);
        router.post('/admin/payments/apple-pay-domain-file', { content: value }, {
            preserveScroll: true,
            onFinish: () => setSaving(false),
            onSuccess: () => { setContent(''); setOpen(false); },
        });
    };

    return (
        <div className="mb-4 rounded-xl border border-slate-200 bg-white px-4 py-3">
            <button type="button" className="flex w-full items-center justify-between text-left" onClick={() => setOpen(!open)}>
                <span className="text-sm font-medium text-slate-800">
                    {t('admin.payments.apple_pay_file_title', 'Apple Pay domain file')}
                    <span className={`ml-2 rounded-full px-2 py-0.5 text-xs ${info.saved ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                        {info.saved ? t('admin.payments.apple_pay_file_saved', 'Saved') : t('admin.payments.apple_pay_file_none', 'Not needed unless asked')}
                    </span>
                </span>
                <span className="text-xs text-slate-500">{open ? t('admin.payments.apple_pay_file_hide', 'Hide') : t('admin.payments.apple_pay_file_show', 'Show')}</span>
            </button>
            {open && (
                <div className="mt-3 space-y-2">
                    <p className="text-sm text-slate-600">
                        {t('admin.payments.apple_pay_file_help', 'Only if your payment provider asks for it: paste the contents of the apple-developer-merchantid-domain-association file. The shop then serves it at this address. It works when the shop runs at the root of its domain.')}
                    </p>
                    <code className="block break-all rounded bg-slate-50 px-2 py-1 text-xs text-slate-700">{info.url}</code>
                    <textarea
                        className="h-28 w-full rounded-lg border border-slate-300 p-2 font-mono text-xs"
                        value={content}
                        onChange={(e) => setContent(e.target.value)}
                        placeholder={t('admin.payments.apple_pay_file_placeholder', 'Paste the file contents here')}
                    />
                    <div className="flex gap-2">
                        <button type="button" disabled={saving || content.trim() === ''} onClick={() => save(content)} className="rounded-lg bg-violet-600 px-3 py-1.5 text-sm font-medium text-white disabled:opacity-50">
                            {t('admin.payments.apple_pay_file_save', 'Save file')}
                        </button>
                        {info.saved && (
                            <button type="button" disabled={saving} onClick={() => save('')} className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700">
                                {t('admin.payments.apple_pay_file_remove', 'Remove saved file')}
                            </button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

function getPaidBlurb(item, t) {
    if (item.id === 'weblytic/wtsstripe') {
        return t('admin.payments.get_paid_blurb_stripe', 'Cards, Apple Pay, Google Pay, Link, subscriptions and refunds.');
    }
    if (item.id === 'weblytic/wtspaypal') {
        return t('admin.payments.get_paid_blurb_paypal', 'PayPal, Pay Later, Venmo, cards, subscriptions and refunds.');
    }
    return item.blurb;
}

function GetPaidCards({ items, t }) {
    const pending = (items || []).filter((item) => !item.ready);
    if (pending.length === 0) {
        return null;
    }

    return (
        <section className="mb-5 rounded-2xl border border-violet-200 bg-violet-50/60 p-4 sm:p-5">
            <div className="mb-3">
                <h2 className="text-base font-semibold text-slate-900">
                    {t('admin.payments.get_paid_title', 'Start taking online payments')}
                </h2>
                <p className="mt-0.5 text-sm text-slate-600">
                    {t('admin.payments.get_paid_text', 'Stripe and PayPal are already installed. Add your keys and they appear at checkout.')}
                </p>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                {pending.map((item) => (
                    <div key={item.id} className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
                        <div className="min-w-0">
                            <div className="font-semibold text-slate-900">{item.label}</div>
                            <div className="truncate text-sm text-slate-500">{getPaidBlurb(item, t)}</div>
                        </div>
                        <div className="shrink-0 whitespace-nowrap">
                            <Button href={item.settings_url} icon="settings">
                                {t('admin.payments.get_paid_setup', 'Set up')}
                            </Button>
                        </div>
                    </div>
                ))}
            </div>
        </section>
    );
}

