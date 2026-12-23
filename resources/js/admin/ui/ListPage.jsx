import { ui, cx } from './classes';
import { Table } from './Table';
import Pagination from './Pagination';
import { t } from './i18n';
import Button from './Button';
import Icon from './Icon';
import { hasActiveFilters } from './FilterReset';

export function ListPanel({ tabs, filters, bulk, children, footer, className, table = true }) {
    return (
        <div className={cx(ui.listPanel, className)}>
            {tabs}
            {filters}
            {bulk}
            <div className={table ? ui.tableWrap : undefined}>{children}</div>
            {footer}
        </div>
    );
}

export function EmptyState({ children = t('admin.common.no_records', 'No records yet.'), colSpan = 8 }) {
    return (
        <tr>
            <td colSpan={colSpan}>
                <div className={ui.empty}>{children}</div>
            </td>
        </tr>
    );
}

/**
 * Empty list row that knows why it is empty.
 * - Filters applied and nothing matches: "No results" with a clear-filters link.
 * - Nothing at all yet: a short reason this list matters plus the next action(s).
 */
export function GetStartedState({
    colSpan = 8,
    query = {},
    clearHref,
    ignore,
    icon = 'sparkles',
    title,
    text,
    actions = null,
    noResults = t('admin.common.no_results_match', 'No results match these filters.'),
}) {
    if (hasActiveFilters(query, ignore ? { ignore } : undefined)) {
        return (
            <EmptyState colSpan={colSpan}>
                <span>{noResults}</span>
                {clearHref ? (
                    <>
                        {' '}
                        <Button variant="link" href={clearHref}>{t('admin.common.clear_filters', 'Clear filters')}</Button>
                    </>
                ) : null}
            </EmptyState>
        );
    }

    return (
        <tr>
            <td colSpan={colSpan} className="p-4">
                <div className={ui.emptyPanel}>
                    <span className={ui.emptyPanelIcon} aria-hidden="true">
                        <Icon name={icon} className="h-6 w-6" />
                    </span>
                    <div className="min-w-0 max-w-xl">
                        {title ? <h3 className="text-base font-semibold text-neutral-900">{title}</h3> : null}
                        {text ? <p className="mt-1 text-sm text-neutral-500">{text}</p> : null}
                        {actions ? <div className="mt-4 flex flex-wrap items-center justify-center gap-2 sm:justify-start">{actions}</div> : null}
                    </div>
                </div>
            </td>
        </tr>
    );
}

export function DataTable({ children, className }) {
    return <Table className={className}>{children}</Table>;
}

export function ListFooter({ left, pagination, query }) {
    return (
        <div className={ui.listFooter}>
            <div className={cx(ui.row, 'min-w-0 flex-1')}>
                {left ?? (
                    pagination ? (
                        <span>
                            {t('admin.common.showing', 'Showing')} {pagination.from || 0} {t('admin.common.to', 'to')} {pagination.to || 0}
                            {pagination.total != null ? (
                                <> {t('admin.common.of', 'of')}{' '}{Number(pagination.total || 0).toLocaleString()} {t('admin.common.results', 'results')}</>
                            ) : (
                                <> {t('admin.common.on_this_page', 'on this page')}</>
                            )}
                        </span>
                    ) : null
                )}
            </div>
            <Pagination paginator={pagination} query={query} inline />
        </div>
    );
}
