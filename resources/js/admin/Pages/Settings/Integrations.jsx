import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Layout from '../Layout';
import {
    Alert,
    Badge,
    Button,
    Card,
    EmptyState,
    Field,
    FormErrors,
    Input,
    PageHeader,
    Select,
    StatusTabs,
    Table,
    THead,
    Th,
    Tr,
    Td,
    Toggle,
    confirmDialog,
    ui,
    t,
} from '../../ui';

/** The tabs of Operate → Webhooks & web services; this page is the "Admin API" one. */
export function opsTabsFor(auth) {
    const perms = auth?.admin?.permissions || [];
    const isSuper = Boolean(auth?.admin?.is_super);
    const has = (p) => isSuper || perms.includes(p);
    const tabs = [];
    if (has('ops.tools')) {
        tabs.push(
            { key: 'webhooks', label: t('admin.ops_tools.webhooks', 'Webhook Events') },
            { key: 'keys', label: t('admin.ops_tools.keys', 'Web Services') },
        );
    }
    if (has('settings.advanced')) {
        tabs.push({ key: 'admin_api', label: t('admin.ops_tools.admin_api', 'Admin API') });
    }
    if (has('ops.tools')) {
        tabs.push(
            { key: 'deliveries', label: t('admin.ops_tools.deliveries', 'Webhook Logs') },
            { key: 'docs', label: t('admin.ops_tools.docs', 'Helps') },
        );
    }

    return tabs;
}

export function goOpsTab(next) {
    if (next === 'admin_api') {
        router.visit('/admin/settings/integrations');

        return;
    }
    router.visit(`/admin/ops-tools?tab=${encodeURIComponent(next)}`);
}

export function CopyBlock({ label, value, copyKey, copied, onCopy }) {
    return (
        <div>
            {label ? <div className="mb-1 text-xs font-medium uppercase tracking-wide text-neutral-500">{label}</div> : null}
            <div className="flex items-start gap-2">
                <pre className="min-w-0 flex-1 overflow-x-auto whitespace-pre-wrap break-all rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 font-mono text-xs text-neutral-900">{value}</pre>
                <Button type="button" variant="secondary" onClick={() => onCopy(value, copyKey)}>
                    {copied === copyKey ? t('admin.common.copied', 'Copied') : t('admin.common.copy', 'Copy')}
                </Button>
            </div>
        </div>
    );
}

/** Shown and copied as a generic address: the developer puts in their shop's own. */
export const EXAMPLE_BASE = 'https://your-shop.com';

function curlFor(api, token) {
    const query = JSON.stringify({ query: '{ products(limit: 3) { id sku } }' });

    return [
        `curl -X POST "${EXAMPLE_BASE}/api/v1/console/graphql" \\`,
        `  -H "Authorization: Bearer ${token || '<id>|<token>'}" \\`,
        '  -H "Content-Type: application/json" \\',
        '  -H "Accept: application/json" \\',
        `  -d '${query}'`,
    ].join('\n');
}

function accessLabel(mode) {
    return mode === 'all'
        ? t('admin.integrations.access_frozen', 'Fixed: your permissions when it was made')
        : t('admin.integrations.access_role', 'Follows your role');
}

