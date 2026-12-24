'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {makeDocument, ajaxQueue} = require('./dom');

const filename = path.resolve(__dirname, '../../view/adminhtml/web/js/workspace.js');
const source = fs.readFileSync(filename, 'utf8');
const ruleName = 'Livraison 東京 <strong>local</strong>';

function workspace(rules = []) {
    const document = makeDocument();
    const root = document.createElement('div');
    const transport = ajaxQueue();
    document.body.append(root);
    let init;
    vm.runInNewContext(source, {
        define: (deps, factory) => { init = factory({ajax: transport.ajax}, value => value); },
        document,
        window: {FORM_KEY: 'key', addEventListener() {}, confirm: () => true},
        Option: document.Option
    }, {filename});
    init({
        rules,
        groups: [{id: 0, name: 'Guest'}],
        stores: [{id: 1, name: 'Main', code: 'main', website: 1, websiteName: 'Main', enabled: true}],
        methods: {shipping: {flatrate: 'Flat rate'}, payment: {checkmo: 'Check'}},
        fields: {
            country: 'Destination country', sku: 'Product SKU', postcode: 'Postcode', virtual: 'Virtual cart',
            company_status: 'Company status', company_admin: 'Company administrator', company_role_id: 'Company role ID',
            company_user_status: 'Company user status'
        },
        numeric: [],
        attributes: {},
        itemFields: ['sku'],
        paymentOnly: [],
        statuses: {},
        canDelete: false,
        url: '/admin/kramkitrestrictions/rule/manage'
    }, root);

    function control(label) {
        const element = root.descendants().find(node => node.tagName === 'label' && node.textContent === label);
        return document.getElementById(element.htmlFor);
    }

    function button(text) {
        return root.descendants().find(node => node.tagName === 'button' && node.textContent === text);
    }

    return {document, root, control, button, requests: transport.requests};
}

function change(control, value, type = 'change') {
    control.focus();
    control.value = value;
    control.dispatchEvent({type});
}

test('Editor associates labels and instructions with exact controls and focuses invalid required fields', () => {
    const {document, control, button, requests} = workspace();
    assert.equal(document.activeElement, document.body);
    button('Create rule').click();
    assert.equal(document.activeElement.textContent, 'New rule');
    assert.equal(document.activeElement.tabIndex, -1);

    const name = control('Rule name');
    const codes = control('Method codes');
    assert.equal(document.getElementById(codes.getAttribute('aria-describedby')).textContent,
        'Separate codes with commas. Use a trailing * to match a prefix.');
    button('Save rule').click();
    assert.equal(document.activeElement, name);
    assert.equal(requests.length, 0);
    change(name, ruleName, 'input');
    button('Save rule').click();
    assert.equal(document.activeElement, codes);
    assert.equal(requests.length, 0);
});

test('Keyboard focus follows recreated condition controls and returns to Add group after the last removal', () => {
    const {document, root, control, button} = workspace();
    button('Create rule').click();
    button('Add group').click();
    assert.equal(document.activeElement, control('Field'));
    assert.ok(root.descendants().some(node => node.tagName === 'legend' && node.textContent === 'Condition group 1'));

    const oldField = control('Field');
    change(oldField, 'sku');
    assert.notEqual(document.activeElement, oldField);
    assert.equal(document.activeElement, control('Field'));
    assert.equal(document.activeElement.value, 'sku');
    change(control('Comparison'), 'present');
    assert.equal(document.activeElement, control('Comparison'));
    assert.equal(control('Value').disabled, true);

    button('Remove').click();
    assert.equal(document.activeElement, button('Add group'));
    change(control('Method type'), 'payment');
    assert.equal(document.activeElement, control('Method type'));
    assert.equal(document.activeElement.value, 'payment');
});

test('Server validation failures are announced and restore the Save button for correction', () => {
    const {document, root, control, button, requests} = workspace();
    button('Create rule').click();
    change(control('Rule name'), ruleName, 'input');
    change(control('Method codes'), 'flatrate_flatrate', 'input');
    const save = button('Save rule');
    const error = root.descendants().find(node => node.getAttribute('role') === 'alert');
    const workspaceRegion = root.querySelector('.kk-workspace');
    save.click();
    assert.equal(workspaceRegion.getAttribute('aria-busy'), 'true');
    assert.equal(workspaceRegion.inert, true);
    assert.equal(workspaceRegion.contains(error), false);
    assert.equal(requests[0].options.data.form_key, 'key');
    assert.equal(JSON.parse(requests[0].options.data.payload).rule.name, ruleName);

    requests[0].resolve({ok: false, message: 'Correct the schedule <before> saving.'});
    assert.equal(workspaceRegion.inert, false);
    assert.equal(document.activeElement, save);
    assert.equal(error.textContent, 'Correct the schedule <before> saving.');
    assert.equal(error.children.length, 0);

    save.click();
    requests[1].resolve({ok: true, data: {id: 4, revision: 1, name: ruleName, type: 'shipping', status: 'preview', priority: 100}});
    assert.equal(document.activeElement.textContent, 'Checkout rules');
    assert.equal(error.textContent, '');
    assert.equal(JSON.parse(requests[1].options.data.payload).rule.name, ruleName);
    assert.equal(button(ruleName).children.length, 0);
    assert.equal(button('Edit').getAttribute('aria-label'), 'Edit ' + ruleName + ' #4');
    assert.ok(root.descendants().filter(node => node.tagName === 'th').every(node => node.scope === 'col'));
});

test('Company conditions use exact codes and pass typed role lists into the simulator', () => {
    const {button, control, requests} = workspace();
    button('Create rule').click();
    button('Add group').click();
    change(control('Field'), 'company_status');
    assert.equal(control('Value').placeholder, 'pending, approved, rejected, blocked');
    assert.deepEqual(control('Comparison').children.map(option => option.value), ['in', 'not_in', 'empty', 'present']);
    change(control('Field'), 'company_role_id');
    assert.equal(control('Value').placeholder, '3, 7');
    const simulator = workspace();
    simulator.button('Simulate checkout').click();
    change(simulator.control('Company status'), 'approved');
    change(simulator.control('Company role ID'), '3, 7', 'input');
    change(simulator.control('Company administrator'), 'no');
    simulator.button('Compare methods').click();
    const {scenario} = JSON.parse(simulator.requests[0].options.data.payload);
    assert.equal(scenario.company_admin, 'no');
    assert.equal(scenario.company_status, 'approved');
    assert.equal(scenario.company_role_id, '3, 7');
    assert.equal(requests.length, 0);
});

test('Simulator changes preserve focus and completed comparison brings keyboard users to the results', () => {
    const {document, root, control, button, requests} = workspace();
    button('Simulate checkout').click();
    assert.equal(document.activeElement.textContent, 'Simulate checkout');
    change(control('Virtual cart'), 'yes');
    assert.equal(document.activeElement, control('Virtual cart'));
    button('Add product line').click();
    const productLine = root.descendants().find(node => node.tagName === 'fieldset' && node.firstChild.textContent === 'Product line 1');
    assert.equal(document.activeElement.id, productLine.querySelector('input').id);
    button('Remove line').click();
    assert.equal(document.activeElement, button('Add product line'));
    button('Compare methods').click();
    requests[0].resolve({ok: true, data: {now: '2026-12-24', enabled: true, empty: [], rows: [], pairs: []}});
    assert.equal(document.activeElement.textContent, 'Comparison · 2026-12-24');
});
