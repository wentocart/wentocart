import { router, useForm, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import Layout from '../Layout';
import { useSaveOnChange } from './useSaveOnChange';
import Editor from '../../ui/Editor';
import {
    Alert,
    Badge,
    Button,
    Card,
    ColumnFilter,
    EmptyState,
    Field,
    FeatureTile,
    FilterReset,
    FormErrors,
    Icon,
    Input,
    ListFooter,
    ListPanel,
    PageHeader,
    RowActions,
    Select,
    SettingsSectionHead,
    SortHeader,
    Table,
    THead,
    Th,
    Tr,
    Td,
    Toggle,
    ui,
    t,
    cx,
} from '../../ui';
import { AdvancedClubTabs } from './clubTabs';
import { adminUrl } from '../../webPath';
import { confirmDialog } from '../../ui';

function copyText(value) {
    const text = value == null ? '' : String(value);
    if (!text || !navigator?.clipboard?.writeText) {
        return;
    }
    navigator.clipboard.writeText(text).catch(() => {});
}

function formatSql(sql) {
    const raw = String(sql || '').trim();
    if (!raw) {
        return '';
    }

    return raw
        .replace(/\s+/g, ' ')
        .replace(/\s*,\s*/g, ',\n  ')
        .replace(/\bSELECT\b/i, 'SELECT')
        .replace(/\bFROM\b/i, '\nFROM')
        .replace(/\bWHERE\b/i, '\nWHERE')
        .replace(/\bAND\b/gi, '\n  AND')
        .replace(/\bOR\b/gi, '\n  OR')
        .replace(/\bORDER BY\b/i, '\nORDER BY')
        .replace(/\bGROUP BY\b/i, '\nGROUP BY')
        .replace(/\bLIMIT\b/i, '\nLIMIT')
        .trim();
}

function ProfilerTab({ enabled, queries }) {
    const form = useForm({ enabled: !!enabled });

    useSaveOnChange(form, '/admin/advanced/profiler');

    return (
        <div className="space-y-4">
            <Card
                as="form"
                className="max-w-2xl space-y-3"
                onSubmit={(e) => {
                    e.preventDefault();
                }}
            >
                <SettingsSectionHead
                    icon="gauge"
                    title={t('admin.advanced.profiler', 'Profiler')}
                    hint={t('admin.advanced.profiler_lead', 'Record time, memory, and SQL for recent requests.')}
                />
                <FeatureTile
                    icon="gauge"
                    tone="bg-violet-100 text-violet-600"
                    title={t('admin.advanced.profiler', 'Profiler')}
                    hint={t('admin.advanced.profiler_hint', 'When on, the shop stores time, memory, and SQL for recent requests. Leave it off on a live shop. It slows every page.')}
                    value={form.data.enabled}
                    onChange={(on) => form.setData('enabled', on)}
                />
            </Card>
            {!queries?.length ? (
                <Card className="max-w-2xl">
                    <p className={ui.muted}>
                        {t('admin.advanced.no_profiler_hint', 'Turn the profiler on, then browse the shop or admin. Time, memory, and SQL for recent requests appear here.')}
                    </p>
                </Card>
            ) : (
                queries.map((row, index) => (
                    <Card key={`${row.at}-${index}`} className="space-y-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge tone="info" dot={false}>{row.method}</Badge>
                            <span className="text-sm font-medium break-all">{row.url}</span>
                        </div>
                        <p className={ui.muted}>
                            {row.time_ms} ms · {row.query_count} {t('admin.advanced.sql_statements', 'SQL statements')} · {row.memory_kb} KB
                        </p>
                        <ListPanel>
                            <Table>
                                <THead>
                                    <Tr>
                                        <Th>{t('admin.advanced.sql', 'SQL')}</Th>
                                        <Th>{t('admin.advanced.ms', 'ms')}</Th>
                                    </Tr>
                                </THead>
                                <tbody>
                                    {(row.queries || []).map((q, i) => (
                                        <Tr key={i}>
                                            <Td><code className="text-xs break-all">{q.sql}</code></Td>
                                            <Td>{q.time}</Td>
                                        </Tr>
                                    ))}
                                </tbody>
                            </Table>
                        </ListPanel>
                    </Card>
                ))
            )}
        </div>
    );
}

function QueriesTab({ tables = [], saved = [], result, draft_sql: draftSql }) {
    const form = useForm({
        name: '',
        sql: draftSql || '',
        saved_id: '',
    });
    const [tableSearch, setTableSearch] = useState('');
    const [selectedTable, setSelectedTable] = useState(() => tables[0]?.name || '');

    const filteredTables = useMemo(() => {
        const q = tableSearch.trim().toLowerCase();
        if (!q) {
            return tables;
        }

        return tables.filter((table) => String(table.name || '').toLowerCase().includes(q));
    }, [tables, tableSearch]);

    const activeTable = selectedTable || tables[0]?.name || '';
    const lineCount = Math.max(1, String(form.data.sql || '').split('\n').length);
    const sampleTable = activeTable || 'wento_admins';
    const sqlPlaceholder = `SELECT * FROM ${sampleTable} WHERE ...`;

    const run = (sql, savedId) => {
        form.setData({ name: form.data.name, sql, saved_id: savedId || '' });
        form.transform(() => ({ sql, saved_id: savedId || '' }));
        form.post('/admin/advanced/queries/run', { preserveScroll: true });
    };

    const save = () => {
        form.transform((data) => ({ name: data.name, sql: data.sql }));
        form.post('/admin/advanced/queries', { preserveScroll: true });
    };

    return (
        <div className="space-y-4">
            <div className={ui.queryLayout}>
                <Card className="space-y-3">
                    <div className="flex items-center gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="table" className="h-5 w-5" />
                        </span>
                        <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.tables', 'Tables')}</h2>
                    </div>
                    <div className="relative">
                        <Icon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
                        <Input
                            className="w-full pl-9"
                            value={tableSearch}
                            placeholder={t('admin.advanced.search_tables', 'Search tables...')}
                            onChange={(e) => setTableSearch(e.target.value)}
                        />
                    </div>
                    {!filteredTables.length ? (
                        <p className={ui.muted}>{t('admin.advanced.no_tables', 'No tables found.')}</p>
                    ) : (
                        <div className={ui.queryTableList}>
                            {filteredTables.map((table) => {
                                const active = activeTable === table.name;
                                return (
                                    <button
                                        key={table.name}
                                        type="button"
                                        className={active ? ui.queryTableBtnActive : ui.queryTableBtn}
                                        onClick={() => {
                                            setSelectedTable(table.name);
                                            form.setData({ ...form.data, sql: table.sql, saved_id: '' });
                                        }}
                                    >
                                        <Icon name="table" className={active ? ui.queryTableIconActive : ui.queryTableIcon} />
                                        <span className="truncate">{table.name}</span>
                                    </button>
                                );
                            })}
                        </div>
                    )}
                    <div className="flex items-center justify-between gap-2 border-t border-neutral-100 pt-3">
                        <span className={ui.muted}>
                            {tables.length} {t('admin.advanced.tables_count', 'tables')}
                        </span>
                        <Button
                            type="button"
                            variant="secondary"
                            icon="refresh"
                            onClick={() => router.reload({ only: ['tables'] })}
                        >
                            {t('admin.common.refresh', 'Refresh')}
                        </Button>
                    </div>
                </Card>

                <Card className="space-y-4 min-w-0">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="database" className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.queries', 'DB queries')}</h2>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.queries_hint', 'Run a SELECT query to inspect shop data. Insert, update, delete, and schema changes are blocked for safety.')}
                            </p>
                        </div>
                    </div>
                    <FormErrors errors={form.errors} />
                    <div>
                        <div className={cx(ui.label, 'mb-1.5')}>{t('admin.advanced.sql_query', 'SQL query')}</div>
                        <div className={ui.sqlEditorWrap}>
                            <div className={ui.sqlEditorToolbar}>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    icon="wand"
                                    onClick={() => form.setData('sql', formatSql(form.data.sql))}
                                >
                                    {t('admin.advanced.format', 'Format')}
                                </Button>
                            </div>
                            <div className={ui.sqlEditorInner}>
                                <div className={ui.sqlLineGutter} aria-hidden="true">
                                    {Array.from({ length: lineCount }, (_, index) => (
                                        <div key={index}>{index + 1}</div>
                                    ))}
                                </div>
                                <textarea
                                    rows={Math.max(10, lineCount)}
                                    className={cx(ui.sqlTextarea, form.errors.sql ? 'text-rose-700' : null)}
                                    value={form.data.sql}
                                    onChange={(e) => form.setData('sql', e.target.value)}
                                    spellCheck="false"
                                    placeholder={sqlPlaceholder}
                                    aria-label={t('admin.advanced.sql_query', 'SQL query')}
                                />
                            </div>
                        </div>
                        {form.errors.sql ? <p className={ui.fieldError}>{form.errors.sql}</p> : null}
                    </div>
                    <Field
                        label={t('admin.advanced.query_name_optional', 'Query name (optional)')}
                        hint={t('admin.advanced.query_name_hint', 'Used when you save the query for later.')}
                        error={form.errors.name}
                    >
                        <Input
                            wide
                            value={form.data.name}
                            placeholder={t('admin.advanced.query_name_example', 'E.g. Admin list')}
                            onChange={(e) => form.setData('name', e.target.value)}
                        />
                    </Field>
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" icon="play" busy={form.processing} onClick={() => run(form.data.sql, '')}>
                            {t('admin.advanced.run_query', 'Run query')}
                        </Button>
                        <Button type="button" variant="secondary" icon="save" busy={form.processing} onClick={save}>
                            {t('admin.advanced.save_query', 'Save query')}
                        </Button>
                    </div>
                </Card>
            </div>

            <section className="space-y-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex items-start gap-3 min-w-0">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="file" className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.saved_queries', 'Saved queries')}</h2>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.saved_queries_hint', 'Saved SELECT statements appear here. Click a row to run it again.')}
                            </p>
                        </div>
                    </div>
                </div>
                {!saved.length ? (
                    <div className={ui.emptyPanel}>
                        <span className={ui.emptyPanelIcon}>
                            <Icon name="folder" className="h-7 w-7" />
                        </span>
                        <p className={cx(ui.muted, 'max-w-md mb-0')}>
                            {t('admin.advanced.no_saved_queries_yet', 'No saved queries yet. Run a query and save it for quick access later.')}
                        </p>
                    </div>
                ) : (
                    <ListPanel>
                        <Table>
                            <THead>
                                <Tr>
                                    <Th>{t('admin.advanced.query_name', 'Name')}</Th>
                                    <Th>{t('admin.advanced.sql', 'SQL')}</Th>
                                    <Th>{t('admin.advanced.last_run', 'Last run')}</Th>
                                    <Th actions>{t('admin.common.actions', 'Actions')}</Th>
                                </Tr>
                            </THead>
                            <tbody>
                                {saved.map((row) => (
                                    <Tr key={row.id} onClick={() => run(row.sql, row.id)}>
                                        <Td>{row.name}</Td>
                                        <Td><code className="text-xs break-all">{row.sql}</code></Td>
                                        <Td>{row.last_run_at || '—'}</Td>
                                        <Td actions>
                                            <Button
                                                type="button"
                                                variant="danger"
                                                icon="trash"
                                                onClick={async (e) => {
                                                    e.stopPropagation();
                                                    if (!await confirmDialog(t('admin.advanced.delete_query_confirm', 'Delete the saved query “{name}”?', { name: row.name }))) {
                                                        return;
                                                    }
                                                    router.delete(`/admin/advanced/queries/${row.id}`, { preserveScroll: true });
                                                }}
                                            >
                                                {t('admin.common.delete', 'Delete')}
                                            </Button>
                                        </Td>
                                    </Tr>
                                ))}
                            </tbody>
                        </Table>
                    </ListPanel>
                )}
            </section>

            {result ? (
                <Card className="space-y-3">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="bar-chart" className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.results', 'Results')}</h2>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {result.row_count} {t('admin.advanced.rows', 'rows')}
                                {result.truncated ? ` · ${t('admin.advanced.truncated', 'showing the first 100')}` : ''}
                            </p>
                        </div>
                    </div>
                    {!result.columns?.length ? (
                        <p className={ui.muted}>{t('admin.advanced.no_rows', 'The query returned no rows.')}</p>
                    ) : (
                        <div className={ui.queryResultWrap}>
                            <Table>
                                <THead>
                                    <Tr>
                                        {result.columns.map((col) => (
                                            <Th key={col}>{col}</Th>
                                        ))}
                                    </Tr>
                                </THead>
                                <tbody>
                                    {result.rows.map((row, index) => (
                                        <Tr key={index}>
                                            {result.columns.map((col) => (
                                                <Td key={col}>
                                                    <code className="text-xs break-all">{row[col] === null || row[col] === undefined ? 'NULL' : String(row[col])}</code>
                                                </Td>
                                            ))}
                                        </Tr>
                                    ))}
                                </tbody>
                            </Table>
                        </div>
                    )}
                </Card>
            ) : null}
        </div>
    );
}

