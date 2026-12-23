import { useState } from 'react';
import Layout from '../Layout';
import { Button, Input, PageHeader, ui } from '../../ui';
import { t } from '../../ui';

const BLOCK_TEMPLATES = {
    hero: { title: 'New Season Collection', subtitle: 'Curated essentials for modern living.' },
    rich_text: { body: 'Write your story, lookbook copy, or product highlights here.' },
    banner_split: { heading: 'Limited Time Offer', text: 'Save up to 30% on selected items.' },
    product_grid: { title: 'Featured Picks', limit: 8 },
    faq: { items: [{ q: 'How fast is shipping?', a: 'Orders ship within 24 hours.' }] },
    video: { url: '', caption: 'Product walkthrough' },
};

export default function VisualBuilder({ pages, selected_page_id, block_types }) {
    const [pageId, setPageId] = useState(selected_page_id || pages?.[0]?.id || null);
    const activePage = (pages || []).find((p) => p.id === pageId) || pages?.[0];
    const [blocks, setBlocks] = useState(() => activePage?.blocks || []);
    const [selectedIdx, setSelectedIdx] = useState(0);
    const [viewport, setViewport] = useState('desktop');
    const [saving, setSaving] = useState(false);
    const [notice, setNotice] = useState('');

    const switchPage = (id) => {
        const nextId = Number(id);
        setPageId(nextId);
        const found = (pages || []).find((p) => p.id === nextId);
        setBlocks(found?.blocks || []);
        setSelectedIdx(0);
    };

    const addBlock = (type) => {
        const next = {
            id: `blk_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
            type,
            props: JSON.parse(JSON.stringify(BLOCK_TEMPLATES[type] || {})),
        };
        setBlocks((prev) => {
            const arr = [...prev, next];
            setSelectedIdx(arr.length - 1);
            return arr;
        });
    };

    const moveBlock = (idx, dir) => {
        setBlocks((prev) => {
            const target = idx + dir;
            if (target < 0 || target >= prev.length) return prev;
            const copy = [...prev];
            const [item] = copy.splice(idx, 1);
            copy.splice(target, 0, item);
            setSelectedIdx(target);
            return copy;
        });
    };

    const removeBlock = (idx) => {
        setBlocks((prev) => prev.filter((_, i) => i !== idx));
        setSelectedIdx(0);
    };

    const updateProp = (key, value) => {
        setBlocks((prev) => prev.map((b, i) => i === selectedIdx ? { ...b, props: { ...(b.props || {}), [key]: value } } : b));
    };

    const saveBlocks = async () => {
        if (!pageId) return;
        setSaving(true);
        setNotice('');
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch('/admin/design/visual-builder/save', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ page_id: pageId, blocks }),
            });
            if (res.ok) setNotice('Visual layout saved and storefront cache purged.');
        } finally {
            setSaving(false);
        }
    };

    const activeBlock = blocks[selectedIdx] || null;

    return (
        <Layout>
            <PageHeader
                title={t('admin.design.visual_page_block_builder', 'Visual Page & Block Builder')}
                crumbs={[{ href: '/admin', label: 'Dashboard' }, { label: 'Visual Builder' }]}
                actions={(
                    <div className="flex items-center gap-2">
                        <select className="rounded-lg border px-2 py-1.5 text-sm" value={pageId || ''} onChange={(e) => switchPage(e.target.value)}>
                            {(pages || []).map((p) => <option key={p.id} value={p.id}>{p.title}</option>)}
                        </select>
                        <Button type="button" variant={viewport === 'desktop' ? 'primary' : 'secondary'} onClick={() => setViewport('desktop')}>{t('admin.email.desktop', 'Desktop')}</Button>
                        <Button type="button" variant={viewport === 'mobile' ? 'primary' : 'secondary'} onClick={() => setViewport('mobile')}>{t('admin.email.mobile', 'Mobile')}</Button>
                        <Button type="button" onClick={saveBlocks} busy={saving}>{t('admin.design.publish_layout', 'Publish Layout')}</Button>
                    </div>
                )}
                className="mb-4"
            />
            {notice && <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-900">{notice}</div>}
            <div className="grid gap-4 lg:grid-cols-4">
                <div className={ui.sectionCard + ' space-y-2'}>
                    <h3 className="text-xs font-semibold uppercase text-slate-500">{t('admin.design.add_block', 'Add Block')}</h3>
                    {(block_types || []).map((t) => (
                        <button key={t} type="button" onClick={() => addBlock(t)} className="block w-full rounded-lg border px-3 py-2 text-left text-sm capitalize hover:border-violet-500">
                            + {t.replace('_', ' ')}
                        </button>
                    ))}
                </div>
                <div className="lg:col-span-2 flex justify-center">
                    <div className={`w-full rounded-xl border bg-white p-4 shadow-sm ${viewport === 'mobile' ? 'max-w-sm' : ''}`}>
                        {blocks.length === 0 ? (
                            <div className="py-12 text-center text-sm text-slate-400">{t('admin.design.click_a_block_on_the_left_to_start_building_this', 'Click a block on the left to start building this page.')}</div>
                        ) : blocks.map((b, idx) => (
                            <div key={b.id || idx} onClick={() => setSelectedIdx(idx)} className={`mb-3 cursor-pointer rounded-lg border p-3 ${selectedIdx === idx ? 'border-violet-600 ring-2 ring-violet-100' : 'border-slate-200'}`}>
                                <div className="mb-2 flex items-center justify-between text-xs text-slate-500">
                                    <span className="font-semibold uppercase">{b.type}</span>
                                    <div className="flex gap-1">
                                        <button type="button" onClick={(e) => { e.stopPropagation(); moveBlock(idx, -1); }}>↑</button>
                                        <button type="button" onClick={(e) => { e.stopPropagation(); moveBlock(idx, 1); }}>↓</button>
                                        <button type="button" onClick={(e) => { e.stopPropagation(); removeBlock(idx); }} className="text-rose-600">×</button>
                                    </div>
                                </div>
                                {b.type === 'hero' && <div className="rounded bg-slate-900 p-4 text-white"><div className="text-lg font-bold">{b.props?.title}</div><div className="text-xs opacity-80">{b.props?.subtitle}</div></div>}
                                {b.type === 'rich_text' && <p className="text-sm text-slate-700">{b.props?.body}</p>}
                                {b.type === 'banner_split' && <div className="rounded bg-violet-50 p-3"><div className="font-semibold">{b.props?.heading}</div><div className="text-xs">{b.props?.text}</div></div>}
                                {b.type === 'product_grid' && <div className="text-sm font-medium">{b.props?.title} ({b.props?.limit || 8} items)</div>}
                                {b.type === 'faq' && <div className="text-xs text-slate-600">FAQ Block ({(b.props?.items || []).length} questions)</div>}
                                {b.type === 'video' && <div className="text-xs text-slate-600">Video: {b.props?.caption || b.props?.url || 'Unset'}</div>}
                            </div>
                        ))}
                    </div>
                </div>
                <div className={ui.sectionCard + ' space-y-3'}>
                    <h3 className="text-xs font-semibold uppercase text-slate-500">{t('admin.design.block_properties', 'Block Properties')}</h3>
                    {!activeBlock ? (
                        <div className="text-xs text-slate-400">{t('admin.design.select_a_block_to_edit', 'Select a block to edit.')}</div>
                    ) : Object.entries(activeBlock.props || {}).map(([k, v]) => (
                        typeof v === 'string' || typeof v === 'number' ? (
                            <div key={k}>
                                <label className="mb-1 block text-xs font-medium capitalize text-slate-600">{k}</label>
                                <Input value={v} onChange={(e) => updateProp(k, e.target.value)} />
                            </div>
                        ) : null
                    ))}
                </div>
            </div>
        </Layout>
    );
}
