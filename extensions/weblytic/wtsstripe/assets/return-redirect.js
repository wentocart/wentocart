(function () {
    'use strict';

    var started = false;

    function readConfig() {
        if (window.__WENTO_MODULE_PAGE__ && window.__WENTO_MODULE_PAGE__.config) {
            return window.__WENTO_MODULE_PAGE__.config;
        }
        var nodes = document.querySelectorAll('p, div, span, [class*="text"]');
        for (var i = 0; i < nodes.length; i++) {
            var text = (nodes[i].textContent || '').trim();
            if (text.indexOf('module-config:') === 0) {
                try {
                    return JSON.parse(text.replace('module-config:', ''));
                } catch (e) {
                    return null;
                }
            }
        }
        return null;
    }

    function shopPath(path) {
        var base = (window.__WENTO__ && window.__WENTO__.base_path)
            ? String(window.__WENTO__.base_path).replace(/\/$/, '')
            : '';
        var value = String(path || '');
        if (!value) {
            return base || '/';
        }
        if (/^https?:\/\//i.test(value) || value.indexOf('//') === 0) {
            return value;
        }
        if (value.charAt(0) !== '/') {
            value = '/' + value;
        }
        if (base && (value === base || value.indexOf(base + '/') === 0)) {
            return value;
        }
        return base + value;
    }

    function go() {
        if (started) {
            return;
        }
        var config = readConfig();
        var orderUrl = config && config.order_url ? String(config.order_url) : '';
        if (!orderUrl || orderUrl.charAt(0) !== '/' || orderUrl.indexOf('//') === 0) {
            return;
        }
        started = true;
        window.location.replace(window.location.origin + shopPath(orderUrl));
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', go);
    } else {
        go();
    }
    window.addEventListener('wento:module-page:ready', go);
})();
