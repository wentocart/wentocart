import { useState } from 'react';
import { router } from '@inertiajs/react';
import Layout from '../../Layout';
import { Button, Input, PageHeader, ui } from '../../../ui';
import { t } from '../../../ui';

export default function MassEdit({ products, filters }) {
    const [rows, setRows] = useState(() =>
        (products?.data || []).map((p) => ({ ...p, _dirty: false }))
    );
    const [q, setQ] = useState(filters?.q || '');
    const [saving, setSaving] = useState(false);
    const [notice, setNotice] = useState('');

    const updateCell = (id, key, value) => {
        setRows((prev) =>
            prev.map((r) => (r.id === id ? { ...r, [key]: value, _dirty: true } : r))
        );
    };

    const dirtyRows = rows.filter((r) => r._dirty);

    const saveAll = async () => {
        if (dirtyRows.length === 0) return;
        setSaving(true);
        setNotice('');
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch('/admin/catalog/products/mass-edit', {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    Accept: 'application/json',
                },
                body: JSON.stringify({
                    rows: dirtyRows.map(({ _dirty, ...rest }) => rest),
                }),
            });
            const json = await res.json();
            if (res.ok) {
                setRows((prev) => prev.map((r) => ({ ...r, _dirty: false })));
                setNotice(json.message || 'Changes saved.');
            } else {
                setNotice(json.message || 'Save failed.');
            }
        } finally {
            setSaving(false);
        }
    };

    const search = (e) => {
        e.preventDefault();
        router.get('/admin/catalog/products/mass-edit', { q }, { preserveState: false });
    };

    return (
        <Layout>
            <PageHeader
                title={t('admin.products.mass_product_editor', 'Mass product editor')}
                crumbs={[
                    { href: '/admin', label: 'Dashboard' },
                    { href: '/admin/catalog/products', label: 'Products' },
                    { label: 'Mass edit' },
                ]}
                actions={(
                    <div className={ui.toolbar}>
                        <Button type="button" variant="secondary" href="/admin/catalog/products">
                            Back to products
                        </Button>
                        <Button type="button" onClick={saveAll} disabled={dirtyRows.length === 0 || saving} busy={saving}>
                            Save changes ({dirtyRows.length})
                        </Button>
                    </div>
                )}
                className="mb-6"
            />
            {notice && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                    {notice}
                </div>
            )}
            <form onSubmit={search} className="mb-4 flex gap-2">
                <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('admin.products.filter_by_sku_or_product_name', 'Filter by SKU or product name...')} />
                <Button type="submit" variant="secondary">{t('admin.search_shortcut.open', 'Search')}</Button>
            </form>
            <div className={ui.sectionCard + ' overflow-x-auto'}>
                <table className="min-w-full text-sm">
                    <thead>
                        <tr className="border-b text-left text-xs uppercase text-slate-500">
                            <th className="p-2">ID</th>
                            <th className="p-2">SKU</th>
                            <th className="p-2">{t('admin.common.name', 'Name')}</th>
                            <th className="p-2">{t('admin.orders.price', 'Price')}</th>
                            <th className="p-2">{t('admin.theme_settings.show_compare', 'Compare')}</th>
                            <th className="p-2">{t('admin.products.cost', 'Cost')}</th>
                            <th className="p-2">{t('admin.purchase_orders.stock', 'Stock')}</th>
                            <th className="p-2">{t('admin.common.enabled', 'Enabled')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.id} className={r._dirty ? 'bg-amber-50/70 border-b' : 'border-b'}>
                                <td className="p-2 font-mono text-xs text-slate-500">{r.id}</td>
                                <td className="p-2"><input className="w-32 rounded border px-2 py-1" value={r.sku || ''} onChange={(e) => updateCell(r.id, 'sku', e.target.value)} /></td>
                                <td className="p-2"><input className="w-56 rounded border px-2 py-1" value={r.name || ''} onChange={(e) => updateCell(r.id, 'name', e.target.value)} /></td>
                                <td className="p-2"><input type="number" step="0.01" className="w-24 rounded border px-2 py-1" value={r.price} onChange={(e) => updateCell(r.id, 'price', parseFloat(e.target.value || '0'))} /></td>
                                <td className="p-2"><input type="number" step="0.01" className="w-24 rounded border px-2 py-1" value={r.compare_price ?? ''} onChange={(e) => updateCell(r.id, 'compare_price', e.target.value === '' ? null : parseFloat(e.target.value))} /></td>
                                <td className="p-2"><input type="number" step="0.01" className="w-24 rounded border px-2 py-1" value={r.cost_price ?? ''} onChange={(e) => updateCell(r.id, 'cost_price', e.target.value === '' ? null : parseFloat(e.target.value))} /></td>
                                <td className="p-2"><input type="number" className="w-20 rounded border px-2 py-1" value={r.stock_qty} onChange={(e) => updateCell(r.id, 'stock_qty', parseInt(e.target.value || '0', 10))} /></td>
                                <td className="p-2"><input type="checkbox" checked={!!r.is_enabled} onChange={(e) => updateCell(r.id, 'is_enabled', e.target.checked)} /></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </Layout>
    );
}
