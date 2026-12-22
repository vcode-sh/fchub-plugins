(function () {
    var activePaymentLoader = null;
    var activeForm = null;
    var infoRequestSeq = 0;

    function resolveCheckoutForm(form) {
        if (form && typeof form.querySelector === 'function' && form.isConnected !== false) {
            return form;
        }

        return document.querySelector('form[data-fluent-cart-checkout-page-checkout-form]') || document;
    }

    function getCheckoutButton(form) {
        var root = resolveCheckoutForm(form);
        if (!root || typeof root.querySelector !== 'function') {
            return null;
        }

        return root.querySelector('[data-fluent-cart-checkout-page-checkout-button]') || root.querySelector('#fluent_cart_order_btn');
    }

    function getSubmitButtonText(form) {
        var button = getCheckoutButton(form);
        var buttonDefault = button && typeof button.getAttribute === 'function'
            ? (button.getAttribute('data-value') || '')
            : '';
        var checkoutVars = window.fluentcart_checkout_vars || {};
        var submitButton = checkoutVars.submit_button || {};
        var redsysData = window.fct_redsys_data || {};
        var translations = redsysData.translations || {};

        return buttonDefault || submitButton.text || translations.place_order || 'Place Order';
    }

    function isRedsysSelected(form) {
        var root = resolveCheckoutForm(form);
        var checked = root.querySelector('input[name="_fct_pay_method"]:checked');

        if (checked) {
            return checked.value === 'redsys';
        }

        if (activePaymentLoader && typeof activePaymentLoader.getPaymentMethod === 'function') {
            var activeMethod = activePaymentLoader.getPaymentMethod();
            if (activeMethod) {
                return activeMethod === 'redsys';
            }
        }

        var radios = root.querySelectorAll('input[name="_fct_pay_method"]');
        if (radios.length === 1) {
            return radios[0].value === 'redsys';
        }

        return false;
    }

    function clearProcessingState(form) {
        var root = resolveCheckoutForm(form);
        if (root && root.classList) {
            root.classList.remove('fluent_cart_order_processing');
            root.classList.remove('fluent-cart-checkout-order-processing');
        }

        var processingOverlay = document.querySelector('.fct-order-processing');
        if (processingOverlay) {
            processingOverlay.classList.add('fct-loader-hidden');
        }

        var customLoader = document.querySelector('.fct-loader');
        if (customLoader) {
            customLoader.classList.remove('active');
        }
    }

    function enableRedsysButton(paymentLoader, form) {
        if (!isRedsysSelected(form)) {
            return;
        }

        var submitText = getSubmitButtonText(form);
        if (paymentLoader && typeof paymentLoader.enableCheckoutButton === 'function') {
            paymentLoader.enableCheckoutButton(submitText);
        }

        var button = getCheckoutButton(form);
        if (button && (!paymentLoader || paymentLoader.customPayment)) {
            button.disabled = false;
            if (submitText) {
                button.textContent = submitText;
            }
        }
    }

    function renderSystemConsent(message) {
        var container = document.querySelector('.fluent-cart-checkout_embed_payment_container_redsys');
        if (!container) {
            return;
        }

        var existing = container.querySelector('.fct-system-charge-consent');
        if (!message) {
            if (existing && existing.parentNode) {
                existing.parentNode.removeChild(existing);
            }
            return;
        }

        if (!existing) {
            existing = document.createElement('p');
            existing.className = 'fct-system-charge-consent';
            existing.style.margin = '8px 0 0';
            existing.style.fontSize = '12px';
            existing.style.opacity = '0.85';
            container.appendChild(existing);
        }

        existing.textContent = String(message);
    }

    function maybeLoadSubscriptionConsent(detail, form) {
        var requestId = ++infoRequestSeq;

        if (!detail || !detail.hasSubscriptions || !detail.paymentInfoUrl || typeof window.fetch !== 'function') {
            renderSystemConsent('');
            return;
        }

        var headers = { 'Content-Type': 'application/json' };
        if (detail.nonce) {
            headers['X-WP-Nonce'] = detail.nonce;
        }

        window.fetch(detail.paymentInfoUrl, {
            method: 'POST',
            headers: headers,
            credentials: 'include',
        })
            .then(function (response) {
                return response.ok ? response.json() : null;
            })
            .then(function (payload) {
                if (requestId !== infoRequestSeq || !isRedsysSelected(form)) {
                    return;
                }

                renderSystemConsent(payload && payload.system_consent ? payload.system_consent : '');
            })
            .catch(function () {
                // Hosted redirect remains ready even if optional consent info fails to fetch.
            });
    }

    function markRedsysReady(detail) {
        var paymentLoader = detail && detail.paymentLoader;
        var form = detail && detail.form;

        if (paymentLoader) {
            activePaymentLoader = paymentLoader;
        }

        if (form) {
            activeForm = form;
        }

        window.is_redsys_ready = true;

        var container = document.querySelector('.fluent-cart-checkout_embed_payment_container_redsys');
        if (container && container.parentNode) {
            window.dispatchEvent(
                new CustomEvent('fluent_cart_payment_method_loading_success', {
                    detail: { payment_method: 'redsys' },
                })
            );
        }

        enableRedsysButton(paymentLoader || activePaymentLoader, form || activeForm);
        maybeLoadSubscriptionConsent(detail, form || activeForm);
    }

    window.addEventListener('fluent_cart_load_payments_redsys', function (event) {
        var detail = (event && event.detail) || {};
        markRedsysReady(detail);
    });

    window.addEventListener('fluent_cart_validate_checkout_redsys', function () {
        var form = resolveCheckoutForm(activeForm);
        if (!isRedsysSelected(form)) {
            return;
        }

        window.is_redsys_ready = true;
        enableRedsysButton(activePaymentLoader, form);
    });

    window.addEventListener('pageshow', function (event) {
        if (!event || !event.persisted) {
            return;
        }

        var form = resolveCheckoutForm(activeForm);
        if (!isRedsysSelected(form)) {
            return;
        }

        window.is_redsys_ready = true;
        enableRedsysButton(activePaymentLoader, form);
        clearProcessingState(form);
    });
})();
