/**
 * PayPal Pay Later messages on product and cart pages (weblytic/wtspaypal).
 * The shop renders <div id="wtspaypal-paylater-product|cart" data-client-id data-amount data-currency data-placement>.
 */
(function () {
    var SDK_ATTR = 'data-wtspaypal-messages-sdk';

    function loadSdk(clientId, currency) {
        // The checkout buttons script may already have loaded the SDK with the messages component missing,
        // so this one uses its own namespace.
        if (window.wtspaypalMessages && window.wtspaypalMessages.Messages) {
            return Promise.resolve(window.wtspaypalMessages);
        }
        var existing = document.querySelector('script[' + SDK_ATTR + ']');
        if (existing && existing.dataset.loaded === '1') {
            return Promise.resolve(window.wtspaypalMessages);
        }
        return new Promise(function (resolve, reject) {
            var script = existing || document.createElement('script');
            script.addEventListener('load', function () {
                script.dataset.loaded = '1';
                resolve(window.wtspaypalMessages);
            });
            script.addEventListener('error', function () { reject(new Error('PayPal messages did not load.')); });
            if (!existing) {
                script.src = 'https://www.paypal.com/sdk/js?client-id=' + encodeURIComponent(clientId)
                    + '&currency=' + encodeURIComponent(currency || 'USD')
                    + '&components=messages';
                script.async = true;
                script.setAttribute(SDK_ATTR, '1');
                script.setAttribute('data-namespace', 'wtspaypalMessages');
                document.head.appendChild(script);
            }
        });
    }

    function render() {
        var nodes = document.querySelectorAll('[id^="wtspaypal-paylater-"]');
        nodes.forEach(function (node) {
            var clientId = node.getAttribute('data-client-id');
            var amount = node.getAttribute('data-amount');
            if (!clientId || !amount || node.dataset.rendered === amount) {
                return;
            }
            node.dataset.rendered = amount;
            loadSdk(clientId, node.getAttribute('data-currency')).then(function (sdk) {
                if (!sdk || !sdk.Messages) {
                    return;
                }
                sdk.Messages({
                    amount: parseFloat(amount),
                    placement: node.getAttribute('data-placement') === 'cart' ? 'cart' : 'product',
                    style: { layout: 'text', logo: { type: 'inline' }, text: { size: 12 } },
                }).render(node);
            }).catch(function () {
                node.dataset.rendered = '';
            });
        });
    }

    render();
    window.addEventListener('wento:widget', function (event) {
        var id = event.detail && event.detail.id ? String(event.detail.id) : '';
        if (id.indexOf('wtspaypal-paylater-') === 0) {
            setTimeout(render, 0);
        }
    });
})();
