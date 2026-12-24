(function () {
    'use strict';

    let timer, pending;
    const configurations = new WeakMap();
    const filteredRates = new WeakMap();

    function cartState() {
        const root = document.getElementById('block-shipping');
        return root && window.Alpine?.$data?.(root);
    }

    function render(element, messages) {
        if (element.children.length === messages.length &&
            messages.every((message, index) => element.children[index].textContent === message)) {
            return;
        }
        element.replaceChildren(...messages.map(message => {
            const wrapper = document.createElement('div');
            const text = document.createElement('div');
            wrapper.className = 'message notice';
            text.dir = 'auto';
            text.textContent = message;
            wrapper.appendChild(text);
            return wrapper;
        }));
    }

    function rateRegion(root) {
        let box = root.querySelector('.kramkit-rate-errors');
        if (!box) {
            box = document.createElement('div');
            box.className = 'kramkit-rate-errors';
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');
            box.setAttribute('aria-atomic', 'true');
            root.appendChild(box);
        }
        return box;
    }

    const estimator = document.getElementById('block-shipping');
    if (estimator && document.querySelector('.kramkit-rate-guard')) {
        rateRegion(estimator);
    }

    // Hyva publishes this event after loading rates and immediately before requesting totals.
    window.addEventListener('update-shipping-method-end', () => {
        const root = document.getElementById('block-shipping');
        const state = cartState();
        if (!root || !document.querySelector('.kramkit-rate-guard') || !Array.isArray(state?.availableShippingMethods)) {
            return;
        }
        const rates = state.availableShippingMethods;
        if (filteredRates.get(root) === rates) {
            return;
        }
        const eligible = [];
        const messages = new Set();
        let resetSelection = false;
        rates.forEach(rate => {
            if (rate.available === false && rate.error_message) {
                messages.add(rate.error_message);
                resetSelection ||= rate.carrier_code + '_' + rate.method_code === state.shippingMethod;
            } else {
                eligible.push(rate);
            }
        });
        if (messages.size) {
            state.availableShippingMethods = eligible;
            filteredRates.set(root, state.availableShippingMethods);
        }
        if (resetSelection) {
            state.shippingMethod = false;
            window.dispatchEvent(new CustomEvent('update-shipping-method', {detail: {method: false}}));
        }
        render(rateRegion(root), [...messages]);
    });

    function configuration(element) {
        if (!configurations.has(element)) {
            try {
                const config = JSON.parse(element.dataset.mageInit)['KramKit_ShippingPaymentRestrictions/js/notices'];
                if (config?.url) {
                    const url = new URL(config.url, window.location.href);
                    if (url.origin === window.location.origin && ['http:', 'https:'].includes(url.protocol)) {
                        configurations.set(element, {...config, url: url.href});
                    }
                }
            } catch (error) {
                // A replaced notice block can be initialized on the next checkout update.
            }
        }
        return configurations.get(element);
    }

    const initialNotice = document.querySelector('.kramkit-restriction-notices');
    if (initialNotice) {
        configuration(initialNotice);
    }

    function refresh() {
        const element = document.querySelector('.kramkit-restriction-notices');
        clearTimeout(timer);
        if (pending) {
            pending.abort();
        }
        if (!element) {
            return;
        }
        timer = setTimeout(async () => {
            const key = window.hyva?.getFormKey?.();
            const config = configuration(element);
            if (!key || !config || !element.isConnected) {
                return;
            }
            const request = new AbortController();
            const body = new URLSearchParams({form_key: key});
            const cart = cartState();
            if (config.unavailable) {
                body.set('include_unavailable', '1');
            }
            if (cart?.cartData?.address?.countryId) {
                const address = cart.cartData.address;
                body.set('shipping[country_id]', address.countryId);
                body.set('shipping[region_id]', address.regionId || '');
                body.set('shipping[region]', address.region || '');
                body.set('shipping[region_code]', address.regionCode || '');
                body.set('shipping[city]', address.city || '');
                body.set('shipping[postcode]', address.postcode || '');
                body.set('method', cart.shippingMethod || '');
            }
            pending = request;
            try {
                const response = await fetch(config.url, {
                    method: 'POST',
                    headers: {'X-Requested-With': 'XMLHttpRequest'},
                    body,
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: request.signal
                });
                const messages = response.ok ? (await response.json())?.messages : null;
                if (!request.signal.aborted && element.isConnected && Array.isArray(messages)) {
                    render(element, messages.filter(text => typeof text === 'string'));
                }
            } catch (error) {
                // Preserve the last successful messages until checkout provides an updated result.
            } finally {
                if (pending === request) {
                    pending = null;
                }
            }
        }, 300);
    }

    ['private-content-loaded', 'update-totals-end', 'update-shipping-method', 'checkout:shipping:method-activate', 'checkout:payment:method-activate',
        'checkout:step:loaded', 'checkout:shipping:address-activate', 'checkout:billing:address-activate']
        .forEach(name => window.addEventListener(name, refresh));
    // The deferred script can run after the checkout has already initialized Magewire.
    let bound = false;
    function bindCheckout() {
        if (!bound && typeof window.Magewire?.hook === 'function') {
            window.Magewire.hook('message.processed', refresh);
            bound = true;
        }
    }
    window.addEventListener('magewire:available', bindCheckout, {once: true});
    bindCheckout();
}());
