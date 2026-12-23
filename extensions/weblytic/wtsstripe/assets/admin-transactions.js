/* Column filters under the transactions table. This admin build does not
   render list.column.filter, so the extension adds the row itself. */
(function () {
    function pageData() {
        var node = document.querySelector('script[data-page="app"]');
        if (!node) {
            return null;
        }
        try {
            return JSON.parse(node.textContent || '');
        } catch (error) {
            return null;
        }
    }

    var fallbackColumns = [
        { key: 'number', label: 'Order', filter: { type: 'text', param: 'number', placeholder: 'Order #' } },
        { key: 'email', label: 'Customer', filter: { type: 'text', param: 'email', placeholder: 'Email' } },
        { key: 'total', label: 'Amount', filter: { type: 'range', min_param: 'total_min', max_param: 'total_max' } },
        { key: 'payment_status', label: 'Payment', filter: { type: 'select', param: 'payment_status', options: [
            { value: 'paid', label: 'Paid' },
            { value: 'pending', label: 'Pending' },
            { value: 'authorized', label: 'Authorized' },
            { value: 'partial', label: 'Partial' },
            { value: 'failed', label: 'Failed' },
            { value: 'cancelled', label: 'Cancelled' },
            { value: 'refunded', label: 'Refunded' },
        ] } },
        { key: 'stripe_status', label: 'Gateway status', filter: { type: 'text', param: 'stripe_status', placeholder: 'Gateway status' } },
        { key: 'card', label: 'Method', filter: { type: 'text', param: 'card', placeholder: 'Last 4 / brand' } },
        { key: 'intent', label: 'Payment intent', filter: { type: 'text', param: 'intent', placeholder: 'Payment intent' } },
        { key: 'created_at', label: 'Date', filter: { type: 'date', param: 'created_at' } },
    ];

    function transactionList() {
        if (window.location.pathname.indexOf('/wtsstripe/transaction') === -1) {
            return null;
        }
        var data = pageData();
        var list = data && data.props && data.props.document && data.props.document.list;
        if (list && Array.isArray(list.columns) && list.columns.some(function (column) { return column && column.filter; })) {
            return list;
        }

        return { columns: fallbackColumns, filters: {} };
    }

    function fieldStyle() {
        return 'width:100%;box-sizing:border-box;height:32px;border:1px solid #e4e4e7;border-radius:6px;padding:0 8px;font-size:12px;background:#fff;color:#171717;';
    }

    function read(list, params, key) {
        var saved = list.filters && list.filters[key];
        if (saved != null && String(saved) !== '') {
            return String(saved);
        }

        return params.get(key) || '';
    }

    function visit(params) {
        params.set('page', '1');
        var query = params.toString();
        var next = window.location.pathname + (query ? '?' + query : '');
        var current = window.location.pathname + window.location.search;
        if (next !== current) {
            window.location.assign(next);
        }
    }

    function addViewButtons() {
        if (window.location.pathname.indexOf('/wtsstripe/transaction') === -1) {
            return;
        }
        var data = pageData();
        var list = data && data.props && data.props.document && data.props.document.list;
        var rows = list && Array.isArray(list.rows) ? list.rows : [];

        var adminAt = window.location.pathname.indexOf('/admin/');
        var base = adminAt >= 0 ? window.location.pathname.slice(0, adminAt) : '';
        var tbodyRows = document.querySelectorAll('main table tbody tr');
        tbodyRows.forEach(function (tr, index) {
            var cells = tr.querySelectorAll('td');
            if (cells.length < 2) {
                return;
            }
            var action = cells[cells.length - 1];
            if (action.querySelector('[data-stripe-view]')) {
                return;
            }
            var orderId = rows[index] && rows[index].id;
            if (!orderId) {
                return;
            }
            action.textContent = '';
            var link = document.createElement('a');
            link.setAttribute('data-stripe-view', '1');
            link.href = base + '/admin/orders/' + orderId;
            link.textContent = 'View';
            link.style.cssText = 'display:inline-flex;align-items:center;height:32px;padding:0 12px;border:1px solid #e4e4e7;border-radius:8px;background:#fff;font-size:13px;font-weight:500;color:#171717;text-decoration:none;';
            action.appendChild(link);
        });
    }

    function injectStyles() {
        if (document.getElementById('wtsstripe-transactions-style')) {
            return;
        }
        var style = document.createElement('style');
        style.id = 'wtsstripe-transactions-style';
        style.textContent = '';
        document.head.appendChild(style);
    }

    function goToPage(targetPage, targetPerPage) {
        var params = new URLSearchParams(window.location.search);
        if (targetPage != null) {
            params.set('page', String(targetPage));
        }
        if (targetPerPage != null) {
            params.set('per_page', String(targetPerPage));
            params.set('page', '1');
        }
        var query = params.toString();
        var next = window.location.pathname + (query ? '?' + query : '');
        var current = window.location.pathname + window.location.search;
        if (next !== current) {
            window.location.assign(next);
        }
    }

    function mountPagination(list) {
        if (!list) {
            return;
        }
        if (document.getElementById('wtsstripe-pagination-bar')) {
            return;
        }
        var table = document.querySelector('main table');
        if (!table) {
            return;
        }

        var total = Number(list.total != null ? list.total : (list.rows ? list.rows.length : 0));
        var perPage = Number(list.per_page || 25);
        var page = Number(list.page || 1);
        var lastPage = Number(list.last_page || Math.max(1, Math.ceil(total / perPage)));
        var perPageOptions = list.per_page_options || [10, 25, 50, 100];
        var rowsCount = Array.isArray(list.rows) ? list.rows.length : 0;

        var footerContainer = null;
        var spans = document.querySelectorAll('main span, main p');
        for (var i = 0; i < spans.length; i++) {
            var text = (spans[i].textContent || '').trim();
            if (text.indexOf('on this page') !== -1 && spans[i].children.length === 0) {
                footerContainer = spans[i].parentElement;
                break;
            }
        }

        var bar = document.createElement('div');
        bar.id = 'wtsstripe-pagination-bar';
        bar.style.cssText = 'width:100%;box-sizing:border-box;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:16px;margin-top:12px;padding:8px 0;font-size:13px;color:#52525b;';

        var left = document.createElement('div');
        left.style.cssText = 'display:flex;align-items:center;';

        var from = total === 0 ? 0 : (page - 1) * perPage + 1;
        var to = total === 0 ? 0 : Math.min(total, from + rowsCount - 1);
        var info = document.createElement('span');
        info.textContent = total > 0 ? ('Showing ' + from + '–' + to + ' of ' + total + ' transactions') : '0 transactions found';
        info.style.fontWeight = '500';
        left.appendChild(info);
        bar.appendChild(left);

        var right = document.createElement('div');
        right.style.cssText = 'display:flex;align-items:center;gap:12px;margin-left:auto;flex-wrap:wrap;';

        var perPageWrap = document.createElement('label');
        perPageWrap.style.cssText = 'display:inline-flex;align-items:center;gap:6px;font-size:12px;color:#71717a;';
        perPageWrap.textContent = 'Per page:';
        var select = document.createElement('select');
        select.style.cssText = 'height:32px;padding:0 8px;border:1px solid #e4e4e7;border-radius:6px;background:#fff;font-size:12px;color:#171717;cursor:pointer;';
        perPageOptions.forEach(function (opt) {
            var option = document.createElement('option');
            option.value = String(opt);
            option.textContent = String(opt);
            if (opt === perPage) {
                option.selected = true;
            }
            select.appendChild(option);
        });
        select.addEventListener('change', function () {
            goToPage(1, select.value);
        });
        perPageWrap.appendChild(select);
        right.appendChild(perPageWrap);

        var btnGroup = document.createElement('div');
        btnGroup.style.cssText = 'display:inline-flex;align-items:center;gap:4px;';

        function createPageBtn(label, targetPage, disabled, active) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = label;
            btn.style.cssText = 'min-width:32px;height:32px;padding:0 10px;border:1px solid ' + (active ? '#171717' : '#e4e4e7') + ';border-radius:6px;background:' + (active ? '#171717' : '#fff') + ';color:' + (active ? '#fff' : '#171717') + ';font-size:12px;font-weight:500;cursor:' + (disabled ? 'not-allowed' : 'pointer') + ';opacity:' + (disabled ? '0.45' : '1') + ';display:inline-flex;align-items:center;justify-content:center;';
            if (disabled) {
                btn.disabled = true;
            } else {
                btn.addEventListener('click', function () {
                    goToPage(targetPage);
                });
            }
            return btn;
        }

        btnGroup.appendChild(createPageBtn('‹ Prev', page - 1, page <= 1, false));

        var startPage = Math.max(1, page - 2);
        var endPage = Math.min(lastPage, page + 2);
        if (startPage > 1) {
            btnGroup.appendChild(createPageBtn('1', 1, false, page === 1));
            if (startPage > 2) {
                var dots1 = document.createElement('span');
                dots1.textContent = '…';
                dots1.style.padding = '0 4px';
                dots1.style.color = '#a1a1aa';
                btnGroup.appendChild(dots1);
            }
        }

        for (var p = startPage; p <= endPage; p++) {
            btnGroup.appendChild(createPageBtn(String(p), p, false, p === page));
        }

        if (endPage < lastPage) {
            if (endPage < lastPage - 1) {
                var dots2 = document.createElement('span');
                dots2.textContent = '…';
                dots2.style.padding = '0 4px';
                dots2.style.color = '#a1a1aa';
                btnGroup.appendChild(dots2);
            }
            btnGroup.appendChild(createPageBtn(String(lastPage), lastPage, false, page === lastPage));
        }

        btnGroup.appendChild(createPageBtn('Next ›', page + 1, page >= lastPage, false));
        right.appendChild(btnGroup);
        bar.appendChild(right);

        if (footerContainer && footerContainer.parentNode) {
            footerContainer.style.display = 'none';
            footerContainer.parentNode.insertBefore(bar, footerContainer.nextSibling);
        } else if (table.parentNode) {
            table.parentNode.appendChild(bar);
        }
    }

    function mount() {
        addViewButtons();
        var list = transactionList();
        if (!list) {
            return;
        }
        injectStyles();
        mountPagination(list);
        var head = document.querySelector('main table thead');
        if (!head || head.querySelector('[data-stripe-filters]')) {
            return;
        }
        var header = head.querySelector('tr');
        if (!header) {
            return;
        }

        var headerThs = header.querySelectorAll('th');
        var params = new URLSearchParams(window.location.search);
        var timers = {};
        var row = document.createElement('tr');
        row.setAttribute('data-stripe-filters', '1');

        function applyOne(name, value) {
            var next = new URLSearchParams(window.location.search);
            if (value === '') {
                next.delete(name);
            } else {
                next.set(name, value);
            }
            visit(next);
        }

        list.columns.forEach(function (column, colIndex) {
            var cell = document.createElement('th');
            cell.style.padding = '6px 8px';
            cell.style.background = '#fff';
            cell.style.verticalAlign = 'middle';
            var filter = column.filter;
            if (!filter) {
                row.appendChild(cell);
                return;
            }

            if (filter.type === 'range') {
                var wrap = document.createElement('div');
                wrap.style.display = 'flex';
                wrap.style.flexDirection = 'column';
                wrap.style.gap = '4px';
                [['min_param', 'Min'], ['max_param', 'Max']].forEach(function (pair) {
                    var name = filter[pair[0]];
                    var input = document.createElement('input');
                    input.type = 'text';
                    input.inputMode = 'decimal';
                    input.placeholder = pair[1];
                    input.value = read(list, params, name);
                    input.setAttribute('aria-label', (column.label || 'Amount') + ' ' + pair[1]);
                    input.style.cssText = fieldStyle();
                    input.addEventListener('input', function () {
                        window.clearTimeout(timers[name]);
                        timers[name] = window.setTimeout(function () {
                            applyOne(name, input.value.trim());
                        }, 1500);
                    });
                    input.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            window.clearTimeout(timers[name]);
                            applyOne(name, input.value.trim());
                        }
                    });
                    wrap.appendChild(input);
                });
                cell.appendChild(wrap);
            } else if (filter.type === 'select') {
                var select = document.createElement('select');
                var name = filter.param || column.key;
                select.style.cssText = fieldStyle();
                select.setAttribute('aria-label', column.label || name);
                var all = document.createElement('option');
                all.value = '';
                all.textContent = 'All';
                select.appendChild(all);
                (filter.options || []).forEach(function (option) {
                    var item = document.createElement('option');
                    item.value = option.value;
                    item.textContent = option.label;
                    select.appendChild(item);
                });
                select.value = read(list, params, name);
                select.addEventListener('change', function () {
                    applyOne(name, select.value);
                });
                cell.appendChild(select);
            } else if (filter.type === 'date') {
                var date = document.createElement('input');
                var dateName = filter.param || column.key;
                date.type = 'date';
                date.style.cssText = fieldStyle();
                date.value = read(list, params, dateName);
                date.setAttribute('aria-label', column.label || dateName);
                date.addEventListener('change', function () {
                    applyOne(dateName, date.value);
                });
                cell.appendChild(date);
            } else {
                var text = document.createElement('input');
                var textName = filter.param || column.key;
                text.type = 'text';
                text.placeholder = filter.placeholder || column.label || '';
                text.value = read(list, params, textName);
                text.setAttribute('aria-label', column.label || textName);
                text.style.cssText = fieldStyle();
                text.addEventListener('input', function () {
                    window.clearTimeout(timers[textName]);
                    timers[textName] = window.setTimeout(function () {
                        applyOne(textName, text.value.trim());
                    }, 1500);
                });
                text.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        window.clearTimeout(timers[textName]);
                        applyOne(textName, text.value.trim());
                    }
                });
                cell.appendChild(text);
            }
            row.appendChild(cell);
        });

        var actions = document.createElement('th');
        actions.style.padding = '6px 8px';
        actions.style.background = '#fff';
        var reset = document.createElement('button');
        reset.type = 'button';
        reset.textContent = 'Reset';
        reset.style.cssText = 'height:32px;padding:0 10px;border:1px solid #e4e4e7;border-radius:6px;background:#fff;font-size:12px;cursor:pointer;';
        reset.addEventListener('click', function () {
            var next = new URLSearchParams(window.location.search);
            list.columns.forEach(function (column) {
                var filter = column.filter;
                if (!filter) {
                    return;
                }
                if (filter.type === 'range') {
                    next.delete(filter.min_param);
                    next.delete(filter.max_param);
                } else {
                    next.delete(filter.param || column.key);
                }
            });
            visit(next);
        });
        actions.appendChild(reset);
        row.appendChild(actions);
        header.insertAdjacentElement('afterend', row);
    }

    function boot() {
        mount();
        var rafPending = false;
        new MutationObserver(function () {
            if (!rafPending) {
                rafPending = true;
                requestAnimationFrame(function () {
                    rafPending = false;
                    mount();
                });
            }
        }).observe(document.documentElement, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
