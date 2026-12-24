'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {makeDocument, ajaxQueue} = require('./dom');
const web = path.resolve(__dirname, '../../view/frontend');
const resolver = 'view/frontend/web/js/model/checkout-data-resolver.js';
const native = fs.existsSync('vendor/magento/module-checkout/' + resolver) ?
    'vendor/magento/module-checkout/' + resolver : 'app/code/Magento/Checkout/' + resolver;

const fixed = {carrier_code: 'flat', method_code: 'fixed', available: true, error_message: false};
const denied = {carrier_code: 'free', method_code: 'standard', available: false, error_message: 'No service here.'};

function amd(filename, imports, window, guard = true, globals = {}) {
    let exported;
    const document = {querySelector: () => guard};
    vm.runInNewContext(fs.readFileSync(filename, 'utf8'), {
        define: (deps, factory) => { exported = factory(...deps.map(name => imports[name])); }, window, document, ...globals
    }, {filename});
    return exported;
}

function mixin(name, target, guard = true) {
    const file = path.join(web, 'web/js/' + name + '.js');
    const wrapper = {wrap: (fn, around) => function (...args) {
        return around.call(this, fn.bind(this), ...args);
    }};
    return amd(file, {'mage/utils/wrapper': wrapper}, {}, guard)(target);
}

function select(rates, selected, remembered) {
    const quote = {shippingMethod: () => selected};
    const deps = {
        'Magento_Checkout/js/model/quote': quote,
        'Magento_Checkout/js/checkout-data': {getSelectedShippingRate: () => remembered},
        'Magento_Checkout/js/action/select-shipping-method': rate => { selected = rate; },
        underscore: {find: (rows, testRow) => rows.find(testRow)}
    };
    const resolver = amd(native, deps, {checkoutConfig: {selectedShippingMethod: remembered ? denied : null}});
    mixin('rate-resolver', resolver).resolveShippingRates(rates);
    return selected;
}

test('Luma never selects a lone unavailable rate or removes the displayed explanation', () => {
    const list = [denied];
    assert.equal(select(list, null), null);
    assert.deepEqual(list, [denied]);
});

test('Luma drops unavailable current, remembered and checkout-config choices', () => {
    assert.equal(select([fixed, denied], denied, 'free_standard'), null);
    assert.notEqual(select([fixed, denied], null, 'free_standard'), denied);
});

test('Luma preserves a permitted choice and normal single-rate behavior', () => {
    assert.equal(select([fixed, denied], fixed, 'free_standard'), fixed);
    assert.equal(select([fixed], null), fixed);
});

test('Clicking the title of a Luma error row cannot select the disabled option', () => {
    const view = mixin('shipping-view', {extend: methods => methods});
    const choose = view.selectShippingMethod || (rate => rate);
    assert.equal(choose.call({_super: () => true}, denied), false);
    assert.equal(choose.call({_super: () => true}, fixed), true);
});

function hyva(ready = false, guard = true, noticeUrl = '') {
    const hooks = [];
    const magewire = {hook: (event, handler) => hooks.push([event, handler])};
    const events = {}, state = {availableShippingMethods: [fixed, denied], shippingMethod: 'free_standard'};
    const document = makeDocument();
    const root = document.createElement('div');
    root.id = 'block-shipping';
    document.body.append(root);
    if (guard) {
        const marker = document.createElement('span');
        marker.className = 'kramkit-rate-guard';
        document.body.append(marker);
    }
    const notice = document.createElement('div');
    if (noticeUrl) {
        notice.className = 'kramkit-restriction-notices';
        notice.dataset.mageInit = JSON.stringify({'KramKit_ShippingPaymentRestrictions/js/notices': {url: noticeUrl, unavailable: true}});
        document.body.append(notice);
    }
    const requests = [];
    let timer;
    const window = {
        Magewire: ready ? magewire : null,
        Alpine: {$data: () => state},
        location: new URL('https://example.test/checkout'),
        hyva: {getFormKey: () => 'key'},
        addEventListener: (key, fn) => { events[key] = fn; },
        dispatchEvent: event => events[event.type]?.(event)
    };
    vm.runInNewContext(fs.readFileSync(path.join(web, 'web/js/hyva-notices.js'), 'utf8'), {
        document, window, URL, URLSearchParams, AbortController,
        clearTimeout() { timer = null; }, setTimeout(fn) { timer = fn; },
        fetch(url, options) {
            return new Promise((resolve, reject) => { requests.push({url, options, resolve, reject}); });
        },
        CustomEvent: class { constructor(type, {detail}) { this.type = type; this.detail = detail; } }
    });
    return {state, root, hooks, notice, requests, init() {
        window.Magewire = magewire;
        events['magewire:available']?.();
    }, change: () => events['update-shipping-method-end']?.({target: root}),
    refresh() { events['update-totals-end'](); return timer?.(); }};
}

