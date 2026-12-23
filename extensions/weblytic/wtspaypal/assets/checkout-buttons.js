/**
 * PayPal Smart Buttons on the checkout page (weblytic/wtspaypal).
 *
 * Flow: the shopper clicks the shop's Place order button (so the shop validates the address, terms...). This
 * script then shows PayPal / Pay Later / Venmo / card buttons (and optional card fields). When one is clicked,
 * the PayPal order is created through the shop's own /checkout endpoint (payment-first session, server-side
 * amount), the shopper approves in the PayPal window, and the shop places the order with that payment proof.
 * If the PayPal script cannot load, checkout falls back to the redirect flow.
 */
(function () {
    var EXTENSION_ID = 'weblytic/wtspaypal';
    var state = {
        config: null,
        mount: null,
        sdkKey: '',
        sdkPromise: null,
        sessionToken: '',
        running: null,
    };

    function shopPath(path) {
        var base = (window.__WENTO__ && window.__WENTO__.base_path)
            ? String(window.__WENTO__.base_path).replace(/\/$/, '')
            : '';
        var value = String(path || '');
        if (/^https?:\/\//i.test(value)) {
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

    function xsrfToken() {
        var match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
        return match ? decodeURIComponent(match[1]) : '';
    }

    function shopCurrency() {
        return (window.__WENTO__ && window.__WENTO__.currency) ? String(window.__WENTO__.currency).toUpperCase() : '';
    }

    function jsonHeaders() {
        var headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        var token = xsrfToken();
        if (token) {
            headers['X-XSRF-TOKEN'] = token;
        }
        var currency = shopCurrency();
        if (currency) {
            headers['X-Wento-Currency'] = currency;
        }
        if (window.__WENTO__ && window.__WENTO__.locale) {
            headers['X-Wento-Locale'] = String(window.__WENTO__.locale);
        }
        return headers;
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text) {
            node.textContent = text;
        }
        return node;
    }

    function inlineError(message) {
        var err = new Error(message || 'PayPal payment was not completed.');
        err.inlinePayment = true;
        return err;
    }

    function showError(message) {
        if (!state.mount) {
            return;
        }
        var box = state.mount.querySelector('.wtspaypal-error');
        if (!message) {
            if (box) {
                box.remove();
            }
            return;
        }
        if (!box) {
            box = el('p', 'wtspaypal-error payment-ui-error');
            box.setAttribute('role', 'alert');
            state.mount.appendChild(box);
        }
        box.textContent = message;
    }

    function clearPanel() {
        if (!state.mount) {
            return;
        }
        var panel = state.mount.querySelector('.wtspaypal-panel');
        if (panel) {
            panel.remove();
        }
    }

    function sdkUrl(config) {
        var currency = (config.currency || shopCurrency() || 'USD').toUpperCase();
        var components = ['buttons', 'funding-eligibility'];
        if (config.enable_card_fields) {
            components.push('card-fields');
        }
        var enable = [];
        var disable = [];
        (config.enable_paylater ? enable : disable).push('paylater');
        (config.enable_venmo ? enable : disable).push('venmo');
        if (!config.enable_card_button) {
            disable.push('card');
        }
        var params = [
            'client-id=' + encodeURIComponent(config.client_id),
            'currency=' + encodeURIComponent(currency),
            'intent=' + encodeURIComponent(config.intent === 'authorize' ? 'authorize' : 'capture'),
            'components=' + components.join(','),
        ];
        if (enable.length) {
            params.push('enable-funding=' + enable.join(','));
        }
        if (disable.length) {
            params.push('disable-funding=' + disable.join(','));
        }
        return 'https://www.paypal.com/sdk/js?' + params.join('&');
    }

    function loadSdk(config) {
        var url = sdkUrl(config);
        if (state.sdkPromise && state.sdkKey === url) {
            return state.sdkPromise;
        }
        // Currency or options changed: the SDK must be loaded again with the new query.
        var old = document.querySelector('script[data-wtspaypal-sdk]');
        if (old) {
            old.remove();
            try {
                delete window.paypal;
            } catch (e) {
                window.paypal = undefined;
            }
        }
        state.sdkKey = url;
        state.sdkPromise = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = url;
            script.async = true;
            script.dataset.wtspaypalSdk = '1';
            script.onload = function () {
                if (window.paypal && window.paypal.Buttons) {
                    resolve(window.paypal);
                } else {
                    reject(new Error('PayPal did not load.'));
                }
            };
            script.onerror = function () {
                state.sdkPromise = null;
                reject(new Error('PayPal did not load.'));
            };
            document.head.appendChild(script);
        });
        return state.sdkPromise;
    }

    async function readJson(response) {
        var text = await response.text();
        try {
            return text ? JSON.parse(text) : {};
        } catch (e) {
            return {};
        }
    }

    function errorFrom(data, fallback) {
        if (data && data.errors) {
            var keys = Object.keys(data.errors);
            for (var i = 0; i < keys.length; i++) {
                var list = data.errors[keys[i]];
                if (Array.isArray(list) && list.length) {
                    return String(list[0]);
                }
            }
        }
        return (data && data.message) ? String(data.message) : fallback;
    }

    /** Create the PayPal order through the shop's checkout (payment-first). Returns the PayPal order id. */
    async function createPaypalOrder(payload, funding) {
        showError('');
        await fetch(shopPath('/sanctum/csrf-cookie'), { credentials: 'same-origin' });
        var body = Object.assign({}, payload, {
            payment_proof: undefined,
            session_token: undefined,
            payment_context: Object.assign({}, payload.payment_context || {}, { paypal_funding: funding || 'paypal' }),
        });
        var url = shopPath((state.config && state.config.checkout_url) || '/api/v1/checkout');
        var currency = shopCurrency();
        if (currency) {
            url += (url.indexOf('?') === -1 ? '?' : '&') + 'currency=' + encodeURIComponent(currency);
        }
        var response = await fetch(url, {
            method: 'POST',
            headers: jsonHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });
        var data = await readJson(response);
        if (!response.ok) {
            throw new Error(errorFrom(data, 'PayPal could not be started.'));
        }
        if (data.order && data.order.number) {
            // Already paid (for example a retried session): go to the order.
            window.location.href = shopPath('/order/' + data.order.number);
            throw inlineError('');
        }
        var meta = (data.payment && data.payment.meta) || {};
        var orderId = meta.paypal_order_id || meta.provider_reference || '';
        if (!orderId || !data.session_token) {
            throw new Error(errorFrom(data, 'PayPal could not be started.'));
        }
        state.sessionToken = data.session_token;
        return orderId;
    }

    function renderPanel(paypal, payload, resolve, reject) {
        clearPanel();
        var config = state.config;
        var panel = el('div', 'wtspaypal-panel');
        panel.appendChild(el('p', 'wtspaypal-title', 'Choose how to pay with PayPal'));
        var buttonsBox = el('div', 'wtspaypal-buttons-box');
        panel.appendChild(buttonsBox);
        state.mount.appendChild(panel);

        var settled = false;
        function done(proof) {
            if (settled) {
                return;
            }
            settled = true;
            // The shop's own checkout call sends this session so the order is placed on the approved payment.
            payload.session_token = state.sessionToken;
            panel.classList.add('is-done');
            resolve(proof);
        }
        function fail(err) {
            if (settled) {
                return;
            }
            settled = true;
            clearPanel();
            var message = err && err.message ? err.message : 'PayPal payment was not completed.';
            showError(message);
            reject(inlineError(message));
        }

        var buttonsConfig = {
            style: {
                layout: config.layout || 'vertical',
                color: config.color || 'gold',
                shape: config.shape || 'rect',
                label: config.label || 'paypal',
            },
            createOrder: function (data) {
                return createPaypalOrder(payload, (data && data.paymentSource) || 'paypal');
            },
            onApprove: function (data) {
                done({ paypal_order_id: data.orderID, token: data.orderID });
            },
            onCancel: function () {
                fail(new Error('PayPal was closed before the payment was finished. Click Place order to try again.'));
            },
            onError: function (err) {
                fail(err instanceof Error ? err : new Error('PayPal could not complete the payment. Please try again.'));
            },
        };
        try {
            paypal.Buttons(buttonsConfig).render(buttonsBox);
        } catch (e) {
            fail(new Error('PayPal buttons could not be shown.'));
            return;
        }

        if (config.enable_card_fields && typeof paypal.CardFields === 'function') {
            var cardFields = paypal.CardFields({
                createOrder: function () {
                    return createPaypalOrder(payload, 'card');
                },
                onApprove: function (data) {
                    done({ paypal_order_id: data.orderID, token: data.orderID });
                },
                onError: function (err) {
                    showError((err && err.message) || 'The card was not accepted. Check the details or use another card.');
                },
            });
            if (cardFields.isEligible && cardFields.isEligible()) {
                var cardBox = el('div', 'wtspaypal-card-fields');
                cardBox.appendChild(el('p', 'wtspaypal-or', 'or pay by card'));
                var name = el('div', 'wtspaypal-card-field');
                var number = el('div', 'wtspaypal-card-field');
                var row = el('div', 'wtspaypal-card-row');
                var expiry = el('div', 'wtspaypal-card-field');
                var cvv = el('div', 'wtspaypal-card-field');
                row.appendChild(expiry);
                row.appendChild(cvv);
                cardBox.appendChild(name);
                cardBox.appendChild(number);
                cardBox.appendChild(row);
                var pay = el('button', 'wtspaypal-card-pay', 'Pay by card');
                pay.type = 'button';
                cardBox.appendChild(pay);
                panel.appendChild(cardBox);
                cardFields.NameField().render(name);
                cardFields.NumberField().render(number);
                cardFields.ExpiryField().render(expiry);
                cardFields.CVVField().render(cvv);
                pay.addEventListener('click', function () {
                    showError('');
                    pay.disabled = true;
                    cardFields.submit().catch(function (err) {
                        showError((err && err.message) || 'The card was not accepted. Check the details or use another card.');
                    }).finally(function () {
                        pay.disabled = false;
                    });
                });
            }
        }

        var other = el('button', 'wtspaypal-other', 'Choose another payment method');
        other.type = 'button';
        other.addEventListener('click', function () {
            fail(new Error('Payment not started. Choose a payment method and click Place order.'));
        });
        panel.appendChild(other);

        if (panel.scrollIntoView) {
            panel.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }

    async function confirmBeforeCheckout(payload) {
        if (!state.config || !state.config.client_id || !state.mount) {
            return null;
        }
        showError('');
        var paypal;
        try {
            paypal = await loadSdk(state.config);
        } catch (e) {
            // Fall back to the PayPal redirect: the shop's checkout returns PayPal's approve link.
            return null;
        }
        state.sessionToken = '';

        return new Promise(function (resolve, reject) {
            renderPanel(paypal, payload, resolve, reject);
        });
    }

    function boot(detail) {
        state.mount = detail.mountElement || null;
        state.config = detail.config || {};
        detail.register(EXTENSION_ID, {
            collectContext: function () {
                return {};
            },
            confirmBeforeCheckout: confirmBeforeCheckout,
        });
        // Warm the SDK so the buttons appear quickly after Place order.
        if (state.config.client_id) {
            loadSdk(state.config).catch(function () {});
        }
    }

    document.addEventListener('wento:payment-ui:mount', function (event) {
        var detail = event.detail || {};
        if (detail.extension !== EXTENSION_ID) {
            return;
        }
        boot(detail);
    });

    document.addEventListener('wento:payment-ui:unmount', function (event) {
        var detail = event.detail || {};
        if (detail.extension !== EXTENSION_ID) {
            return;
        }
        clearPanel();
        state.mount = null;
    });
})();
