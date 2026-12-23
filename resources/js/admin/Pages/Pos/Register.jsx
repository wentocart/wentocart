import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import Layout from '../Layout';
import { Button, Input, PageHeader, ui } from '../../ui';
import { t } from '../../ui';

const OFFLINE_QUEUE_KEY = 'wento_pos_offline_queue_v1';
const OFFLINE_CATALOG_KEY = 'wento_pos_catalog_cache_v1';

export default function Register({
    outlets: initialOutlets,
    selected_outlet_id: initialOutletId,
    session: initialSession,
    products: initialProducts,
    held_orders: initialHeld,
    currency,
}) {
    const [outlets, setOutlets] = useState(initialOutlets || []);
    const [outletId, setOutletId] = useState(initialOutletId || initialOutlets?.[0]?.id || null);
    const activeOutlet = outlets.find((o) => o.id === outletId) || outlets[0] || {};

    const [session, setSession] = useState(initialSession);
    const [openingCash, setOpeningCash] = useState('100');
    const [closingCash, setClosingCash] = useState('');
    const [showDrawerModal, setShowDrawerModal] = useState(false);
    const [movementType, setMovementType] = useState('pay_in');
    const [movementAmount, setMovementAmount] = useState('');
    const [movementReason, setMovementReason] = useState('');

    const [products, setProducts] = useState(() => {
        if (initialProducts?.length) {
            try { localStorage.setItem(OFFLINE_CATALOG_KEY, JSON.stringify(initialProducts)); } catch {}
            return initialProducts;
        }
        try { return JSON.parse(localStorage.getItem(OFFLINE_CATALOG_KEY) || '[]'); } catch { return []; }
    });
    const [q, setQ] = useState('');
    const [cart, setCart] = useState([]);
    const [heldOrders, setHeldOrders] = useState(initialHeld || []);
    const [heldOrderId, setHeldOrderId] = useState(null);

    const [customerQuery, setCustomerQuery] = useState('');
    const [customerResults, setCustomerResults] = useState([]);
    const [selectedCustomer, setSelectedCustomer] = useState(null);

    const [discountType, setDiscountType] = useState('fixed');
    const [discountAmount, setDiscountAmount] = useState('0');
    const [tenders, setTenders] = useState([{ method: 'cash', amount: '' }]);

    const [online, setOnline] = useState(typeof navigator !== 'undefined' ? navigator.onLine : true);
    const [offlineQueue, setOfflineQueue] = useState(() => {
        try { return JSON.parse(localStorage.getItem(OFFLINE_QUEUE_KEY) || '[]'); } catch { return []; }
    });
    const [receipt, setReceipt] = useState(null);
    const [recentOrders, setRecentOrders] = useState([]);
    const [activeTab, setActiveTab] = useState('register'); // register | held | orders
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    useEffect(() => {
        const onOnline = () => setOnline(true);
        const onOffline = () => setOnline(false);
        window.addEventListener('online', onOnline);
        window.addEventListener('offline', onOffline);
        return () => {
            window.removeEventListener('online', onOnline);
            window.removeEventListener('offline', onOffline);
        };
    }, []);

    useEffect(() => {
        try { localStorage.setItem(OFFLINE_QUEUE_KEY, JSON.stringify(offlineQueue)); } catch {}
    }, [offlineQueue]);

    const subtotal = cart.reduce((sum, item) => sum + item.unit_price * item.qty, 0);
    const rawDisc = parseFloat(discountAmount || '0') || 0;
    const discount = discountType === 'percent' ? subtotal * (Math.min(100, Math.max(0, rawDisc)) / 100) : Math.min(subtotal, Math.max(0, rawDisc));
    const taxable = Math.max(0, subtotal - discount);
    const taxRate = parseFloat(activeOutlet.default_tax_rate || 0) || 0;
    const taxTotal = taxable * (taxRate / 100);
    const grandTotal = taxable + taxTotal;
    const totalTendered = tenders.reduce((sum, t) => sum + (parseFloat(t.amount || '0') || 0), 0);

    const addItem = (p) => {
        setCart((prev) => {
            const found = prev.find((i) => i.product_id === p.id);
            if (found) {
                return prev.map((i) => (i.product_id === p.id ? { ...i, qty: i.qty + 1 } : i));
            }
            return [...prev, { product_id: p.id, sku: p.sku, name: p.name, unit_price: Number(p.price), qty: 1 }];
        });
    };

    const handleSearchChange = async (val) => {
        setQ(val);
        if (!online) {
            const cached = JSON.parse(localStorage.getItem(OFFLINE_CATALOG_KEY) || '[]');
            const lower = val.toLowerCase();
            setProducts(cached.filter((p) => (p.name || '').toLowerCase().includes(lower) || (p.sku || '').toLowerCase().includes(lower) || (p.barcode || '').toLowerCase().includes(lower)));
            return;
        }
        const res = await fetch(`/admin/pos/products?q=${encodeURIComponent(val)}`);
        const json = await res.json();
        setProducts(json.products || []);
    };

    const handleBarcodeEnter = (e) => {
        if (e.key !== 'Enter' || !q.trim()) return;
        e.preventDefault();
        const match = products.find((p) => (p.barcode || '').toLowerCase() === q.trim().toLowerCase() || (p.sku || '').toLowerCase() === q.trim().toLowerCase());
        if (match) {
            addItem(match);
            setQ('');
        }
    };

    const searchCustomers = async (val) => {
        setCustomerQuery(val);
        if (!val.trim() || !online) { setCustomerResults([]); return; }
        const res = await fetch(`/admin/pos/customers?q=${encodeURIComponent(val)}`);
        const json = await res.json();
        setCustomerResults(json.customers || []);
    };

    const openDrawer = async () => {
        setBusy(true);
        try {
            const res = await fetch('/admin/pos/session/open', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ outlet_id: outletId, opening_cash: parseFloat(openingCash || '0') }),
            });
            const json = await res.json();
            if (res.ok) setSession(json.session);
        } finally { setBusy(false); }
    };

    const recordMovement = async () => {
        if (!session || !movementAmount) return;
        setBusy(true);
        try {
            const res = await fetch('/admin/pos/session/movement', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ session_id: session.id, type: movementType, amount: parseFloat(movementAmount), reason: movementReason }),
            });
            const json = await res.json();
            if (res.ok) {
                setSession(json.session);
                setMovementAmount('');
                setMovementReason('');
            }
        } finally { setBusy(false); }
    };

    const closeDrawer = async () => {
        if (!session) return;
        setBusy(true);
        try {
            const res = await fetch('/admin/pos/session/close', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ session_id: session.id, closing_cash: parseFloat(closingCash || '0') }),
            });
            const json = await res.json();
            if (res.ok) {
                setNotice(`Shift closed. Expected: ${currency} ${json.session.expected_cash}, Counted: ${currency} ${json.session.closing_cash}, Variance: ${currency} ${json.session.variance}`);
                setSession(null);
                setShowDrawerModal(false);
            }
        } finally { setBusy(false); }
    };

    const parkOrder = async () => {
        if (cart.length === 0) return;
        const res = await fetch('/admin/pos/hold', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify({
                outlet_id: outletId,
                customer_id: selectedCustomer?.id || null,
                customer_name: selectedCustomer ? `${selectedCustomer.first_name} ${selectedCustomer.last_name}`.trim() : 'Walk-in',
                items: cart,
                discount_amount: discount,
            }),
        });
        const json = await res.json();
        if (res.ok && json.held_order) {
            setHeldOrders((prev) => [json.held_order, ...prev]);
            setCart([]);
            setSelectedCustomer(null);
            setNotice(`Order parked as ${json.held_order.reference}`);
        }
    };

    const resumeHeld = (h) => {
        setCart(h.items || []);
        setHeldOrderId(h.id);
        setActiveTab('register');
    };

    const completeSale = async () => {
        if (cart.length === 0) return;
        setBusy(true);
        const normalizedPayments = tenders.map((t) => ({
            method: t.method,
            amount: t.amount === '' ? grandTotal : parseFloat(t.amount || '0'),
        }));
        const payload = {
            outlet_id: outletId,
            customer_id: selectedCustomer?.id || null,
            items: cart,
            discount_amount: rawDisc,
            discount_type: discountType,
            tax_rate: taxRate,
            payments: normalizedPayments,
            held_order_id: heldOrderId,
            offline_uuid: (typeof crypto !== 'undefined' && crypto.randomUUID) ? crypto.randomUUID() : `off-${Date.now()}`,
        };

        if (!online) {
            setOfflineQueue((prev) => [...prev, payload]);
            setReceipt({
                offline: true,
                order: { number: payload.offline_uuid, grand_total: grandTotal, subtotal, discount_total: discount, tax_total: taxTotal, items: cart },
                change_due: Math.max(0, totalTendered - grandTotal),
            });
            setCart([]);
            setHeldOrderId(null);
            setBusy(false);
            return;
        }

        try {
            const res = await fetch('/admin/pos/checkout', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify(payload),
            });
            const json = await res.json();
            if (res.ok) {
                setReceipt(json);
                setCart([]);
                setHeldOrders((prev) => prev.filter((h) => h.id !== heldOrderId));
                setHeldOrderId(null);
                setSelectedCustomer(null);
                setTenders([{ method: 'cash', amount: '' }]);
            }
        } catch {
            setOfflineQueue((prev) => [...prev, payload]);
            setNotice('Network error — order saved to Offline Queue.');
        } finally {
            setBusy(false);
        }
    };

    const syncOfflineOrders = async () => {
        if (offlineQueue.length === 0 || !online) return;
        setBusy(true);
        try {
            const res = await fetch('/admin/pos/sync-offline', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ orders: offlineQueue }),
            });
            const json = await res.json();
            if (res.ok) {
                setOfflineQueue([]);
                setNotice(`Synced ${json.synced_count} offline order(s).`);
            }
        } finally { setBusy(false); }
    };

    const loadOrders = async () => {
        setActiveTab('orders');
        if (!online) return;
        const res = await fetch(`/admin/pos/orders?outlet_id=${outletId}`);
        const json = await res.json();
        setRecentOrders(json.orders || []);
    };

    return (
        <Layout>
            <PageHeader
                title={`POS Register — ${activeOutlet.name || 'Retail'}`}
                crumbs={[{ href: '/admin', label: 'Dashboard' }, { label: 'POS' }]}
                actions={(
                    <div className="flex flex-wrap items-center gap-2">
                        <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${online ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                            {online ? 'Online' : 'Offline Mode'}
                        </span>
                        {offlineQueue.length > 0 && (
                            <Button type="button" variant="secondary" onClick={syncOfflineOrders} disabled={!online || busy}>
                                Sync Offline ({offlineQueue.length})
                            </Button>
                        )}
                        <select
                            className="rounded-lg border px-2 py-1.5 text-sm"
                            value={outletId || ''}
                            onChange={(e) => router.get('/admin/pos', { outlet_id: e.target.value })}
                        >
                            {outlets.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                        </select>
                        {session && (
                            <Button type="button" variant="secondary" onClick={() => setShowDrawerModal(!showDrawerModal)}>
                                Drawer / Shift
                            </Button>
                        )}
                    </div>
                )}
                className="mb-4"
            />

            {notice && <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-900">{notice}</div>}

            {!session ? (
                <div className={ui.sectionCard + ' max-w-md'}>
                    <h2 className="mb-3 text-base font-semibold">Open Cash Drawer ({activeOutlet.name})</h2>
                    <Input type="number" step="0.01" value={openingCash} onChange={(e) => setOpeningCash(e.target.value)} placeholder={t('admin.pos.opening_cash_float', 'Opening cash float')} />
                    <div className="mt-4"><Button type="button" onClick={openDrawer} busy={busy}>{t('admin.pos.open_register', 'Open Register')}</Button></div>
                </div>
            ) : (
                <>
                    <div className="mb-4 flex gap-2">
                        <Button type="button" variant={activeTab === 'register' ? 'primary' : 'secondary'} onClick={() => setActiveTab('register')}>{t('admin.pos.register', 'Register')}</Button>
                        <Button type="button" variant={activeTab === 'held' ? 'primary' : 'secondary'} onClick={() => setActiveTab('held')}>Held Orders ({heldOrders.length})</Button>
                        <Button type="button" variant={activeTab === 'orders' ? 'primary' : 'secondary'} onClick={loadOrders}>{t('admin.pos.pos_orders_returns', 'POS Orders & Returns')}</Button>
                    </div>

                    {showDrawerModal && (
                        <div className={ui.sectionCard + ' mb-4 grid gap-4 md:grid-cols-2'}>
                            <div>
                                <h3 className="mb-2 text-sm font-semibold">{t('admin.pos.cash_in_cash_out', 'Cash In / Cash Out')}</h3>
                                <div className="flex gap-2">
                                    <select className="rounded border px-2 py-1 text-sm" value={movementType} onChange={(e) => setMovementType(e.target.value)}>
                                        <option value="pay_in">{t('admin.pos.pay_in', 'Pay In')}</option>
                                        <option value="pay_out">{t('admin.pos.pay_out', 'Pay Out')}</option>
                                        <option value="drop">{t('admin.pos.safe_drop', 'Safe Drop')}</option>
                                    </select>
                                    <Input type="number" step="0.01" value={movementAmount} onChange={(e) => setMovementAmount(e.target.value)} placeholder="Amount" />
                                    <Input value={movementReason} onChange={(e) => setMovementReason(e.target.value)} placeholder="Reason" />
                                    <Button type="button" onClick={recordMovement} busy={busy}>{t('admin.activity.record', 'Record')}</Button>
                                </div>
                            </div>
                            <div>
                                <h3 className="mb-2 text-sm font-semibold">{t('admin.pos.close_shift_reconcile', 'Close Shift & Reconcile')}</h3>
                                <div className="flex gap-2">
                                    <Input type="number" step="0.01" value={closingCash} onChange={(e) => setClosingCash(e.target.value)} placeholder={t('admin.pos.counted_drawer_cash', 'Counted drawer cash')} />
                                    <Button type="button" variant="secondary" onClick={closeDrawer} busy={busy}>{t('admin.pos.close_shift', 'Close Shift')}</Button>
                                </div>
                            </div>
                        </div>
                    )}

                    {activeTab === 'held' && (
                        <div className={ui.sectionCard + ' space-y-2'}>
                            {heldOrders.length === 0 ? <div className="text-sm text-slate-500">{t('admin.pos.no_held_orders', 'No held orders.')}</div> : heldOrders.map((h) => (
                                <div key={h.id} className="flex items-center justify-between border-b pb-2 text-sm">
                                    <div>
                                        <span className="font-semibold">{h.reference}</span> — {h.customer_name} ({(h.items || []).length} items)
                                    </div>
                                    <Button type="button" onClick={() => resumeHeld(h)}>{t('admin.subscriptions.resume', 'Resume')}</Button>
                                </div>
                            ))}
                        </div>
                    )}

                    {activeTab === 'orders' && (
                        <div className={ui.sectionCard + ' space-y-2'}>
                            {recentOrders.map((o) => (
                                <div key={o.id} className="flex items-center justify-between border-b pb-2 text-sm">
                                    <div>
                                        <span className="font-mono font-semibold">#{o.number}</span> — {o.email} — {currency} {Number(o.grand_total).toFixed(2)} ({o.payment_status})
                                    </div>
                                    <Button type="button" variant="secondary" onClick={() => setReceipt({ order: o, change_due: o.payment_details?.change_due || 0 })}>{t('admin.pos.receipt', 'Receipt')}</Button>
                                </div>
                            ))}
                        </div>
                    )}

                    {activeTab === 'register' && (
                        <div className="grid gap-6 lg:grid-cols-3">
                            <div className="lg:col-span-2">
                                <Input value={q} onChange={(e) => handleSearchChange(e.target.value)} onKeyDown={handleBarcodeEnter} placeholder={t('admin.pos.scan_barcode_sku_enter_to_add_or_search_product', 'Scan barcode / SKU (Enter to add) or search product...')} className="mb-4" />
                                <div className="grid gap-3 sm:grid-cols-3">
                                    {products.map((p) => (
                                        <button key={p.id} type="button" onClick={() => addItem(p)} className="rounded-xl border bg-white p-3 text-left hover:border-violet-500">
                                            <div className="text-xs font-mono text-slate-400">{p.sku}</div>
                                            <div className="font-medium text-slate-800">{p.name}</div>
                                            <div className="mt-1 flex justify-between text-sm">
                                                <span className="font-semibold text-violet-700">{currency} {Number(p.price).toFixed(2)}</span>
                                                <span className="text-xs text-slate-400">Qty: {p.stock_qty}</span>
                                            </div>
                                        </button>
                                    ))}
                                </div>
                            </div>

                            <div className={ui.sectionCard + ' space-y-3'}>
                                <div className="border-b pb-2">
                                    <Input value={customerQuery} onChange={(e) => searchCustomers(e.target.value)} placeholder={t('admin.pos.lookup_customer_name_email_phone', 'Lookup customer (name/email/phone)...')} />
                                    {selectedCustomer && <div className="mt-1 text-xs font-medium text-violet-700">Customer: {selectedCustomer.first_name} {selectedCustomer.last_name} ({selectedCustomer.email})</div>}
                                    {customerResults.length > 0 && (
                                        <div className="mt-1 max-h-28 overflow-y-auto rounded border bg-slate-50 text-xs">
                                            {customerResults.map((c) => (
                                                <button key={c.id} type="button" onClick={() => { setSelectedCustomer(c); setCustomerResults([]); }} className="block w-full px-2 py-1 text-left hover:bg-violet-50">
                                                    {c.first_name} {c.last_name} — {c.email}
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>

                                <div className="space-y-2 border-b pb-3">
                                    {cart.map((c, idx) => (
                                        <div key={idx} className="flex items-center justify-between text-sm">
                                            <span>{c.name} × {c.qty}</span>
                                            <div className="flex items-center gap-2">
                                                <span>{(c.unit_price * c.qty).toFixed(2)}</span>
                                                <button type="button" onClick={() => setCart((prev) => prev.filter((_, i) => i !== idx))} className="text-xs text-rose-600">×</button>
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                <div className="flex gap-2">
                                    <select className="rounded border px-2 py-1 text-xs" value={discountType} onChange={(e) => setDiscountType(e.target.value)}>
                                        <option value="fixed">Discount ({currency})</option>
                                        <option value="percent">{t('admin.pos.discount', 'Discount (%)')}</option>
                                    </select>
                                    <Input type="number" step="0.01" value={discountAmount} onChange={(e) => setDiscountAmount(e.target.value)} />
                                </div>

                                <div className="space-y-1 text-sm">
                                    <div className="flex justify-between"><span>{t('admin.orders.subtotal', 'Subtotal')}</span><span>{currency} {subtotal.toFixed(2)}</span></div>
                                    {discount > 0 && <div className="flex justify-between text-emerald-700"><span>{t('admin.orders.discount', 'Discount')}</span><span>-{currency} {discount.toFixed(2)}</span></div>}
                                    {taxTotal > 0 && <div className="flex justify-between"><span>Tax ({taxRate}%)</span><span>{currency} {taxTotal.toFixed(2)}</span></div>}
                                    <div className="flex justify-between text-base font-bold"><span>{t('admin.common.total', 'Total')}</span><span>{currency} {grandTotal.toFixed(2)}</span></div>
                                </div>

                                <div className="space-y-2 border-t pt-2">
                                    <div className="flex items-center justify-between text-xs font-semibold">
                                        <span>{t('admin.pos.split_tender_payments', 'Split / Tender Payments')}</span>
                                        <button type="button" onClick={() => setTenders((prev) => [...prev, { method: 'card', amount: '' }])} className="text-violet-700">+ Add tender</button>
                                    </div>
                                    {tenders.map((t, i) => (
                                        <div key={i} className="flex gap-2">
                                            <select className="rounded border px-2 py-1 text-xs" value={t.method} onChange={(e) => setTenders((prev) => prev.map((x, idx) => idx === i ? { ...x, method: e.target.value } : x))}>
                                                <option value="cash">{t('admin.pos.cash', 'Cash')}</option>
                                                <option value="card">{t('admin.pos.card', 'Card')}</option>
                                                <option value="store_credit">{t('admin.pos.store_credit', 'Store Credit')}</option>
                                            </select>
                                            <Input type="number" step="0.01" value={t.amount} onChange={(e) => setTenders((prev) => prev.map((x, idx) => idx === i ? { ...x, amount: e.target.value } : x))} placeholder={grandTotal.toFixed(2)} />
                                        </div>
                                    ))}
                                </div>

                                <div className="flex gap-2">
                                    <Button type="button" variant="secondary" onClick={parkOrder} disabled={cart.length === 0}>{t('admin.pos.hold', 'Hold')}</Button>
                                    <Button type="button" onClick={completeSale} disabled={cart.length === 0 || busy} busy={busy}>{t('admin.pos.complete_sale', 'Complete Sale')}</Button>
                                </div>

                                {receipt && (
                                    <div className="mt-3 rounded-lg border bg-slate-50 p-3 text-xs">
                                        <div className="font-bold">{activeOutlet.name}</div>
                                        {activeOutlet.receipt_header && <div>{activeOutlet.receipt_header}</div>}
                                        <div className="mt-1 font-mono">Order #{receipt.order?.number} {receipt.offline ? '(OFFLINE QUEUED)' : ''}</div>
                                        <div className="mt-1 font-semibold">Total: {currency} {Number(receipt.order?.grand_total || 0).toFixed(2)} | Change: {currency} {Number(receipt.change_due || 0).toFixed(2)}</div>
                                        {activeOutlet.receipt_footer && <div className="mt-1 text-slate-500">{activeOutlet.receipt_footer}</div>}
                                        <button type="button" onClick={() => window.print()} className="mt-2 rounded bg-slate-800 px-2 py-1 text-white">{t('admin.pos.print_receipt', 'Print Receipt')}</button>
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                </>
            )}
        </Layout>
    );
}