export default function Integrations({ moduleEnabled, tokens = [], loadError = null, newToken = null, api = {}, owner = {} }) {
    const { props } = usePage();
    const errors = props?.errors || {};
    const [copied, setCopied] = useState(null);
    const [editingId, setEditingId] = useState(null);
    const [showAdvanced, setShowAdvanced] = useState(false);

    const createForm = useForm({
        name: '',
        allowed_ips: '',
        rate_limit_per_minute: '',
        rate_limit_per_day: '',
        permission_mode: 'same_as_web',
        never_expires: false,
    });

    const editForm = useForm({
        allowed_ips: '',
        rate_limit_per_minute: '',
        rate_limit_per_day: '',
    });

    const copy = async (value, key) => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(key);
            setTimeout(() => setCopied(null), 2000);
        } catch {
            // Clipboard is blocked outside HTTPS; the value is still selectable.
        }
    };

    const submitCreate = (e) => {
        e.preventDefault();
        createForm.post('/admin/settings/integrations', {
            preserveScroll: true,
            onSuccess: () => createForm.reset('name', 'allowed_ips', 'rate_limit_per_minute', 'rate_limit_per_day'),
        });
    };

    const startEdit = (token) => {
        setEditingId(token.id);
        editForm.setData({
            allowed_ips: Array.isArray(token.allowed_ips) ? token.allowed_ips.join(', ') : '',
            rate_limit_per_minute: token.rate_limit_per_minute || '',
            rate_limit_per_day: token.rate_limit_per_day || '',
        });
    };

    const submitEdit = (e, id) => {
        e.preventDefault();
        editForm.put(`/admin/settings/integrations/${id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingId(null),
        });
    };

    const tabs = opsTabsFor(props.auth);
    const date = (iso) => (iso ? new Date(iso).toLocaleString() : null);

    return (
        <Layout title={t('admin.integrations.title', 'Admin API')}>
            <PageHeader
                title={t('admin.integrations.page_title', 'Admin API tokens')}
                description={t('admin.integrations.subtitle', 'A token lets your own software (an ERP, a script, a migration tool) work in this admin the way you do: read and change products, orders, customers and settings, without logging in.')}
            />
            {tabs.length > 1 ? <StatusTabs className="mb-4" value="admin_api" onChange={goOpsTab} tabs={tabs} /> : null}

            <FormErrors errors={errors} />
            {loadError && <Alert type="warning" className="mb-4">{loadError}</Alert>}
            {!moduleEnabled && (
                <Alert type="warning" className="mb-4">
                    {t('admin.integrations.module_disabled', 'The Admin API is turned off for this shop (setting api.integration.enabled), so tokens cannot be created or used.')}
                </Alert>
            )}

            {newToken && (
                <Card className="mb-6 space-y-3 border-emerald-300 bg-emerald-50/70">
                    <div>
                        <h3 className="text-base font-semibold text-emerald-900">{t('admin.integrations.new_token', 'Your new token. Copy it now: it is shown only once.')}</h3>
                        <p className="text-sm text-emerald-900/80">{t('admin.integrations.new_token_hint', 'Store it like a password (in the other app\'s settings or a password manager). If it is lost, use Regenerate.')}</p>
                    </div>
                    <CopyBlock value={newToken} copyKey="token" copied={copied} onCopy={copy} />
                    <CopyBlock label={t('admin.integrations.try_it', 'Try it: this asks for 3 products and changes nothing')} value={curlFor(api, newToken)} copyKey="curl-new" copied={copied} onCopy={copy} />
                </Card>
            )}

            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <Card className="space-y-3">
                    <h3 className={ui.sectionTitle}>{t('admin.integrations.which_title', 'Which one do I need?')}</h3>
                    <div className="rounded-lg border border-violet-200 bg-violet-50/60 p-3">
                        <div className="font-medium text-neutral-900">{t('admin.integrations.which_ws', 'A partner or migration connector → Web Services key')}</div>
                        <p className="text-sm text-neutral-600">
                            {t('admin.integrations.which_ws_body', 'You tick exactly what it may touch (for example products and customers, read or write). Best for apps you did not write yourself, and for importing from PrestaShop, WooCommerce, Magento and others.')}{' '}
                            <Link href="/admin/ops-tools?tab=keys" className="text-violet-700 hover:underline">{t('admin.integrations.which_ws_link', 'Open Web Services')}</Link>
                        </p>
                    </div>
                    <div className="rounded-lg border border-neutral-200 p-3">
                        <div className="font-medium text-neutral-900">{t('admin.integrations.which_admin', 'Your own tool that needs the whole admin → Admin API token (this page)')}</div>
                        <p className="text-sm text-neutral-600">
                            {t('admin.integrations.which_admin_body', 'The token acts as you, {name}. It can do what your account can do{scope}. Every change it makes is recorded under your name in the API audit log.')
                                .replace('{name}', owner.name || t('admin.integrations.you', 'you'))
                                .replace('{scope}', owner.is_super ? t('admin.integrations.scope_super', ' — you are a super admin, so that is everything') : ` (${owner.permission_count} ${t('admin.integrations.permissions', 'permissions')})`)}
                        </p>
                    </div>
                    <p className={ui.muted}>{t('admin.integrations.which_safety', 'Rule of thumb: give each app its own token, limit it to the server\'s IP address when you can, and revoke it when the app is retired.')}</p>
                </Card>

                <Card className="space-y-3">
                    <h3 className={ui.sectionTitle}>{t('admin.integrations.dev_title', 'For developers')}</h3>
                    <dl className="grid grid-cols-[auto,1fr] gap-x-3 gap-y-1 text-sm">
                        <dt className="text-neutral-500">GraphQL</dt>
                        <dd className="break-all font-mono text-xs leading-5">{EXAMPLE_BASE}/api/v1/console/graphql</dd>
                        <dt className="text-neutral-500">REST</dt>
                        <dd className="break-all font-mono text-xs leading-5">{EXAMPLE_BASE}/api/v1/console/…</dd>
                        <dt className="text-neutral-500">{t('admin.integrations.dev_header', 'Header')}</dt>
                        <dd className="font-mono text-xs leading-5">Authorization: Bearer &lt;id&gt;|&lt;token&gt;</dd>
                        <dt className="text-neutral-500">{t('admin.integrations.dev_limits', 'Limits')}</dt>
                        <dd className="text-xs leading-5">
                            {t('admin.integrations.dev_limits_body', '{m} requests a minute and {d} a day per token by default. Answers carry X-RateLimit headers; over the limit you get HTTP 429.')
                                .replace('{m}', api.per_minute)
                                .replace('{d}', Number(api.per_day).toLocaleString())}
                        </dd>
                    </dl>
                    <p className={ui.muted}>{t('admin.integrations.dev_base_hint', 'Replace https://your-shop.com with your shop address, including its folder if the shop is installed in one.')}</p>
                    <CopyBlock label={t('admin.integrations.dev_example', 'Example request (read-only)')} value={curlFor(api, null)} copyKey="curl" copied={copied} onCopy={copy} />
                    <ul className="space-y-1 text-sm">
                        <li>
                            <a href={api.docs} target="_blank" rel="noreferrer" className="text-violet-700 hover:underline">{t('admin.integrations.dev_docs', 'API reference')}</a>
                            <span className="text-neutral-500"> — {t('admin.integrations.dev_docs_hint', 'every REST endpoint, readable in the browser. Tools such as Postman, Insomnia or code generators can import the same address as OpenAPI JSON (or use Download JSON on that page).')}</span>
                        </li>
                        <li>
                            <a href={api.playground} target="_blank" rel="noreferrer" className="text-violet-700 hover:underline">{t('admin.integrations.dev_playground', 'Playground')}</a>
                            <span className="text-neutral-500"> — {t('admin.integrations.dev_playground_hint', 'try the REST endpoints in the browser: click Authorize, paste a token, then "Try it out". Calls are real, so test on a copy of the shop.')}</span>
                        </li>
                        <li>
                            <a href={api.postman} target="_blank" rel="noreferrer" className="text-violet-700 hover:underline">{t('admin.integrations.dev_postman', 'Postman collection')}</a>
                            <span className="text-neutral-500"> — {t('admin.integrations.dev_postman_hint', 'ready-made sample requests. Import it in Postman together with the')} </span>
                            <a href={api.postman_environment} target="_blank" rel="noreferrer" className="text-violet-700 hover:underline">{t('admin.integrations.dev_postman_env', 'environment file')}</a>
                            <span className="text-neutral-500">{t('admin.integrations.dev_postman_env_hint', ', then set base_url and integration_token.')}</span>
                        </li>
                        <li>
                            <a href={api.llms} target="_blank" rel="noreferrer" className="text-violet-700 hover:underline">llms.txt</a>
                            <span className="text-neutral-500"> — {t('admin.integrations.dev_llms_hint', 'a plain-text list of every GraphQL query and mutation, for reading or for AI coding tools.')}</span>
                        </li>
                    </ul>
                </Card>
            </div>

            <div className="grid gap-6 lg:grid-cols-3">
                <Card className="lg:col-span-1">
                    <h3 className={`${ui.sectionTitle} mb-4`}>{t('admin.integrations.create_heading', 'Create a token')}</h3>
                    <form onSubmit={submitCreate} className="space-y-4">
                        <Field
                            label={t('admin.integrations.token_name', 'Which app will use it?')}
                            hint={t('admin.integrations.token_name_hint', 'A name you will recognise later, when deciding whether to revoke it.')}
                            required
                        >
                            <Input
                                wide
                                value={createForm.data.name}
                                onChange={(e) => createForm.setData('name', e.target.value)}
                                placeholder={t('admin.integrations.token_name_placeholder', 'e.g. Odoo ERP sync')}
                                required
                            />
                        </Field>
                        <Field
                            label={t('admin.integrations.permission_mode', 'What it may do')}
                            hint={createForm.data.permission_mode === 'all'
                                ? t('admin.integrations.mode_all_hint', 'Copies your permissions as they are now. Later changes to your role do not change the token.')
                                : t('admin.integrations.mode_role_hint', 'Always the same as your account: if your role gains or loses a permission, so does the token. Recommended.')}
                        >
                            <Select wide value={createForm.data.permission_mode} onChange={(e) => createForm.setData('permission_mode', e.target.value)}>
                                <option value="same_as_web">{t('admin.integrations.same_as_web', 'Follow my role (recommended)')}</option>
                                <option value="all">{t('admin.integrations.all_permissions', 'Fixed copy of my current permissions')}</option>
                            </Select>
                        </Field>
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <div className="text-sm font-medium text-neutral-800">{t('admin.integrations.never_expires', 'Never expires')}</div>
                                <div className={ui.muted}>{t('admin.integrations.expiry_hint', 'Off: the token stops working after one year.')}</div>
                            </div>
                            <Toggle value={createForm.data.never_expires} onChange={(val) => createForm.setData('never_expires', val)} ariaLabel={t('admin.integrations.never_expires', 'Never expires')} />
                        </div>
                        <button type="button" className="text-sm text-violet-700 hover:underline" onClick={() => setShowAdvanced((v) => !v)}>
                            {showAdvanced ? t('admin.integrations.hide_advanced', 'Hide security options') : t('admin.integrations.show_advanced', 'Security options (IP address, limits)')}
                        </button>
                        {showAdvanced ? (
                            <>
                                <Field
                                    label={t('admin.integrations.allowed_ips', 'Only from these IP addresses')}
                                    hint={t('admin.integrations.allowed_ips_hint', 'The server the app runs on. Comma-separated, ranges allowed. Empty = from anywhere.')}
                                >
                                    <Input
                                        wide
                                        value={createForm.data.allowed_ips}
                                        onChange={(e) => createForm.setData('allowed_ips', e.target.value)}
                                        placeholder="203.0.113.10, 198.51.100.0/24"
                                    />
                                </Field>
                                <div className="grid grid-cols-2 gap-3">
                                    <Field label={t('admin.integrations.per_minute', 'Requests a minute')}>
                                        <Input wide type="number" min="1" value={createForm.data.rate_limit_per_minute} onChange={(e) => createForm.setData('rate_limit_per_minute', e.target.value)} placeholder={String(api.per_minute ?? 60)} />
                                    </Field>
                                    <Field label={t('admin.integrations.per_day', 'Requests a day')}>
                                        <Input wide type="number" min="1" value={createForm.data.rate_limit_per_day} onChange={(e) => createForm.setData('rate_limit_per_day', e.target.value)} placeholder={String(api.per_day ?? 10000)} />
                                    </Field>
                                </div>
                            </>
                        ) : null}
                        <Button type="submit" busy={createForm.processing} disabled={!moduleEnabled} className="w-full">
                            {t('admin.integrations.create_token', 'Create token')}
                        </Button>
                    </form>
                </Card>

                <Card className="lg:col-span-2">
                    <h3 className={`${ui.sectionTitle} mb-1`}>{t('admin.integrations.active_tokens', 'Your tokens')}</h3>
                    <p className={`${ui.muted} mb-4`}>{t('admin.integrations.active_hint', 'Each staff member manages their own tokens; you see only yours.')}</p>
                    {tokens.length === 0 ? (
                        <EmptyState
                            title={t('admin.integrations.empty_title', 'No tokens yet')}
                            description={t('admin.integrations.empty_body', 'Create one when an app of yours needs to work with this admin.')}
                        />
                    ) : (
                        <Table>
                            <THead>
                                <Tr>
                                    <Th>{t('admin.integrations.name', 'App')}</Th>
                                    <Th>{t('admin.integrations.access', 'Access')}</Th>
                                    <Th>{t('admin.integrations.ip_allowlist', 'From')}</Th>
                                    <Th>{t('admin.integrations.rate_limits', 'Limits')}</Th>
                                    <Th>{t('admin.integrations.last_used', 'Last used')}</Th>
                                    <Th className="text-right">{t('admin.common.actions', 'Actions')}</Th>
                                </Tr>
                            </THead>
                            <tbody>
                                {tokens.map((token) => (
                                    <Tr key={token.id}>
                                        <Td>
                                            <div className="font-medium text-neutral-900">{token.name}</div>
                                            <div className="text-xs text-neutral-500">
                                                #{token.id}
                                                {' · '}
                                                {token.expires_at
                                                    ? `${t('admin.integrations.expires', 'expires')} ${new Date(token.expires_at).toLocaleDateString()}`
                                                    : t('admin.integrations.no_expiry', 'never expires')}
                                            </div>
                                        </Td>
                                        <Td><Badge tone={token.permission_mode === 'all' ? 'warning' : 'info'}>{accessLabel(token.permission_mode)}</Badge></Td>
                                        <Td>
                                            {editingId === token.id ? (
                                                <Input value={editForm.data.allowed_ips} onChange={(e) => editForm.setData('allowed_ips', e.target.value)} placeholder={t('admin.integrations.any_ip', 'Anywhere')} />
                                            ) : (
                                                <span className="text-xs text-neutral-600">
                                                    {Array.isArray(token.allowed_ips) && token.allowed_ips.length > 0 ? token.allowed_ips.join(', ') : t('admin.integrations.any_ip', 'Anywhere')}
                                                </span>
                                            )}
                                        </Td>
                                        <Td>
                                            {editingId === token.id ? (
                                                <div className="flex gap-2">
                                                    <Input type="number" value={editForm.data.rate_limit_per_minute} onChange={(e) => editForm.setData('rate_limit_per_minute', e.target.value)} placeholder={t('admin.integrations.per_min_short', '/min')} className="w-20" />
                                                    <Input type="number" value={editForm.data.rate_limit_per_day} onChange={(e) => editForm.setData('rate_limit_per_day', e.target.value)} placeholder={t('admin.integrations.per_day_short', '/day')} className="w-24" />
                                                </div>
                                            ) : (
                                                <span className="text-xs text-neutral-600">
                                                    {token.rate_limit_per_minute ? `${token.rate_limit_per_minute}/min` : t('admin.integrations.unlimited_min', 'no limit/min')}
                                                    {' · '}
                                                    {token.rate_limit_per_day ? `${Number(token.rate_limit_per_day).toLocaleString()}/day` : t('admin.integrations.unlimited_day', 'no limit/day')}
                                                </span>
                                            )}
                                        </Td>
                                        <Td className="text-xs text-neutral-500">{date(token.last_used_at) || t('admin.integrations.never', 'Not used yet')}</Td>
                                        <Td className="space-x-2 whitespace-nowrap text-right">
                                            {editingId === token.id ? (
                                                <>
                                                    <Button variant="sm" type="button" onClick={(e) => submitEdit(e, token.id)} busy={editForm.processing}>{t('admin.common.save', 'Save')}</Button>
                                                    <Button variant="neutral" type="button" onClick={() => setEditingId(null)}>{t('admin.common.cancel', 'Cancel')}</Button>
                                                </>
                                            ) : (
                                                <>
                                                    <Button variant="neutral" type="button" onClick={() => startEdit(token)}>{t('admin.common.edit', 'Edit')}</Button>
                                                    <Button
                                                        variant="neutral"
                                                        type="button"
                                                        onClick={async () => {
                                                            if (await confirmDialog({
                                                                tone: 'warning',
                                                                message: t('admin.integrations.regenerate_confirm', 'Make a new token for this app? The current one stops working right away; paste the new one into the app.'),
                                                                confirmLabel: t('admin.integrations.regenerate', 'Regenerate'),
                                                            })) {
                                                                router.post(`/admin/settings/integrations/${token.id}/regenerate`, {}, { preserveScroll: true });
                                                            }
                                                        }}
                                                    >
                                                        {t('admin.integrations.regenerate', 'Regenerate')}
                                                    </Button>
                                                    <Button
                                                        variant="dangerSoft"
                                                        type="button"
                                                        onClick={async () => {
                                                            if (await confirmDialog({
                                                                message: t('admin.integrations.revoke_confirm', 'Revoke this token? The app loses access right away. This cannot be undone.'),
                                                                confirmLabel: t('admin.integrations.revoke', 'Revoke'),
                                                            })) {
                                                                router.delete(`/admin/settings/integrations/${token.id}`, { preserveScroll: true });
                                                            }
                                                        }}
                                                    >
                                                        {t('admin.integrations.revoke', 'Revoke')}
                                                    </Button>
                                                </>
                                            )}
                                        </Td>
                                    </Tr>
                                ))}
                            </tbody>
                        </Table>
                    )}
                </Card>
            </div>
        </Layout>
    );
}