function FileLogTab({ rows, filters = {} }) {
    const query = useMemo(() => ({
        tab: 'files',
        action: filters.action || '',
        path: filters.path || '',
        date: filters.date || '',
        sort: filters.sort || 'created_at',
        dir: filters.dir || 'desc',
    }), [filters]);

    const apply = useCallback((next) => {
        const payload = { ...query, ...next, tab: 'files' };
        Object.keys(payload).forEach((key) => {
            if (payload[key] === '' || payload[key] == null) {
                delete payload[key];
            }
        });
        payload.tab = 'files';
        router.get('/admin/advanced', payload, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, [query]);

    const applyColumn = useCallback((name, value) => {
        apply({ [name]: value });
    }, [apply]);

    const sortBy = useCallback((column) => {
        apply({
            sort: column,
            dir: query.sort === column && query.dir === 'asc' ? 'desc' : 'asc',
        });
    }, [apply, query.dir, query.sort]);

    const data = rows?.data || [];

    return (
        <div className="space-y-4">
            <div>
                <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.file_logs', 'File changes')}</h2>
                <p className={cx(ui.muted, 'mt-1')}>
                    {t('admin.advanced.file_logs_lead', 'Track changes made to theme, template, and system files.')}
                </p>
            </div>

            <ListPanel
                footer={<ListFooter pagination={rows} query={query} />}
            >
                <Table>
                    <THead>
                        <tr>
                            <SortHeader column="action" label={t('admin.advanced.action', 'Action')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <SortHeader column="path" label={t('admin.advanced.path', 'Path')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <SortHeader column="created_at" label={t('admin.advanced.when', 'When')} sort={query.sort} dir={query.dir} onSort={sortBy} />
                            <Th actions>{t('admin.common.actions', 'Actions')}</Th>
                        </tr>
                        <tr>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="action" value={query.action} placeholder={t('admin.advanced.search_action', 'Search action')} onApply={applyColumn} />
                            </Th>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="path" value={query.path} placeholder={t('admin.advanced.search_by_path', 'Search by path...')} onApply={applyColumn} />
                            </Th>
                            <Th className={ui.thFilter}>
                                <ColumnFilter name="date" type="date" value={query.date} onApply={applyColumn} />
                            </Th>
                            <Th actions className={ui.thFilter}>
                                <FilterReset query={query} href="/admin/advanced?tab=files" ignore={['tab', 'sort', 'dir', 'page', 'per_page']} />
                            </Th>
                        </tr>
                    </THead>
                    <tbody>
                        {!data.length ? (
                            <EmptyState colSpan={4}>
                                {t('admin.advanced.no_file_logs_hint', 'Email HTML, URL schemas, image regenerate, and cache clears are listed here.')}
                            </EmptyState>
                        ) : (
                            data.map((row) => (
                                <Tr key={row.id}>
                                    <Td className="capitalize">{row.action}</Td>
                                    <Td><code className="text-xs">{row.path}</code></Td>
                                    <Td>{row.created_at || '—'}</Td>
                                    <Td actions>
                                        <RowActions
                                            canEdit={false}
                                            canDelete={false}
                                            items={[
                                                {
                                                    key: 'copy',
                                                    icon: 'copy',
                                                    label: t('admin.advanced.copy_path', 'Copy path'),
                                                    onClick: () => copyText(row.path),
                                                },
                                            ]}
                                        />
                                    </Td>
                                </Tr>
                            ))
                        )}
                    </tbody>
                </Table>
            </ListPanel>
        </div>
    );
}

function InfoTab({ info }) {
    const rows = [
        {
            key: 'wentocart',
            icon: 'tag',
            label: t('admin.advanced.wentocart_version', 'WentoCart version'),
            hint: t('admin.advanced.wentocart_hint', 'Installed WentoCart version'),
            value: info.wentocart,
        },
        {
            key: 'php',
            icon: 'code',
            label: t('admin.advanced.php_version', 'PHP version'),
            hint: t('admin.advanced.php_hint', 'Current PHP version on the server'),
            value: info.php,
        },
        {
            key: 'laravel',
            icon: 'package',
            label: t('admin.advanced.laravel_version', 'Laravel version'),
            hint: t('admin.advanced.laravel_hint', 'Framework version'),
            value: info.laravel,
        },
        {
            key: 'shop_name',
            icon: 'bag',
            label: t('admin.advanced.shop_name', 'Shop name'),
            hint: t('admin.advanced.shop_name_hint', 'Your store name'),
            value: info.shop_name,
        },
        {
            key: 'shop_url',
            icon: 'globe',
            label: t('admin.advanced.shop_url', 'Shop URL'),
            hint: t('admin.advanced.shop_url_hint', 'Public URL of your store'),
            value: info.shop_url,
            link: true,
        },
        {
            key: 'multishop',
            icon: 'layers',
            label: t('admin.advanced.multishop', 'Multishop'),
            hint: t('admin.advanced.multishop_hint', 'Multishop feature'),
            value: info.multishop,
            badge: true,
        },
        {
            key: 'database',
            icon: 'archive',
            label: t('admin.advanced.database', 'Database'),
            hint: t('admin.advanced.database_hint', 'Database name'),
            value: info.database,
        },
        {
            key: 'prefix',
            icon: 'tag',
            label: t('admin.advanced.prefix', 'Table prefix'),
            hint: t('admin.advanced.prefix_hint', 'Prefix for database tables'),
            value: info.prefix || t('admin.advanced.none', 'None'),
        },
        {
            key: 'cache',
            icon: 'zap',
            label: t('admin.advanced.cache_driver', 'Cache driver'),
            hint: t('admin.advanced.cache_hint', 'Cache storage driver'),
            value: info.cache,
        },
        {
            key: 'mailer',
            icon: 'mail',
            label: t('admin.advanced.mailer', 'Mailer'),
            hint: t('admin.advanced.mailer_hint', 'Email driver'),
            value: info.mailer,
        },
        {
            key: 'disk',
            icon: 'folder',
            label: t('admin.advanced.disk', 'Free disk space'),
            hint: t('admin.advanced.disk_hint', 'Available storage space'),
            value: info.disk_free,
        },
        {
            key: 'mysql',
            icon: 'settings',
            label: t('admin.advanced.mysql', 'Database version'),
            hint: t('admin.advanced.mysql_hint', 'MySQL / MariaDB version'),
            value: info.mysql,
        },
        {
            key: 'gd',
            icon: 'photo',
            label: t('admin.advanced.gd', 'GD'),
            hint: t('admin.advanced.gd_hint', 'GD library status'),
            value: info.gd,
            badge: true,
        },
    ];

    return (
        <div className={ui.formLayout}>
            <div className={ui.formMain}>
                <Card className="space-y-1">
                    <div className="mb-3 flex flex-wrap items-start justify-between gap-3">
                        <div className="flex items-start gap-3">
                            <span className={ui.sectionHeadIcon}>
                                <Icon name="bag" className="h-5 w-5" />
                            </span>
                            <div>
                                <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.info', 'Shop information')}</h2>
                                <p className={cx(ui.muted, 'mt-1')}>
                                    {t('admin.advanced.info_lead', 'View the current configuration of your shop.')}
                                </p>
                            </div>
                        </div>
                        <Button variant="secondary" icon="pencil" href="/admin/store">
                            {t('admin.advanced.edit_information', 'Edit information')}
                        </Button>
                    </div>
                    {rows.map((row) => {
                        const display = row.badge
                            ? (row.value ? t('admin.advanced.on', 'On') : t('admin.advanced.off', 'Off'))
                            : (row.value || '—');
                        return (
                            <div key={row.key} className={ui.infoRow}>
                                <div className="flex items-start gap-3 min-w-0">
                                    <span className={ui.infoRowIcon}>
                                        <Icon name={row.icon} className="h-4 w-4" />
                                    </span>
                                    <div className="min-w-0">
                                        <div className={ui.infoRowLabel}>{row.label}</div>
                                        <div className={ui.infoRowHint}>{row.hint}</div>
                                    </div>
                                </div>
                                <div className={ui.infoRowActions}>
                                    {row.badge ? (
                                        <Badge tone={row.value ? 'success' : 'neutral'} dot={false}>{display}</Badge>
                                    ) : row.link && row.value ? (
                                        <a
                                            href={row.value}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="text-sm font-medium text-violet-700 hover:underline break-all"
                                        >
                                            {row.value}
                                        </a>
                                    ) : (
                                        <div className={ui.infoRowValue}>{display}</div>
                                    )}
                                    {row.link && row.value ? (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            icon="link"
                                            native
                                            aria-label={t('admin.advanced.open_url', 'Open URL')}
                                            href={row.value}
                                            target="_blank"
                                            rel="noreferrer"
                                        />
                                    ) : null}
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        icon="copy"
                                        aria-label={t('admin.common.copy', 'Copy')}
                                        onClick={() => copyText(row.badge ? display : row.value)}
                                    />
                                </div>
                            </div>
                        );
                    })}
                </Card>
            </div>
            <aside className={ui.formSide}>
                <Card className="space-y-2 border-violet-100 bg-violet-50/40">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="info" className="h-5 w-5" />
                        </span>
                        <div>
                            <h3 className={cx(ui.sectionTitle, 'mb-0 text-base text-violet-800')}>
                                {t('admin.advanced.about_info', 'About shop information')}
                            </h3>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.about_info_hint', 'Use this page for troubleshooting and system checks when something looks wrong in the shop.')}
                            </p>
                        </div>
                    </div>
                </Card>
            </aside>
        </div>
    );
}

function MaintenanceTab({ maintenance }) {
    const form = useForm({
        enabled: !!maintenance.enabled,
        message: maintenance.message || '',
        header: maintenance.header || '',
        footer: maintenance.footer || '',
        banner: maintenance.banner || '',
        ips: maintenance.ips || '',
    });

    const addMyIp = () => {
        const ip = String(maintenance.client_ip || '').trim();
        if (!ip) {
            return;
        }
        const parts = String(form.data.ips || '')
            .split(',')
            .map((part) => part.trim())
            .filter(Boolean);
        if (!parts.includes(ip)) {
            parts.push(ip);
        }
        form.setData('ips', parts.join(', '));
    };

    const save = (e) => {
        e.preventDefault();
        form.put('/admin/advanced/maintenance', { preserveScroll: true });
    };

    const preview = () => {
        const formEl = document.createElement('form');
        formEl.method = 'POST';
        formEl.action = adminUrl('/admin/advanced/maintenance/preview');
        formEl.target = '_blank';
        const fields = {
            _token: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
            enabled: form.data.enabled ? '1' : '0',
            message: form.data.message || '',
            header: form.data.header || '',
            footer: form.data.footer || '',
            banner: form.data.banner || '',
            ips: form.data.ips || '',
        };
        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            formEl.appendChild(input);
        });
        document.body.appendChild(formEl);
        formEl.submit();
        formEl.remove();
    };

    return (
        <div className={ui.formLayout}>
            <div className={ui.formMain}>
                <Card
                    as="form"
                    className="space-y-4"
                    onSubmit={save}
                >
                    <SettingsSectionHead
                        icon="settings"
                        title={t('admin.advanced.maintenance', 'Maintenance mode')}
                        hint={t('admin.advanced.maintenance_page_hint', 'Close the storefront while staff keep using admin.')}
                    />
                    <FormErrors errors={form.errors} />
                    <FeatureTile
                        icon="lock"
                        tone="bg-rose-100 text-rose-600"
                        title={t('admin.advanced.maintenance', 'Maintenance mode')}
                        hint={t('admin.advanced.maintenance_hint', 'Closes the storefront. Admin stays available. Allowed IPs still see the shop.')}
                        value={form.data.enabled}
                        onChange={(on) => form.setData('enabled', on)}
                    />
                    <Field
                        label={t('admin.advanced.maintenance_header', 'Top header')}
                        hint={t('admin.advanced.maintenance_header_hint', 'Full-width bar at the top of the maintenance page. Clear the editor to hide it.')}
                        error={form.errors.header}
                    >
                        <Editor
                            value={form.data.header}
                            onChange={(html) => form.setData('header', html)}
                            placeholder={t('admin.advanced.maintenance_header_placeholder', 'Short status line for the top bar…')}
                        />
                    </Field>
                    <Field
                        label={t('admin.advanced.maintenance_message', 'Main message')}
                        hint={t('admin.advanced.maintenance_message_hint', 'Center card content shoppers see while the shop is closed.')}
                        error={form.errors.message}
                    >
                        <Editor
                            value={form.data.message}
                            onChange={(html) => form.setData('message', html)}
                            placeholder={t('admin.advanced.maintenance_editor_placeholder', 'Write the maintenance page content shoppers will see…')}
                        />
                    </Field>
                    <Field
                        label={t('admin.advanced.maintenance_footer', 'Card footer')}
                        hint={t('admin.advanced.maintenance_footer_hint', 'Small note under the main message inside the card. Clear to hide.')}
                        error={form.errors.footer}
                    >
                        <Editor
                            value={form.data.footer}
                            onChange={(html) => form.setData('footer', html)}
                            placeholder={t('admin.advanced.maintenance_footer_placeholder', 'Footer note under the main message…')}
                        />
                    </Field>
                    <Field
                        label={t('admin.advanced.maintenance_banner', 'Ground banner')}
                        hint={t('admin.advanced.maintenance_banner_hint', 'Sticky full-width bar fixed to the bottom of the screen. Clear to hide.')}
                        error={form.errors.banner}
                    >
                        <Editor
                            value={form.data.banner}
                            onChange={(html) => form.setData('banner', html)}
                            placeholder={t('admin.advanced.maintenance_banner_placeholder', 'Bottom banner for reopen timing or support…')}
                        />
                    </Field>
                    <Field
                        label={t('admin.advanced.allowed_ips', 'Allowlisted IPs')}
                        hint={t('admin.advanced.allowed_ips_hint', 'These addresses can still access the storefront.')}
                        error={form.errors.ips}
                    >
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <Input
                                wide
                                className="min-w-0 flex-1"
                                value={form.data.ips}
                                placeholder={t('admin.advanced.allowed_ips_placeholder', 'Comma separated IPs (e.g. 192.168.1.1, 10.0.0.1)')}
                                onChange={(e) => form.setData('ips', e.target.value)}
                            />
                            <Button type="button" variant="secondary" icon="monitor" onClick={addMyIp}>
                                {t('admin.advanced.add_my_ip', 'Add my IP')}
                            </Button>
                        </div>
                    </Field>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" icon="check" busy={form.processing}>
                            {t('admin.common.save', 'Save')}
                        </Button>
                        <Button type="button" variant="secondary" icon="eye" onClick={preview}>
                            {t('admin.advanced.preview', 'Preview')}
                        </Button>
                    </div>
                </Card>
            </div>
            <aside className={ui.formSide}>
                <Card className="space-y-2 border-violet-100 bg-violet-50/40">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="info" className="h-5 w-5" />
                        </span>
                        <div>
                            <h3 className={cx(ui.sectionTitle, 'mb-0 text-base text-violet-800')}>
                                {t('admin.advanced.about_maintenance', 'About maintenance mode')}
                            </h3>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.about_maintenance_hint', 'Turn this on during updates or security work. Shoppers see your designed message while staff can still use admin.')}
                            </p>
                        </div>
                    </div>
                </Card>
                <Card className="space-y-3">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="layers" className="h-5 w-5" />
                        </span>
                        <div>
                            <h3 className={cx(ui.sectionTitle, 'mb-0 text-base text-violet-800')}>
                                {t('admin.advanced.page_slots', 'Page slots')}
                            </h3>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.page_slots_hint', 'Header sits on top, main message in the card, footer under that message, and the ground banner sticks to the bottom of the screen.')}
                            </p>
                        </div>
                    </div>
                </Card>
                <Card className="space-y-3">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="lightbulb" className="h-5 w-5" />
                        </span>
                        <div>
                            <h3 className={cx(ui.sectionTitle, 'mb-0 text-base text-violet-800')}>
                                {t('admin.advanced.tip', 'Tip')}
                            </h3>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.tip_add_ip', 'Add your current IP so you can still browse the storefront while maintenance is on.')}
                            </p>
                        </div>
                    </div>
                </Card>
            </aside>
        </div>
    );
}

function DemoTab({ demo, millions }) {
    const running = Boolean(millions?.running) || millions?.status === 'running';
    useEffect(() => {
        if (!running) {
            return undefined;
        }
        const timer = window.setInterval(() => {
            router.reload({ only: ['demo', 'millions'] });
        }, 4000);
        return () => window.clearInterval(timer);
    }, [running]);

    const install = async () => {
        if (!await confirmDialog({ tone: 'info', confirmLabel: t('admin.advanced.install_demo', 'Install demo data'), message: t('admin.advanced.demo_confirm', 'Install demo products, customers, orders, and discount rules? Existing rows are kept; missing demo rows are added.') })) {
            return;
        }
        router.post('/admin/advanced/demo/install');
    };

    const remove = async () => {
        if (!await confirmDialog({ confirmLabel: t('admin.advanced.remove_demo', 'Remove demo data'), message: t('admin.advanced.demo_remove_confirm', 'Remove sample products, customers, orders, discounts, and demo page copy? Your admin account and shop configuration stay. You can install demo data again afterwards.') })) {
            return;
        }
        router.post('/admin/advanced/demo/remove');
    };

    const installMillions = async () => {
        if (!await confirmDialog({ tone: 'warning', confirmLabel: t('admin.advanced.load_data', 'Load data'), message: t('admin.advanced.millions_confirm', 'Load about one million products, customers, orders, reviews, and wishlists? This runs in the background and can take a long time. Do not use this on a live shop.') })) {
            return;
        }
        router.post('/admin/advanced/demo/millions');
    };

    const included = [
        t('admin.advanced.demo_include_products', 'Sample products (with categories and images)'),
        t('admin.advanced.demo_include_customers', 'Sample customers'),
        t('admin.advanced.demo_include_orders', 'Sample orders (completed and pending)'),
        t('admin.advanced.demo_include_cms', 'Pages and CMS content'),
        t('admin.advanced.demo_include_settings', 'Store settings (basic configuration)'),
    ];

    const millionIncluded = [
        t('admin.advanced.millions_include_products', '1,000,000 products (SCALE- SKUs, no extra images)'),
        t('admin.advanced.millions_include_customers', '1,000,000 customers and addresses'),
        t('admin.advanced.millions_include_orders', '1,000,000 orders and line items'),
        t('admin.advanced.millions_include_more', '1,000,000 reviews and wishlist rows'),
    ];

    const progress = millions?.progress || {};
    const progressLabel = progress.phase && progress.phase !== 'idle' && progress.phase !== 'done'
        ? `${progress.phase}: ${Number(progress.done || 0).toLocaleString()} / ${Number(progress.target || 0).toLocaleString()}`
        : null;

    return (
        <div className={ui.formLayout}>
            <div className={ui.formMain}>
                <Card className="space-y-4">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="layers" className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.demo', 'Demo data')}</h2>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.demo_lead', 'Install sample data to explore the platform with products, customers, orders, and more.')}
                            </p>
                        </div>
                    </div>

                    <Alert type="info" className="mb-0">
                        {t('admin.advanced.demo_test_only', 'Demo data is for testing and development only. Do not install it on a production store.')}
                    </Alert>

                    <div>
                        <h3 className={cx(ui.sectionTitle, 'mb-2 text-base')}>
                            {t('admin.advanced.demo_whats_included', 'What is included')}
                        </h3>
                        <ul className="space-y-2">
                            {included.map((item) => (
                                <li key={item} className="flex items-start gap-2 text-sm text-neutral-700">
                                    <span className={ui.tipCheck}>
                                        <Icon name="check" className="h-3 w-3" />
                                    </span>
                                    <span>{item}</span>
                                </li>
                            ))}
                        </ul>
                    </div>

                    {demo?.installed ? (
                        <Alert type="info" className="mb-0">
                            {t('admin.advanced.demo_already', 'Demo data is installed. Remove it to go back to an empty catalog, or leave it to keep exploring the sample shop.')}
                        </Alert>
                    ) : null}

                    <div className="flex flex-wrap gap-2">
                        {demo?.installed ? (
                            <Button variant="danger" icon="trash" onClick={remove}>
                                {t('admin.advanced.demo_remove', 'Remove demo data')}
                            </Button>
                        ) : (
                            <Button icon="download" onClick={install}>
                                {t('admin.advanced.demo_install', 'Install demo data')}
                            </Button>
                        )}
                        <Button variant="secondary" icon="database" onClick={installMillions} busy={running} disabled={running}>
                            {t('admin.advanced.millions_install', 'Test millions data')}
                        </Button>
                    </div>
                </Card>

                <Card className="space-y-4">
                    <div className="flex items-start gap-3">
                        <span className={ui.sectionHeadIcon}>
                            <Icon name="database" className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className={cx(ui.sectionTitle, 'mb-0')}>{t('admin.advanced.millions', 'Test millions data')}</h2>
                            <p className={cx(ui.muted, 'mt-1')}>
                                {t('admin.advanced.millions_lead', 'Fill the shop with about one million products, customers, and orders so admin lists can be checked at real-store size. Runs in the background — this page is not the installer demo pack.')}
                            </p>
                        </div>
                    </div>
                    <Alert type="warning" className="mb-0">
                        {t('admin.advanced.millions_warning', 'Needs a lot of disk and time. Existing SCALE- rows are kept; missing rows are added. Do not run this on production.')}
                    </Alert>
                    <ul className="space-y-2">
                        {millionIncluded.map((item) => (
                            <li key={item} className="flex items-start gap-2 text-sm text-neutral-700">
                                <span className={ui.tipCheck}>
                                    <Icon name="check" className="h-3 w-3" />
                                </span>
                                <span>{item}</span>
                            </li>
                        ))}
                    </ul>
                    {running ? <Badge tone="warning">{t('admin.advanced.millions_running', 'Loading millions of rows…')}</Badge> : null}
                    {millions?.installed && !running ? <Badge tone="success">{t('admin.advanced.millions_installed', 'Millions dataset installed')}</Badge> : null}
                    {progressLabel ? <p className={ui.muted}>{progressLabel}</p> : null}
                    {millions?.error ? <Alert type="error" className="mb-0">{millions.error}</Alert> : null}
                    <Button icon="database" onClick={installMillions} busy={running} disabled={running}>
                        {running
                            ? t('admin.advanced.millions_in_progress', 'Loading…')
                            : t('admin.advanced.millions_install', 'Test millions data')}
                    </Button>
                    <p className={ui.muted}>
                        {t('admin.advanced.millions_cli', 'CLI: php artisan wento:million-store --force')}
                    </p>
                </Card>
            </div>

            <aside className={ui.formSide}>
                <Card className="space-y-3">
                    <h3 className={cx(ui.sectionTitle, 'mb-0 text-base')}>
                        {t('admin.advanced.current_data', 'Current data')}
                    </h3>
                    <div className="space-y-3">
                        <div className="flex items-center justify-between gap-3 rounded-xl border border-neutral-100 bg-neutral-50 px-3 py-2.5">
                            <span className="text-sm text-neutral-600">{t('admin.catalog.products', 'Products')}</span>
                            <span className="text-sm font-semibold tabular-nums">{demo?.products ?? 0}</span>
                        </div>
                        <div className="flex items-center justify-between gap-3 rounded-xl border border-neutral-100 bg-neutral-50 px-3 py-2.5">
                            <span className="text-sm text-neutral-600">{t('admin.nav.customers', 'Customers')}</span>
                            <span className="text-sm font-semibold tabular-nums">{demo?.customers ?? 0}</span>
                        </div>
                        <div className="flex items-center justify-between gap-3 rounded-xl border border-neutral-100 bg-neutral-50 px-3 py-2.5">
                            <span className="text-sm text-neutral-600">{t('admin.nav.orders', 'Orders')}</span>
                            <span className="text-sm font-semibold tabular-nums">{demo?.orders ?? 0}</span>
                        </div>
                    </div>
                </Card>
                {demo?.installed ? null : (
                    <Alert type="warning" className="mb-0">
                        <strong className="block font-semibold">{t('admin.advanced.important', 'Important')}</strong>
                        {t('admin.advanced.demo_backup_hint', 'Installing demo data may overwrite existing data. We recommend creating a backup before proceeding.')}
                    </Alert>
                )}
            </aside>
        </div>
    );
}