test('Hyva estimate drops an invalid selection before totals and renders the reason once', () => {
    const {state, root, change} = hyva();
    const box = root.querySelector('.kramkit-rate-errors');
    assert.equal(box.getAttribute('role'), 'status');
    assert.equal(box.getAttribute('aria-atomic'), 'true');
    assert.equal(box.children.length, 0);
    change();
    assert.deepEqual(Array.from(state.availableShippingMethods), [fixed]);
    assert.equal(state.shippingMethod, false);
    assert.equal(box.children[0].textContent, denied.error_message);
    const rendered = box.children[0];
    change();
    assert.equal(box.children[0], rendered);
    state.availableShippingMethods = [fixed, denied, {...denied, method_code: 'express'}];
    change();
    assert.equal(box.children.length, 1);
    assert.equal(box.children[0], rendered);
    state.availableShippingMethods = [fixed, {...denied, available: true, error_message: false}];
    state.shippingMethod = 'flat_fixed';
    change();
    assert.equal(state.shippingMethod, 'flat_fixed');
    assert.equal(root.querySelector('.kramkit-rate-errors'), box);
    assert.equal(box.children.length, 0);
});

test('Hyva keeps notice text literal and ignores failed, unchanged and superseded responses', async () => {
    const {state, notice, requests, refresh} = hyva(false, false, '/notices');
    delete notice.dataset.mageInit;
    state.cartData = {address: {countryId: 'CA', city: 'Montréal'}};
    const message = '配送 <strong>Québec</strong>';
    const first = refresh();
    assert.equal(requests[0].url, 'https://example.test/notices');
    assert.equal(requests[0].options.body.get('shipping[city]'), 'Montréal');
    assert.equal(requests[0].options.body.get('include_unavailable'), '1');
    const second = refresh();
    assert.equal(requests[0].options.signal.aborted, true);
    requests[1].resolve({ok: true, json: async () => ({messages: [message]})});
    await second;
    requests[0].resolve({ok: true, json: async () => ({messages: ['Stale notice']})});
    await first;
    assert.equal(notice.textContent, message);
    assert.equal(notice.querySelector('strong'), undefined);

    const repeat = refresh();
    const rendered = notice.firstChild;
    requests[2].resolve({ok: true, json: async () => ({messages: [message]})});
    await repeat;
    assert.equal(notice.firstChild, rendered);
    const failure = refresh();
    requests[3].reject(new Error('Network unavailable'));
    await failure;
    assert.equal(notice.firstChild, rendered);
    const cleared = refresh();
    requests[4].resolve({ok: true, json: async () => ({messages: []})});
    await cleared;
    assert.equal(notice.children.length, 0);
});

test('Hyva does not transmit form keys to a notice URL on another origin', async () => {
    const {requests, refresh} = hyva(false, false, 'https://other.example/notices');
    await refresh();
    assert.equal(requests.length, 0);
});

test('Luma keeps failed notices for retry and stops rebuilding an unchanged live region', () => {
    const document = makeDocument();
    const notice = document.createElement('div');
    document.body.append(notice);
    const transport = ajaxQueue();
    let timer;
    function observable(value) {
        const subscribers = [];
        const read = () => value;
        read.subscribe = callback => subscribers.push(callback);
        read.update = data => { value = data; subscribers.forEach(callback => callback()); };
        return read;
    }
    const shipping = observable({countryId: 'CA', city: 'Montréal'});
    const totals = observable({});
    const quote = {shippingAddress: shipping, billingAddress: observable(null), shippingMethod: observable(null),
        paymentMethod: observable(null), getTotals: () => totals};
    const components = [quote, {getShippingRates: () => observable([])}, observable([]), {get: () => observable({data_id: 1})}];
    const jquery = {ajax: transport.ajax, extend: Object.assign, mage: {cookies: {get: () => 'key'}}};
    const initialize = amd(path.join(web, 'web/js/notices.js'), {
        require: (deps, callback) => callback(...components), jquery
    }, {checkoutConfig: {}}, true, {
        document, clearTimeout() { timer = null; }, setTimeout(fn) { timer = fn; }
    });
    initialize({url: '/notices'}, notice);
    timer();
    const message = '配送 <em>Montréal</em>';
    assert.equal(transport.requests[0].options.data.shipping.city, 'Montréal');
    transport.requests[0].resolve({messages: [message]});
    const original = notice.firstChild;
    assert.equal(notice.textContent, message);
    assert.equal(notice.querySelector('em'), undefined);

    totals.update({base_grand_total: 10});
    timer();
    transport.requests[1].reject();
    assert.equal(notice.firstChild, original);
    totals.update({base_grand_total: 10});
    timer();
    transport.requests[2].resolve({messages: [message]});
    assert.equal(notice.firstChild, original);
});

test('Hyva binds address refresh once regardless of the Magewire initialization order', () => {
    const early = hyva(true), late = hyva();
    assert.equal(early.hooks.length, 1);
    assert.equal(late.hooks.length, 0);
    early.init();
    late.init();
    for (const site of [early, late]) {
        assert.equal(site.hooks.length, 1);
        assert.equal(site.hooks[0][0], 'message.processed');
        assert.equal(typeof site.hooks[0][1], 'function');
    }
});

test('Without active message rules both themes preserve native behavior', () => {
    const resolver = mixin('rate-resolver', {resolveShippingRates: list => list}, false);
    const list = [fixed, denied];
    assert.equal(resolver.resolveShippingRates(list), list);
    const view = mixin('shipping-view', {extend: methods => methods}, false);
    assert.equal(view.selectShippingMethod.call({_super: rate => rate}, denied), denied);
    const cart = hyva(false, false);
    cart.change();
    assert.equal(cart.state.shippingMethod, 'free_standard');
    assert.equal(cart.state.availableShippingMethods.length, 2);
});
