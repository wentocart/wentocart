(function () {
  function readConfig() {
    if (window.__WENTO_MODULE_PAGE__ && window.__WENTO_MODULE_PAGE__.config) {
      return window.__WENTO_MODULE_PAGE__.config;
    }
    var nodes = document.querySelectorAll('[class*="text"], p, div');
    for (var i = 0; i < nodes.length; i++) {
      var text = nodes[i].textContent || '';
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

  function loadStripeJs(callback) {
    if (window.Stripe) {
      callback();
      return;
    }
    var script = document.createElement('script');
    script.src = 'https://js.stripe.com/v3/';
    script.onload = callback;
    document.head.appendChild(script);
  }

  function xsrfToken() {
    var match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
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

  function postComplete(config, intentId) {
    return fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' })
      .then(function () {
        var headers = {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        };
        var token = xsrfToken();
        if (token) {
          headers['X-XSRF-TOKEN'] = token;
        }
        return fetch(config.completeUrl, {
          method: 'POST',
          headers: headers,
          credentials: 'same-origin',
          body: JSON.stringify({ order: config.order, payment_intent: intentId }),
        });
      })
      .then(function (response) {
        return response.json().then(function (body) {
          return { response: response, body: body };
        });
      });
  }

  function paymentLayout(config) {
    var spaced = !!config.spacedAccordion;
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

    return layouts[config.formLayout] || layouts.tabs;
  }

  function boot() {
    var rootId = (window.__WENTO_MODULE_PAGE__ && window.__WENTO_MODULE_PAGE__.mount) || 'wtsstripe-pay-root';
    var root = document.getElementById(rootId);
    var config = readConfig();
    if (!root || !config || !config.publishableKey || !config.clientSecret) {
      return;
    }

    var errorEl = document.createElement('div');
    errorEl.className = 'stripe-pay-error';
    root.appendChild(errorEl);

    if (config.savedPaymentMethod) {
      bootSavedMethod(root, config, errorEl);
      return;
    }

    var submit = document.createElement('button');
    submit.type = 'button';
    submit.className = 'stripe-pay-submit';
    submit.textContent = 'Pay now';
    root.appendChild(submit);

    loadStripeJs(function () {
      var appearance = { theme: config.formTheme || 'stripe' };
      var stripe = window.Stripe(config.publishableKey);
      var elements;
      var element;

      if (config.formType === 'card') {
        elements = stripe.elements({ appearance: appearance });
        element = elements.create('card');
      } else {
        elements = stripe.elements({
          clientSecret: config.clientSecret,
          appearance: appearance,
        });
        element = elements.create('payment', { layout: paymentLayout(config) });
      }

      var mountPoint = document.createElement('div');
      root.insertBefore(mountPoint, submit);
      element.mount(mountPoint);

      submit.addEventListener('click', function () {
        submit.disabled = true;
        errorEl.textContent = '';

        var confirm = config.formType === 'card'
          ? stripe.confirmCardPayment(config.clientSecret, { payment_method: { card: element } })
          : stripe.confirmPayment({
            elements: elements,
            confirmParams: { return_url: window.location.origin + shopPath(config.returnUrl) },
            redirect: 'if_required',
          });

        confirm.then(function (result) {
          if (result.error) {
            errorEl.textContent = result.error.message || 'Payment failed.';
            submit.disabled = false;
            return;
          }
          var intent = result.paymentIntent;
          if (!intent || !intent.id) {
            window.location.href = window.location.origin + shopPath(config.returnUrl);
            return;
          }
          postComplete(config, intent.id)
            .then(function (result) {
              if (!result.response.ok || !result.body || !result.body.ok) {
                throw new Error((result.body && result.body.message) || 'Payment confirmation failed.');
              }
              window.location.href = window.location.origin + shopPath(result.body.redirect || config.returnUrl);
            })
            .catch(function (err) {
              errorEl.textContent = err.message || 'Payment succeeded but confirmation failed. Check your order.';
              submit.disabled = false;
            });
        }).catch(function () {
          errorEl.textContent = 'Payment could not be completed.';
          submit.disabled = false;
        });
      });
    });
  }

  function finish(config, intentId, errorEl, button) {
    return postComplete(config, intentId)
      .then(function (result) {
        if (!result.response.ok || !result.body || !result.body.ok) {
          throw new Error((result.body && result.body.message) || 'Payment confirmation failed.');
        }
        window.location.href = window.location.origin + shopPath(result.body.redirect || config.returnUrl);
      })
      .catch(function (err) {
        errorEl.textContent = err.message || 'Payment succeeded but confirmation failed. Check your order.';
        button.disabled = false;
      });
  }

  // Off-session payment the bank wants confirmed: confirm the same intent with the saved method.
  function bootSavedMethod(root, config, errorEl) {
    var submit = document.createElement('button');
    submit.type = 'button';
    submit.className = 'stripe-pay-submit';
    submit.textContent = config.savedLabel ? ('Confirm payment with ' + config.savedLabel) : 'Confirm payment';
    root.appendChild(submit);

    if (config.alternateUrl) {
      var other = document.createElement('a');
      other.className = 'stripe-pay-alternate';
      other.href = shopPath(config.alternateUrl);
      other.textContent = 'Pay with a different card';
      root.appendChild(other);
    }

    loadStripeJs(function () {
      var stripe = window.Stripe(config.publishableKey);
      submit.addEventListener('click', function () {
        submit.disabled = true;
        errorEl.textContent = '';
        var confirm = config.savedPaymentMethodType === 'card'
          ? stripe.confirmCardPayment(config.clientSecret, { payment_method: config.savedPaymentMethod })
          : stripe.confirmPayment({
            clientSecret: config.clientSecret,
            confirmParams: {
              payment_method: config.savedPaymentMethod,
              return_url: window.location.origin + shopPath(config.returnUrl),
            },
            redirect: 'if_required',
          });
        confirm.then(function (result) {
          if (result.error) {
            errorEl.textContent = result.error.message || 'Payment failed.';
            submit.disabled = false;
            return;
          }
          var intent = result.paymentIntent;
          if (!intent || !intent.id) {
            window.location.href = window.location.origin + shopPath(config.returnUrl);
            return;
          }
          finish(config, intent.id, errorEl, submit);
        }).catch(function () {
          errorEl.textContent = 'Payment could not be completed.';
          submit.disabled = false;
        });
      });
    });
  }

  document.addEventListener('wento:module-page:ready', boot);
  if (document.readyState !== 'loading') {
    boot();
  } else {
    document.addEventListener('DOMContentLoaded', boot);
  }
})();