function UpgradeTab({ upgrade, tables = [], maintenance }) {
    const [confirmBackups, setConfirmBackups] = useState(false);
    const [sourceMode, setSourceMode] = useState('minimal');
    const [dbMode, setDbMode] = useState('full');
    const [selectedTables, setSelectedTables] = useState([]);
    const [packageFile, setPackageFile] = useState(null);
    const [signatureFile, setSignatureFile] = useState(null);
    const [busyState, setBusyState] = useState(null);
    const [progress, setProgress] = useState(0);
    const [checking, setChecking] = useState(false);
    const [remoteFeed, setRemoteFeed] = useState(null);
    const [remoteError, setRemoteError] = useState('');
    const [selectedVersion, setSelectedVersion] = useState('');

    const busy = Boolean(busyState);
    const maintenanceOn = Boolean(maintenance?.enabled);
    const backups = upgrade?.backups || [];
    const hasBackup = backups.length > 0;
    const canUpgrade = maintenanceOn && hasBackup && confirmBackups && !busy;

    useEffect(() => {
        if (!busyState) {
            setProgress(0);
            return undefined;
        }
        setProgress(8);
        const timer = window.setInterval(() => {
            setProgress((prev) => {
                if (prev >= 94) return 94;
                if (prev < 45) return prev + 7;
                if (prev < 75) return prev + 3;
                return prev + 1;
            });
        }, 400);
        return () => window.clearInterval(timer);
    }, [busyState]);

    const finishBusy = () => {
        setProgress(100);
        window.setTimeout(() => setBusyState(null), 220);
    };

    const toggleMaintenance = () => {
        setBusyState({
            title: maintenanceOn ? t('admin.advanced.disabling_maintenance', 'Disabling maintenance mode…') : t('admin.advanced.enabling_maintenance', 'Enabling maintenance mode…'),
            detail: t('admin.advanced.busy_wait_short', 'Updating storefront status. Please wait a moment.'),
        });
        router.post('/admin/platform-upgrade/maintenance', { enabled: maintenanceOn ? '0' : '1' }, {
            preserveScroll: true,
            async: true,
            onFinish: finishBusy,
        });
    };

    const toggleTable = (name) => {
        setSelectedTables((prev) => (
            prev.includes(name) ? prev.filter((item) => item !== name) : [...prev, name]
        ));
    };

    const checkUpdates = async () => {
        setChecking(true);
        setRemoteError('');
        try {
            const res = await fetch(adminUrl('/admin/platform-upgrade/check'), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const data = await res.json();
            if (!res.ok) {
                setRemoteError(data?.message || `Check failed (${res.status}).`);
            } else {
                setRemoteFeed(data);
                setSelectedVersion(data?.latest?.version || '');
            }
        } catch (err) {
            setRemoteError(err instanceof Error ? err.message : 'Unable to reach release server.');
        } finally {
            setChecking(false);
        }
    };

    const installRemote = (version) => {
        if (!version) return;
        setBusyState({
            title: t('admin.advanced.upgrading_to', `Downloading & upgrading to v${version}…`),
            detail: t('admin.advanced.busy_wait_upgrade', 'Verifying SHA-256 checksum, updating core files, and running database patches. Do not close or refresh this tab.'),
        });
        router.post('/admin/platform-upgrade/remote', {
            version,
            confirm_backups: confirmBackups ? '1' : '',
        }, {
            preserveScroll: true,
            async: true,
            onFinish: finishBusy,
        });
    };

    const createBackup = () => {
        setBusyState({
            title: t('admin.advanced.creating_backup', 'Creating safety backup…'),
            detail: t('admin.advanced.busy_wait_backup', 'Exporting database tables and archiving selected source files. This can take 10–30 seconds.'),
        });
        router.post('/admin/platform-upgrade/backup', {
            source_mode: sourceMode,
            db_mode: dbMode,
            tables: dbMode === 'selected' ? selectedTables : [],
        }, {
            preserveScroll: true,
            async: true,
            onFinish: finishBusy,
        });
    };

    const applyUpgrade = () => {
        setBusyState({
            title: t('admin.advanced.applying_upgrade', 'Applying pending database patches…'),
            detail: t('admin.advanced.busy_wait_upgrade', 'Updating database schema and clearing platform caches. Do not close or refresh this tab.'),
        });
        router.post('/admin/platform-upgrade/apply', { confirm_backups: confirmBackups ? '1' : '' }, {
            preserveScroll: true,
            async: true,
            onFinish: finishBusy,
        });
    };

    const uploadPackage = (e) => {
        e.preventDefault();
        if (!packageFile) return;
        setBusyState({
            title: t('admin.advanced.uploading_upgrade', 'Uploading & applying release package…'),
            detail: t('admin.advanced.busy_wait_upgrade', 'Extracting ZIP, updating core files, and running database patches. Do not close or refresh this tab.'),
        });
        const data = new FormData();
        data.append('package', packageFile);
        if (signatureFile) data.append('signature', signatureFile);
        data.append('confirm_backups', confirmBackups ? '1' : '');
        router.post('/admin/platform-upgrade/upload', data, {
            forceFormData: true,
            preserveScroll: true,
            async: true,
            onFinish: finishBusy,
        });
    };

    const restoreBackup = async (backupId) => {
        if (!await confirmDialog({
            tone: 'warning',
            message: t('admin.advanced.restore_backup_confirm', 'Restore backup {id}? Current code and database will be replaced.', { id: backupId }),
            confirmLabel: t('admin.advanced.restore', 'Restore'),
        })) {
            return;
        }
        setBusyState({
            title: t('admin.advanced.restoring_backup', `Restoring backup ${backupId}…`),
            detail: t('admin.advanced.busy_wait_restore', 'Restoring database and source files from your safety backup. Do not close or refresh this tab.'),
        });
        router.post('/admin/platform-upgrade/restore', { backup_id: backupId }, {
            preserveScroll: true,
            async: true,
            onFinish: finishBusy,
        });
    };

    const deleteBackup = async (backupId) => {
        if (!await confirmDialog(t('admin.advanced.delete_backup_confirm', 'Delete backup {id}?', { id: backupId }))) {
            return;
        }
        router.delete(`/admin/platform-upgrade/backups/${encodeURIComponent(backupId)}`, {
            preserveScroll: true,
            async: true,
        });
    };

    const pending = upgrade?.pending || [];
    const logs = upgrade?.logs || [];

    return (
        <div className="space-y-4">
            {busyState ? (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-neutral-900/50 backdrop-blur-[2px] p-4" role="status" aria-live="polite">
                    <div className="w-full max-w-md rounded-2xl border border-neutral-200 bg-white p-6 shadow-2xl space-y-4">
                        <div className="flex items-start gap-3.5">
                            <span className="mt-0.5 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-violet-100 text-violet-700">
                                <svg className="h-5 w-5 animate-spin" viewBox="0 0 24 24" fill="none">
                                    <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="3" />
                                    <path className="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z" />
                                </svg>
                            </span>
                            <div className="min-w-0 flex-1">
                                <div className="text-sm font-semibold text-neutral-900">{busyState.title}</div>
                                <p className="mt-1 text-xs leading-relaxed text-neutral-600">{busyState.detail}</p>
                            </div>
                        </div>
                        <div className="space-y-1.5">
                            <div className="flex items-center justify-between text-xs font-medium">
                                <span className="text-neutral-500">{t('admin.advanced.in_progress', 'In progress…')}</span>
                                <span className="tabular-nums font-semibold text-violet-700">{Math.round(progress)}%</span>
                            </div>
                            <div className="h-2 w-full overflow-hidden rounded-full bg-neutral-100">
                                <div
                                    className="h-full rounded-full bg-violet-600 transition-all duration-300 ease-out"
                                    style={{ width: `${Math.round(progress)}%` }}
                                />
                            </div>
                        </div>
                    </div>
                </div>
            ) : null}
            <div className={ui.formLayout}>
                <div className="space-y-4">
                    <Card className="space-y-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <SettingsSectionHead
                                icon="refresh"
                                title={t('admin.advanced.upgrade_title', 'Platform upgrade')}
                                subtitle={t('admin.advanced.upgrade_sub', 'Check for a new release, complete the 3 safety steps, then upgrade.')}
                            />
                            <Button type="button" variant="secondary" icon="globe" onClick={checkUpdates} busy={checking} disabled={checking || busy}>
                                {t('admin.advanced.check_updates', 'Check for updates')}
                            </Button>
                        </div>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="rounded-xl border border-neutral-200 bg-neutral-50 p-3">
                                <div className="text-xs text-neutral-500">{t('admin.advanced.installed_version', 'Installed version')}</div>
                                <div className="mt-1 text-lg font-semibold">{upgrade?.installed || '1.0.0'}</div>
                            </div>
                            <div className="rounded-xl border border-neutral-200 bg-neutral-50 p-3">
                                <div className="text-xs text-neutral-500">{t('admin.advanced.current_version', 'Current version')}</div>
                                <div className="mt-1 flex items-center gap-2 text-lg font-semibold">
                                    <span>{upgrade?.code || '1.1.0'}</span>
                                    {upgrade?.needs_upgrade ? (
                                        <Badge tone="warning">{t('admin.advanced.upgrade_pending', 'Upgrade pending')}</Badge>
                                    ) : (
                                        <Badge tone="success">{t('admin.advanced.up_to_date', 'Up to date')}</Badge>
                                    )}
                                </div>
                            </div>
                        </div>

                        <div className="rounded-xl border border-neutral-200 bg-neutral-50 p-4 space-y-3 text-xs">
                            <div className="font-semibold text-neutral-800">{t('admin.advanced.pre_upgrade_gates', 'Safety checklist (required before upgrading)')}</div>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span>
                                    <span className={maintenanceOn ? 'text-emerald-700 font-semibold' : 'text-amber-700 font-semibold'}>
                                        {maintenanceOn ? '✓' : '1.'}
                                    </span>{' '}
                                    {t('admin.advanced.gate_maintenance', 'Maintenance mode')}:{' '}
                                    <strong className={maintenanceOn ? 'text-emerald-700' : 'text-amber-700'}>
                                        {maintenanceOn ? 'Enabled' : 'Disabled (Required)'}
                                    </strong>
                                </span>
                                <Button type="button" variant="secondary" onClick={toggleMaintenance} disabled={busy}>
                                    {maintenanceOn ? t('admin.advanced.disable_maintenance', 'Disable maintenance mode') : t('admin.advanced.enable_maintenance', 'Enable maintenance mode')}
                                </Button>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span>
                                    <span className={hasBackup ? 'text-emerald-700 font-semibold' : 'text-amber-700 font-semibold'}>
                                        {hasBackup ? '✓' : '2.'}
                                    </span>{' '}
                                    {t('admin.advanced.gate_backup', 'Safety backup')}:{' '}
                                    <strong className={hasBackup ? 'text-emerald-700' : 'text-amber-700'}>
                                        {hasBackup ? `Ready (${backups.length} backup${backups.length === 1 ? '' : 's'} on server)` : 'Required — create a backup'}
                                    </strong>
                                </span>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => document.getElementById('backup-download-section')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
                                    disabled={busy}
                                >
                                    {hasBackup ? t('admin.advanced.create_fresh_backup', 'Create Fresh Backup ↓') : t('admin.advanced.create_backup_now', 'Go to Backup & Download ↓')}
                                </Button>
                            </div>
                            <label className="flex items-start gap-2 text-neutral-800 cursor-pointer pt-2 border-t border-neutral-200">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={confirmBackups}
                                    onChange={(e) => setConfirmBackups(e.target.checked)}
                                />
                                <span>
                                    <strong>3. {t('admin.advanced.confirm_backup', 'I have created a fresh safety backup and downloaded the DB, Source ZIP & Recovery Key offline')}</strong> (Mandatory)
                                </span>
                            </label>

                            {(upgrade?.needs_upgrade || remoteFeed?.latest) ? (
                                <div className="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-neutral-200">
                                    <span className="text-[11px] text-neutral-500">
                                        {canUpgrade
                                            ? t('admin.advanced.ready_to_upgrade', 'All safety checks passed. Ready to proceed.')
                                            : t('admin.advanced.unlock_hint', 'Complete steps 1–3 above to unlock the upgrade button.')}
                                    </span>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {upgrade?.needs_upgrade ? (
                                            <Button type="button" icon="refresh" onClick={applyUpgrade} busy={busy} disabled={!canUpgrade}>
                                                {t('admin.advanced.apply_upgrade', 'Apply pending upgrade')}
                                            </Button>
                                        ) : null}
                                        {remoteFeed?.latest ? (() => {
                                            const activeRel = (remoteFeed.available || []).find((r) => r.version === selectedVersion) || remoteFeed.latest;
                                            const isCompatible = activeRel?.compatible !== false;
                                            return (
                                                <Button
                                                    type="button"
                                                    icon="download"
                                                    onClick={() => installRemote(activeRel.version)}
                                                    busy={busy}
                                                    disabled={!canUpgrade || !isCompatible}
                                                >
                                                    Download & Upgrade to v{activeRel.version}
                                                </Button>
                                            );
                                        })() : null}
                                    </div>
                                </div>
                            ) : null}
                        </div>

                        {pending.length > 0 ? (
                            <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                <div className="font-semibold mb-1">{t('admin.advanced.pending_patches', 'Pending database patches')}</div>
                                <ul className="list-disc pl-5 space-y-0.5">
                                    {pending.map((p, idx) => (
                                        <li key={idx}><strong>{p.version}</strong> — {p.description}</li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}

                        {remoteError ? <Alert type="error" className="mb-0">{remoteError}</Alert> : null}

                        {remoteFeed ? (
                            remoteFeed.latest ? (() => {
                                const activeRel = (remoteFeed.available || []).find((r) => r.version === selectedVersion) || remoteFeed.latest;
                                const checklist = activeRel?.checklist || [];
                                const isCompatible = activeRel?.compatible !== false;
                                return (
                                    <div className="rounded-2xl border border-violet-200 bg-white shadow-sm overflow-hidden">
                                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-violet-100 bg-gradient-to-r from-violet-50/90 to-indigo-50/60 px-4 py-3">
                                            <div className="flex items-center gap-3">
                                                <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-violet-600 text-xs font-bold text-white shadow-xs">
                                                    v{activeRel.version}
                                                </span>
                                                <div>
                                                    <div className="text-sm font-semibold text-neutral-900">
                                                        {t('admin.advanced.available_release', 'Available release')}: v{activeRel.version}
                                                    </div>
                                                    <div className="text-xs text-neutral-600">
                                                        {[activeRel.size_label, activeRel.released_on].filter(Boolean).join(' · ')}
                                                    </div>
                                                </div>
                                            </div>
                                            <Badge tone={isCompatible ? 'success' : 'danger'}>
                                                {isCompatible ? '✓ Server compatible' : '✕ Compatibility issue'}
                                            </Badge>
                                        </div>
                                        <div className="p-4 space-y-3">
                                            {activeRel.summary ? (
                                                <p className="text-xs leading-relaxed text-neutral-700 mb-0">{activeRel.summary}</p>
                                            ) : null}
                                            {checklist.length > 0 ? (
                                                <div className="rounded-xl border border-neutral-200 bg-neutral-50/60 overflow-hidden">
                                                    <div className="border-b border-neutral-200 bg-neutral-100/70 px-3 py-2 text-[11px] font-semibold uppercase tracking-wide text-neutral-600">
                                                        {t('admin.advanced.compat_checklist', 'Pre-upgrade server & compatibility checklist')}
                                                    </div>
                                                    <div className="divide-y divide-neutral-200/70">
                                                        {checklist.map((item, idx) => (
                                                            <div key={idx} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs">
                                                                <div className="flex items-center gap-2 font-medium text-neutral-800">
                                                                    <span className={`inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full text-[10px] font-bold ${item.ok ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'}`}>
                                                                        {item.ok ? '✓' : '✕'}
                                                                    </span>
                                                                    <span>{item.label}</span>
                                                                </div>
                                                                <span className={item.ok ? 'text-emerald-700 font-medium' : 'text-red-700 font-semibold'}>
                                                                    {item.detail}
                                                                </span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>
                                            ) : null}
                                            {(remoteFeed.available || []).length > 1 ? (
                                                <details className="text-xs text-neutral-700">
                                                    <summary className="cursor-pointer font-medium text-violet-700 hover:text-violet-900">{t('admin.settings.choose_a_specific_version_advanced', 'Choose a specific version (advanced)')}</summary>
                                                    <div className="mt-2">
                                                        <Select value={selectedVersion} onChange={(e) => setSelectedVersion(e.target.value)}>
                                                            {remoteFeed.available.map((rel) => (
                                                                <option key={rel.version} value={rel.version}>
                                                                    v{rel.version} {rel.is_latest ? '(Latest)' : ''} {rel.compatible === false ? '(Incompatible)' : ''} {rel.size_label ? `— ${rel.size_label}` : ''}
                                                                </option>
                                                            ))}
                                                        </Select>
                                                    </div>
                                                </details>
                                            ) : null}
                                        </div>
                                    </div>
                                );
                            })() : (
                                <Alert type="success" className="mb-0">
                                    {t('admin.advanced.latest_installed', 'You are already running the latest published WentoCart release.')}
                                </Alert>
                            )
                        ) : null}
                    </Card>

                    <Card className="space-y-3">
                        <SettingsSectionHead
                            icon="alert-triangle"
                            title={t('admin.advanced.custom_work_title', 'What is safe vs. what needs attention (Custom Work)')}
                            subtitle={t('admin.advanced.custom_work_sub', 'Review carefully before upgrading or restoring.')}
                        />
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 text-xs">
                            <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 space-y-1.5 text-emerald-950">
                                <div className="font-semibold">✓ Safe & Preserved</div>
                                <ul className="list-disc pl-4 space-y-1">
                                    <li><strong>{t('admin.settings.database_data', 'Database data')}</strong>: Catalog, orders, customers, and settings (additive patches only).</li>
                                    <li><strong>{t('admin.settings.custom_extensions', 'Custom extensions')}</strong>: Modules in <code>extensions/</code> and their <code>x_*</code> tables / <code>extension_meta</code>.</li>
                                    <li><strong>{t('admin.settings.custom_themes', 'Custom themes')}</strong>: Installed themes in <code>storage/app/themes/</code> and store theme settings.</li>
                                    <li><strong>{t('admin.settings.config_media', 'Config & media')}</strong>: <code>.env</code>, <code>config/admin-path.php</code>, and <code>storage/app/public/</code>.</li>
                                </ul>
                            </div>
                            <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 space-y-1.5 text-amber-950">
                                <div className="font-semibold">⚠ At Risk (Not Preserved Automatically)</div>
                                <ul className="list-disc pl-4 space-y-1">
                                    <li><strong>{t('admin.settings.custom_core_code_edits', 'Custom core code edits')}</strong>: Direct edits in <code>app/</code>, <code>routes/</code>, <code>resources/</code>, <code>config/</code>, or <code>themes/classic/</code> will be overwritten. Move them into an extension or child theme first.</li>
                                    <li><strong>{t('admin.settings.custom_core_db_edits', 'Custom core DB edits')}</strong>: Manual columns/tables added to core WentoCart tables may conflict with schema patches.</li>
                                    <li><strong>{t('admin.settings.third_party_extensions', 'Third-party extensions')}</strong>: Test custom extensions on staging before upgrading production.</li>
                                </ul>
                            </div>
                        </div>
                    </Card>

                    <div id="backup-download-section" className="scroll-mt-6">
                    <Card className="space-y-4">
                        <SettingsSectionHead
                            icon="shield"
                            title={t('admin.advanced.backup_download', 'Backup & download')}
                            subtitle={t('admin.advanced.backup_download_sub', 'Recommended: Minimal source code (excludes vendor/ & node_modules/) + Full database.')}
                        />
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <Field label={t('admin.advanced.source_scope', 'Source code')}>
                                <Select value={sourceMode} onChange={(e) => setSourceMode(e.target.value)}>
                                    <option value="minimal">{t('admin.advanced.source_minimal', 'Minimal source code (Recommended)')}</option>
                                    <option value="full">{t('admin.advanced.source_full', 'Full source code (includes vendor/)')}</option>
                                    <option value="none">{t('admin.advanced.source_none', 'None (Database only)')}</option>
                                </Select>
                            </Field>
                            <Field label={t('admin.advanced.db_scope', 'Database')}>
                                <Select value={dbMode} onChange={(e) => setDbMode(e.target.value)}>
                                    <option value="full">{t('admin.advanced.db_full', 'Full database (Recommended)')}</option>
                                    <option value="selected">{t('admin.advanced.db_selected', 'Selected tables')}</option>
                                    <option value="none">{t('admin.advanced.db_none', 'None (Source code only)')}</option>
                                </Select>
                            </Field>
                        </div>
                        {dbMode === 'selected' ? (
                            <div className="max-h-44 overflow-y-auto rounded-xl border border-neutral-200 p-3 grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                                {(tables || []).map((tbl) => (
                                    <label key={tbl.name} className="flex items-center gap-2 text-xs text-neutral-700 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={selectedTables.includes(tbl.name)}
                                            onChange={() => toggleTable(tbl.name)}
                                        />
                                        <span className="truncate">{tbl.name}</span>
                                    </label>
                                ))}
                            </div>
                        ) : null}
                        <div className="flex flex-wrap items-center gap-3">
                            <Button
                                type="button"
                                icon="shield"
                                onClick={createBackup}
                                busy={busy}
                                disabled={busy || (sourceMode === 'none' && dbMode === 'none') || (dbMode === 'selected' && selectedTables.length === 0)}
                            >
                                {t('admin.advanced.create_backup', 'Create backup')}
                            </Button>
                        </div>

                        <details className="pt-2 text-xs text-neutral-600">
                            <summary className="cursor-pointer font-medium">
                                {t('admin.advanced.manual_zip_fallback', 'Manual offline upgrade (upload release ZIP)')}
                            </summary>
                            <form onSubmit={uploadPackage} className="mt-3 space-y-3 rounded-xl border border-neutral-200 bg-neutral-50 p-3">
                                <input
                                    type="file"
                                    accept=".zip"
                                    onChange={(e) => setPackageFile(e.target.files?.[0] || null)}
                                    className="block w-full text-sm text-neutral-700"
                                />
                                <label className="block space-y-1">
                                    <span>{t('admin.advanced.release_signature', 'Signature file (.sig), if the release has one')}</span>
                                    <input
                                        type="file"
                                        accept=".sig"
                                        onChange={(e) => setSignatureFile(e.target.files?.[0] || null)}
                                        className="block w-full text-sm text-neutral-700"
                                    />
                                </label>
                                <Button type="submit" variant="secondary" icon="upload" busy={busy} disabled={!canUpgrade || !packageFile}>
                                    {t('admin.advanced.install_release_zip', 'Upload & upgrade')}
                                </Button>
                            </form>
                        </details>
                    </Card>
                    </div>

                    <Card className="space-y-3">
                        <h3 className={cx(ui.sectionTitle, 'mb-0 text-base')}>
                            {t('admin.advanced.saved_backups', 'Safety backups')}
                        </h3>
                        {backups.length === 0 ? (
                            <p className={ui.muted}>{t('admin.advanced.no_backups', 'No backups created yet.')}</p>
                        ) : (
                            <div className="space-y-2">
                                {backups.map((b) => (
                                    <div key={b.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-neutral-200 p-3 text-sm">
                                        <div>
                                            <div className="font-semibold">{b.id}</div>
                                            <div className="text-xs text-neutral-500">
                                                {b.created_at || ''} · v{b.installed_version || b.version || ''}
                                                {b.source_mode ? ` · ${b.source_mode} src` : ''}
                                                {b.db_mode ? ` · ${b.db_mode} db` : ''}
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            {b.database_file ? (
                                                <a
                                                    href={adminUrl(`/admin/platform-upgrade/backups/${encodeURIComponent(b.id)}/download/database`)}
                                                    className="text-xs font-medium text-violet-700 hover:underline"
                                                >
                                                    Download DB
                                                </a>
                                            ) : null}
                                            {b.core_file ? (
                                                <a
                                                    href={adminUrl(`/admin/platform-upgrade/backups/${encodeURIComponent(b.id)}/download/core`)}
                                                    className="text-xs font-medium text-violet-700 hover:underline"
                                                >
                                                    Download Source ZIP
                                                </a>
                                            ) : null}
                                            <a
                                                href={adminUrl(`/admin/platform-upgrade/backups/${encodeURIComponent(b.id)}/download/recovery-key`)}
                                                className="text-xs font-medium text-violet-700 hover:underline"
                                            >
                                                Recovery Key
                                            </a>
                                            <a
                                                href={adminUrl(`/admin/platform-upgrade/backups/${encodeURIComponent(b.id)}/download/instructions`)}
                                                className="text-xs font-medium text-violet-700 hover:underline"
                                            >
                                                Guide
                                            </a>
                                            <Button type="button" variant="secondary" onClick={() => restoreBackup(b.id)} disabled={busy}>
                                                {t('admin.advanced.restore', '1-Click Restore')}
                                            </Button>
                                            <Button type="button" variant="ghost" onClick={() => deleteBackup(b.id)} disabled={busy}>
                                                {t('admin.common.delete', 'Delete')}
                                            </Button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </Card>
                </div>

                <aside className={ui.formSide}>
                    <Card className="space-y-3">
                        <h3 className={cx(ui.sectionTitle, 'mb-0 text-base')}>
                            {t('admin.advanced.emergency_recovery', 'Emergency recovery')}
                        </h3>
                        <p className="text-sm text-neutral-600">
                            {t('admin.advanced.recovery_hint', 'If admin fails to load after an upgrade, open wento-recovery.php (at your shop root, not /admin/) with your recovery token to restore a backup.')}
                        </p>
                        <a
                            href={adminUrl('/wento-recovery.php')}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1.5 text-xs font-semibold text-violet-700 hover:underline"
                        >
                            {t('admin.advanced.open_recovery', 'Open Emergency Recovery (/wento-recovery.php)')}
                        </a>
                        <div className="rounded-lg border border-neutral-200 bg-neutral-50 p-2.5 text-[11px] text-neutral-600 space-y-1">
                            <div className="font-semibold text-neutral-700">{t('admin.settings.cli_restore_command', 'CLI restore command')}</div>
                            <code>php artisan wento:upgrade-restore &lt;backup-id&gt;</code>
                        </div>
                        {logs.length > 0 ? (
                            <div className="border-t border-neutral-100 pt-3 space-y-1.5">
                                <div className="text-xs font-semibold text-neutral-500">{t('admin.advanced.recent_logs', 'Recent upgrade logs')}</div>
                                {logs.slice(0, 6).map((log, i) => (
                                    <div key={i} className="text-xs text-neutral-600">
                                        <strong>{log.version}</strong> [{log.status}] {log.message}
                                    </div>
                                ))}
                            </div>
                        ) : null}
                    </Card>
                </aside>
            </div>
        </div>
    );
}

export default function Advanced({
    tab,
    profiler,
    queries,
    tables,
    saved_queries: savedQueries,
    query_result: queryResult,
    draft_sql: draftSql,
    file_logs: fileLogs,
    file_log_filters: fileLogFilters,
    info,
    maintenance,
    demo,
    millions,
    upgrade,
}) {
    const current = tab || 'profiler';
    const { tools } = usePage().props;

    return (
        <Layout>
            <PageHeader
                title={t('admin.advanced.title', 'Advanced')}
                description={t('admin.advanced.lead', 'Manage system settings, logs, and advanced tools for your store.')}
                crumbs={[
                    { href: '/admin', label: t('admin.nav.dashboard', 'Dashboard') },
                    { label: t('admin.nav.configure', 'Configure') },
                    { label: t('admin.nav.advanced', 'Advanced') },
                ]}
                actions={tools?.maintenance ? (
                    <Badge tone="warning">{t('admin.advanced.shop_closed', 'Shop closed')}</Badge>
                ) : null}
            />
            <AdvancedClubTabs current={current} queryCount={savedQueries?.length} />
            {current === 'queries' ? <QueriesTab tables={tables} saved={savedQueries} result={queryResult} draft_sql={draftSql} /> : null}
            {current === 'files' ? <FileLogTab rows={fileLogs} filters={fileLogFilters} /> : null}
            {current === 'info' ? <InfoTab info={info} /> : null}
            {current === 'maintenance' ? <MaintenanceTab maintenance={maintenance} /> : null}
            {current === 'demo' ? <DemoTab demo={demo} millions={millions} /> : null}
            {current === 'upgrade' ? <UpgradeTab upgrade={upgrade} tables={tables} maintenance={maintenance} /> : null}
            {current === 'profiler' ? <ProfilerTab enabled={profiler} queries={queries} /> : null}
        </Layout>
    );
}
