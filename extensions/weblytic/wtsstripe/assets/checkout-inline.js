(function () {
    var EXTENSION_ID = 'weblytic/wtsstripe';
    var state = {
        config: null,
        mount: null,
        paymentIntentId: '',
        clientSecret: '',
        stripe: null,
        element: null,
        elements: null,
        formType: '',
        mountGeneration: 0,
        prepareTimer: null,
        contextCheckout: null,
    };

    function xsrfToken() {
        var match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
        return match ? decodeURIComponent(match[1]) : '';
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
        return headers;
    }

    function register(detail) {
        detail.register(EXTENSION_ID, {
            collectContext: function () {
                return state.paymentIntentId ? { payment_intent_id: state.paymentIntentId } : {};
            },
            confirmBeforeCheckout: confirmBeforeCheckout,
            confirmAfterOrder: confirmAfterOrder,
        });
    }

    function loadStripeJs() {
        if (window.Stripe) {
            return Promise.resolve(window.Stripe);
        }
        return new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = 'https://js.stripe.com/v3/';
            script.onload = function () { resolve(window.Stripe); };
            script.onerror = function () { reject(new Error('Could not load payment provider.')); };
            document.head.appendChild(script);
        });
    }

    function resolveFormType(config, data) {
        var fromConfig = config && config.form_type ? String(config.form_type) : '';
        var fromData = data && data.form_type ? String(data.form_type) : '';
        if (fromConfig === 'payment' || fromData === 'payment') {
            return 'payment';
        }
        if (fromConfig === 'card' || fromData === 'card') {
            return 'card';
        }
        return 'card';
    }

    function paymentLayout(config, data) {
        var spaced = !!(data && data.spaced_accordion);
        if (!data || data.spaced_accordion === undefined) {
            spaced = !!(config && config.spaced_accordion);
        }
        var layoutName = (data && data.form_layout) || (config && config.form_layout) || 'tabs';
        var layouts = {
            tabs: { type: 'tabs', defaultCollapsed: false },
            accordion: {
                type: 'accordion',
                defaultCollapsed: false,
                radios: false,
                spacedAccordionItems: spaced,
            },
            radio: {
                type: 'accordion',
                defaultCollapsed: false,
                radios: true,
                spacedAccordionItems: spaced,
            },
        };
        return layouts[layoutName] || layouts.tabs;
    }

    function showError(message) {
        if (!state.mount) {
            return;
        }
        var el = state.mount.querySelector('.payment-ui-error');
        if (!message) {
            if (el) {
                el.remove();
            }
            return;
        }
        if (!el) {
            el = document.createElement('p');
            el.className = 'payment-ui-error';
            el.setAttribute('role', 'alert');
            el.setAttribute('aria-live', 'polite');
            state.mount.appendChild(el);
        }
        el.textContent = message;
    }

    function setLoading(isLoading) {
        if (!state.mount) {
            return;
        }
        var loader = state.mount.querySelector('.wtsstripe-checkout-loading');
        if (isLoading) {
            if (!loader) {
                loader = document.createElement('div');
                loader.className = 'wtsstripe-checkout-loading';
                loader.setAttribute('aria-hidden', 'true');
                var spinner = document.createElement('span');
                spinner.className = 'wtsstripe-checkout-loading-spinner';
                var loadingText = document.createElement('span');
                loadingText.textContent = 'Loading payment form…';
                loader.appendChild(spinner);
                loader.appendChild(loadingText);
                var elementWrap = state.mount.querySelector('.wtsstripe-checkout-element');
                if (elementWrap) {
                    elementWrap.appendChild(loader);
                } else {
                    state.mount.appendChild(loader);
                }
            }
            loader.hidden = false;
            return;
        }
        if (loader) {
            loader.hidden = true;
        }
    }

    function paymentError(message) {
        showError(message);
        var err = new Error(message);
        err.inlinePayment = true;
        throw err;
    }

    function bindElementValidation() {
        if (!state.element) {
            return;
        }
        state.element.on('change', function (event) {
            if (event.error) {
                showError(event.error.message);
                return;
            }
            showError('');
        });
    }

    function clearMountedElement() {
        if (state.element) {
            try {
                state.element.unmount();
            } catch (e) {
                // Ignore stale unmount errors.
            }
            state.element = null;
        }
        state.elements = null;
    }

    function renderShell(formType) {
        if (!state.mount) {
            return;
        }
        while (state.mount.firstChild) {
            state.mount.removeChild(state.mount.firstChild);
        }
        if (state.config && state.config.test_mode) {
            var hint = document.createElement('div');
            hint.className = 'wtsstripe-test-hint';
            hint.setAttribute('role', 'note');
            var hintLabel = document.createElement('span');
            hintLabel.className = 'wtsstripe-test-hint-label';
            hintLabel.textContent = 'Test mode';
            var hintCards = document.createElement('span');
            hintCards.className = 'wtsstripe-test-hint-cards';
            var cardOk = document.createElement('code');
            cardOk.textContent = '4242 4242 4242 4242';
            var cardFail = document.createElement('code');
            cardFail.textContent = '4000 0000 0000 3063';
            hintCards.appendChild(cardOk);
            hintCards.appendChild(cardFail);
            var hintNote = document.createElement('span');
            hintNote.className = 'wtsstripe-test-hint-note';
            hintNote.textContent = 'Any expiry or CVC works.';
            hint.appendChild(hintLabel);
            hint.appendChild(hintCards);
            hint.appendChild(hintNote);
            state.mount.appendChild(hint);
        }
        var elementWrap = document.createElement('div');
        elementWrap.className = 'wtsstripe-checkout-element'
            + (formType === 'payment' ? ' wtsstripe-checkout-element--payment' : ' wtsstripe-checkout-element--card');
        state.mount.appendChild(elementWrap);
        state.elementMount = elementWrap;
        setLoading(true);
    }

    function mountStripeElement(data, generation) {
        if (generation !== state.mountGeneration || !state.elementMount) {
            return;
        }

        var formType = resolveFormType(state.config, data);
        state.formType = formType;
        clearMountedElement();

        var theme = (data && data.form_theme) || (state.config && state.config.form_theme) || 'stripe';
        var publishableKey = (data && data.publishable_key) || (state.config && state.config.publishable_key);

        state.saveCard = (data && data.save_card) || 'off';
        if (formType === 'payment') {
            var elementsOptions = {
                clientSecret: state.clientSecret,
                appearance: { theme: theme },
            };
            // Saved cards and the "save for next time" box come from Stripe's customer session.
            if (data && data.customer_session_client_secret) {
                elementsOptions.customerSessionClientSecret = data.customer_session_client_secret;
            }
            state.elements = state.stripe.elements(elementsOptions);
            state.element = state.elements.create('payment', { layout: paymentLayout(state.config, data) });
        } else {
            state.elements = state.stripe.elements({
                appearance: { theme: theme },
            });
            state.element = state.elements.create('card');
        }

        state.element.mount(state.elementMount);
        renderSaveCardControl(formType);
        bindElementValidation();
        setLoading(false);
    }

    function renderSaveCardControl(formType) {
        if (!state.mount) {
            return;
        }
        var old = state.mount.querySelector('.wtsstripe-save-card');
        if (old) {
            old.remove();
        }
        state.saveCardInput = null;
        var wrap;
        if (state.saveCard === 'required') {
            wrap = document.createElement('p');
            wrap.className = 'wtsstripe-save-card wtsstripe-save-card--note';
            wrap.textContent = 'Your payment details are kept securely by Stripe so subscription renewals can be charged automatically.';
        } else if (state.saveCard === 'optional' && formType === 'card') {
            // The Payment element draws its own checkbox; the Card element needs ours.
            wrap = document.createElement('label');
            wrap.className = 'wtsstripe-save-card';
            var input = document.createElement('input');
            input.type = 'checkbox';
            input.name = 'wtsstripe_save_card';
            var text = document.createElement('span');
            text.textContent = 'Save card for next time';
            wrap.appendChild(input);
            wrap.appendChild(text);
            state.saveCardInput = input;
        } else {
            return;
        }
        if (state.elementMount && state.elementMount.parentNode === state.mount) {
            state.mount.insertBefore(wrap, state.elementMount.nextSibling);
        } else {
            state.mount.appendChild(wrap);
        }
    }

    function cardConfirmData() {
        var data = { payment_method: { card: state.element } };
        if (state.saveCardInput && state.saveCardInput.checked) {
            data.setup_future_usage = 'off_session';
        }
        return data;
    }

    async function readJson(response) {
        var text = await response.text();
        try {
            return text ? JSON.parse(text) : {};
        } catch (err) {
            throw new Error(
                response.ok
                    ? 'Payment API returned an unexpected response.'
                    : 'Could not reach Stripe payment API from this shop URL.'
            );
        }
    }

    async function prepareIntent(checkoutContext, generation) {
        if (generation !== state.mountGeneration) {
            return;
        }

        showError('');
        setLoading(true);

        await fetch(shopPath('/sanctum/csrf-cookie'), { credentials: 'same-origin' });
        if (generation !== state.mountGeneration) {
            return;
        }

        var intentUrl = shopPath(
            (state.config && state.config.intent_url) || '/api/v1/modules/weblytic/wtsstripe/intent'
        );
        var response = await fetch(intentUrl, {
            method: 'POST',
            headers: jsonHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify(Object.assign({}, checkoutContext || {}, {
                payment_method_id: checkoutContext.payment_method_id,
                payment_intent_id: state.paymentIntentId || '',
            })),
        });
        var data = await readJson(response);

        if (generation !== state.mountGeneration) {
            return;
        }

        if (!response.ok || !data || !data.ok || !data.client_secret) {
            setLoading(false);
            throw new Error((data && data.message) || 'Could not prepare payment.');
        }

        state.paymentIntentId = data.payment_intent_id || '';
        state.clientSecret = data.client_secret || '';
        state.contextCheckout = checkoutContext;

        var formType = resolveFormType(state.config, data);
        if (formType !== state.formType && state.elementMount) {
            renderShell(formType);
        }
        state.formType = formType;

        var StripeCtor = await loadStripeJs();
        if (generation !== state.mountGeneration) {
            return;
        }

        state.stripe = StripeCtor(data.publishable_key || publishableKeyFromConfig());
        mountStripeElement(data, generation);
    }

    function publishableKeyFromConfig() {
        return state.config && state.config.publishable_key ? state.config.publishable_key : '';
    }

    function schedulePrepareIntent(checkoutContext, delayMs) {
        if (state.prepareTimer) {
            clearTimeout(state.prepareTimer);
        }
        var generation = state.mountGeneration;
        state.prepareTimer = setTimeout(function () {
            state.prepareTimer = null;
            prepareIntent(checkoutContext, generation).catch(function (err) {
                if (generation !== state.mountGeneration) {
                    return;
                }
                setLoading(false);
                showError(err.message || 'Payment UI could not be loaded.');
            });
        }, delayMs || 0);
    }

    async function boot(detail) {
        state.config = detail.config || {};
        state.mount = detail.mountElement;
        state.mountGeneration += 1;
        state.contextCheckout = detail.checkoutContext || {};
        var generation = state.mountGeneration;
        var initialFormType = resolveFormType(state.config, null);

        register(detail);
        renderShell(initialFormType);

        schedulePrepareIntent(detail.checkoutContext || {}, 0);
    }

    function teardown() {
        if (state.prepareTimer) {
            clearTimeout(state.prepareTimer);
            state.prepareTimer = null;
        }
        clearMountedElement();
        state = {
            config: null,
            mount: null,
            paymentIntentId: '',
            clientSecret: '',
            stripe: null,
            element: null,
            elements: null,
            formType: '',
            mountGeneration: state.mountGeneration + 1,
            prepareTimer: null,
            contextCheckout: null,
        };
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

    async function confirmBeforeCheckout() {
        if (!state.stripe) {
            paymentError('Payment UI is not ready yet.');
        }
        var clientSecret = state.clientSecret;
        if (!clientSecret) {
            paymentError('Payment UI is not ready yet.');
        }
        var confirm = state.formType === 'card'
            ? state.stripe.confirmCardPayment(clientSecret, cardConfirmData())
            : state.stripe.confirmPayment({
                elements: state.elements,
                confirmParams: { return_url: window.location.origin + shopPath('/checkout') },
                redirect: 'if_required',
            });
        var result = await confirm;
        if (result.error) {
            paymentError(result.error.message || 'Payment failed.');
        }
        var intent = result.paymentIntent;
        var intentId = (intent && intent.id) || state.paymentIntentId;
        if (!intentId) {
            paymentError('Payment could not be confirmed.');
        }
        state.paymentIntentId = intentId;
        return { payment_intent_id: intentId };
    }

    async function confirmAfterOrder(order, paymentMeta) {
        if (!state.stripe) {
            paymentError('Payment UI is not ready yet.');
        }
        var clientSecret = paymentMeta.client_secret || state.clientSecret;
        if (!clientSecret) {
            paymentError('Payment UI is not ready yet.');
        }
        if (paymentMeta.payment_intent) {
            state.paymentIntentId = paymentMeta.payment_intent;
        }
        var confirm = state.formType === 'card'
            ? state.stripe.confirmCardPayment(clientSecret, cardConfirmData())
            : state.stripe.confirmPayment({
                elements: state.elements,
                confirmParams: { return_url: window.location.origin + shopPath('/order/' + order.number) },
                redirect: 'if_required',
            });
        var result = await confirm;
        if (result.error) {
            paymentError(result.error.message || 'Payment failed.');
        }
        var intent = result.paymentIntent;
        var intentId = (intent && intent.id) || state.paymentIntentId;
        if (!intentId) {
            return { ok: true, redirect: shopPath('/order/' + order.number) };
        }
        await fetch(shopPath('/sanctum/csrf-cookie'), { credentials: 'same-origin' });
        var completeUrl = shopPath(
            (state.config && state.config.complete_url) || '/api/v1/modules/weblytic/wtsstripe/complete'
        );
        var completeResponse = await fetch(completeUrl, {
            method: 'POST',
            headers: jsonHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({
                session_token: paymentMeta.session_token || '',
                payment_intent: intentId,
                order: order && order.number ? order.number : undefined,
            }),
        });
        var completeData = await readJson(completeResponse);
        if (!completeResponse.ok || !completeData || !completeData.ok) {
            paymentError((completeData && completeData.message) || 'Payment confirmation failed.');
        }
        return { ok: true, redirect: shopPath(completeData.redirect || ('/order/' + order.number)) };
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
        teardown();
    });

    document.addEventListener('wento:payment-ui:context', function (event) {
        var detail = event.detail || {};
        if (detail.extension !== EXTENSION_ID || !state.mount || !state.config) {
            return;
        }
        var nextContext = detail.checkoutContext || {};
        var prevContext = state.contextCheckout || {};
        var shippingChanged = String(nextContext.shipping_method_id || '') !== String(prevContext.shipping_method_id || '');
        var emailChanged = String(nextContext.email || '') !== String(prevContext.email || '');
        var addressChanged = JSON.stringify(nextContext.shipping_address || {}) !== JSON.stringify(prevContext.shipping_address || {})
            || JSON.stringify(nextContext.billing_address || {}) !== JSON.stringify(prevContext.billing_address || {});

        if (!shippingChanged && !emailChanged && !addressChanged) {
            return;
        }

        schedulePrepareIntent(nextContext, 250);
    });
})();
