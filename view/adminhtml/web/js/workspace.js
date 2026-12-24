define(['jquery', 'mage/translate'], function ($, t) {
    'use strict';

    const status = {disabled: t('Disabled'), preview: t('Preview'), active: t('Active')},
        types = {shipping: t('Shipping'), payment: t('Payment')},
        kinds = {...types, zone: t('Delivery zone')},
        channels = {storefront: t('Storefront and API'), admin: t('Admin orders')},
        comparisons = {lt: '<', lte: '≤', eq: '=', gte: '≥', gt: '>'},
        textOps = {in: t('is one of'), not_in: t('is none of')},
        presence = {empty: t('is empty'), present: t('has a value')},
        contains = {contains: t('contains'), not_contains: t('does not contain')},
        dates = {before: t('before'), after: t('after')},
        scopes = {cart: t('Whole cart'), any_item: t('Any product'), all_items: t('Every product line'),
            no_item: t('No product'), count: t('Matching lines'), quantity: t('Matching units'), amount: t('Matching subtotal')},
        actions = {block: t('Block listed methods'), only: t('Block unlisted methods'), allow: t('Keep listed methods')},
        joins = {all: t('All'), any: t('Any')},
        results = {
            exempt: t('Promotion exemption'), stop: t('Stopped later rules'), channel: t('Other checkout channel'),
            schedule: t('Outside schedule'), store: t('Other store view'), method: t('Other method'),
            conditions: t('Conditions unmet'), exception: t('Kept by exception'),
            blocked: t('Blocked'), overridden: t('Overridden by higher priority')
        },
        days = [t('Mon'), t('Tue'), t('Wed'), t('Thu'), t('Fri'), t('Sat'), t('Sun')];
    let fieldId = 0;

    function node(tag, cls, ...children) {
        const e = document.createElement(tag);
        if (cls) {
            e.className = cls;
        }
        e.append(...children);
        return e;
    }

    function button(text, onClick, cls = '') {
        const b = node('button', cls, text);
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function input(value, change, type = 'text', hint = '') {
        const e = node('input');
        e.type = type;
        e.value = value ?? '';
        e.placeholder = hint;
        e.addEventListener('input', () => change(e.value));
        return e;
    }

    function select(list, value, change) {
        const e = node('select');
        Object.entries(list).forEach(([key, label]) => e.add(new Option(label, key)));
        e.value = String(value);
        e.addEventListener('change', () => change(e.value));
        return e;
    }

    function field(title, el, help = '') {
        el.id = 'kk-restrictions-field-' + ++fieldId;
        const label = node('label', '', title),
            wrapper = node('div', 'kk-field', label, el);
        label.htmlFor = el.id;
        if (help) {
            const description = node('small', '', help);
            description.id = el.id + '-help';
            el.setAttribute('aria-describedby', description.id);
            wrapper.append(description);
        }
        return wrapper;
    }

    function tableWithHeaders(labels) {
        return node('table', '', node('thead', '', node('tr', '', ...labels.map(label => {
            const header = node('th', '', label);
            header.scope = 'col';
            return header;
        }))));
    }

    function scrollRegion(label, ...children) {
        const region = node('div', 'kk-scroll', ...children);
        region.tabIndex = 0;
        region.setAttribute('role', 'region');
        region.setAttribute('aria-label', label);
        return region;
    }

    function focusHeading(heading) {
        heading.tabIndex = -1;
        heading.focus();
    }

    function fieldset(title, ...children) {
        return node('fieldset', 'kk-fieldset', node('legend', '', title), ...children);
    }

    function blank() {
        return {
            name: '', status: 'preview', type: 'shipping', action: 'block', methods: '', priority: 100,
            display: 'hide', messages: {}, websites: [], channel: 'all', notes: '', once: false, stop: false,
            message: '', stores: [], days: [], from: '', to: '', start: '', end: '', match: 'all', groups: []
        };
    }

    function preset(name, type, methods, key, operator, value, action = 'block') {
        return Object.assign(blank(), {
            name, type, methods, action,
            groups: [{match: 'all', conditions: [{field: key, operator, value}]}]
        });
    }

    function definition(source) {
        const copy = JSON.parse(JSON.stringify(source));
        ['id', 'revision', 'updated_at', 'admin_id'].forEach(key => delete copy[key]);
        return copy;
    }

    return function (config, root) {
        const presets = [
                preset(t('Limit cash on delivery by order value'), 'payment', 'cashondelivery', 'discounted', 'gte', '250'),
                preset(t('Keep bank transfer for wholesale'), 'payment', 'banktransfer', 'customer_group', 'in', '2', 'allow'),
                preset(t('Require pickup for bulky goods'), 'shipping', 'instore_pickup', 'sku', 'in', 'BULKY-*', 'only'),
                preset(t('Exclude remote postcodes from free shipping'), 'shipping', 'freeshipping_*', 'postcode', 'in', '99500..99999'),
                preset(t('Hide cash on delivery for pickup'), 'payment', 'cashondelivery', 'shipping', 'in', 'instore_*'),
                preset(t('Exclude backorders from express delivery'), 'shipping', 'express_*', 'backorder', 'in', 'yes'),
                preset(t('Require prepayment for accounts without completed orders'), 'payment', 'cashondelivery', 'completed_orders', 'eq', '0'),
                preset(t('Limit express shipping by weight'), 'shipping', 'express_*', 'weight', 'gt', '20')
            ],
            bar = node('div', 'kk-bar'),
            page = node('div', 'kk-page'),
            workspace = node('div', 'kk-workspace', bar, page),
            feedback = node('div', 'kk-feedback'),
            statusMessage = node('div', 'kk-alert'),
            errorMessage = node('div', 'kk-alert kk-error'),
            storeList = Object.fromEntries(config.stores.map(s => [s.id, s.name + ' · ' + s.code])),
            groupList = Object.fromEntries(config.groups.map(g => [g.id, g.name + ' (' + g.id + ')'])),
            companyValues = {
                company_status: {pending: t('Pending'), approved: t('Approved'), rejected: t('Rejected'), blocked: t('Blocked')},
                company_user_status: {active: t('Active'), inactive: t('Inactive')},
                company_admin: {yes: t('Yes'), no: t('No')}
            },
            scenario = {
                store_id: config.stores[0]?.id, channel: 'storefront', items: [], virtual: 'no', country: 'US', postcode: '99501', billing_country: 'US',
                customer_group: '0', subtotal: '275', qty: '1', weight: '5', shipping: 'flatrate_flatrate',
                shipping_codes: 'flatrate_flatrate, freeshipping_freeshipping',
                payment_codes: 'checkmo, banktransfer, cashondelivery'
            };

        let draft = null, id = 0, revision = 0, dirty = false, busy = false, query = '', filter = '', typeFilter = '';
        feedback.tabIndex = -1;
        statusMessage.setAttribute('role', 'status');
        statusMessage.setAttribute('aria-atomic', 'true');
        errorMessage.setAttribute('role', 'alert');
        errorMessage.setAttribute('aria-atomic', 'true');
        feedback.append(statusMessage, errorMessage);
        root.replaceChildren(feedback, workspace);

        function notice(text = '', bad = false) {
            statusMessage.textContent = bad ? '' : text;
            errorMessage.textContent = bad ? text : '';
            if (bad && text) {
                errorMessage.scrollIntoView({block: 'nearest'});
            }
        }

        function changed() {
            dirty = true;
        }

        function leave() {
            return !dirty || window.confirm(t('Discard unsaved rule changes?'));
        }

        function request(data, done) {
            if (busy) {
                return;
            }
            const trigger = document.activeElement;
            busy = true;
            notice(t('Processing checkout rules…'));
            if (workspace.contains(trigger)) {
                feedback.focus({preventScroll: true});
            }
            workspace.inert = true;
            workspace.setAttribute('aria-busy', 'true');
            $.ajax({
                url: config.url,
                method: 'POST',
                dataType: 'json',
                timeout: 30000,
                data: {form_key: window.FORM_KEY, payload: JSON.stringify(data)}
            }).always(() => {
                busy = false;
                workspace.inert = false;
                workspace.removeAttribute('aria-busy');
                statusMessage.textContent = '';
                if (document.activeElement === feedback && workspace.contains(trigger)) {
                    trigger.focus({preventScroll: true});
                }
            }).done(response => {
                if (response?.ok) {
                    done(response.data);
                } else {
                    notice(response?.message || t('Refresh the page and sign in again.'), true);
                }
            }).fail(() => notice(t('Request failed. Check your session and try again.'), true));
        }

        function library(moveFocus = true) {
            draft = null;
            dirty = false;
            id = revision = 0;
            notice();
            bar.replaceChildren(node('h2', '', t('Checkout rules')),
                button(t('New zone'), () => edit({type: 'zone', name: '', status: 'preview', areas: [{mode: 'include'}]})),
                button(t('Assign methods'), () => assign()),
                button(t('Simulate checkout'), () => simulate()), button(t('Create rule'), () => edit(blank()), 'primary'));
            const shelf = node('div', 'kk-presets'),
                list = node('div'),
                resultCount = node('p', 'kk-help'),
                search = input(query, v => { query = v; rows(); }, 'search', t('Name or method code')),
                upload = node('input');
            resultCount.setAttribute('role', 'status');
            upload.type = 'file';
            upload.accept = '.json,application/json';
            upload.hidden = true;
            upload.addEventListener('change', async () => {
                try {
                    const file = upload.files[0];
                    if (!file || file.size > 300000) {
                        throw new Error();
                    }
                    const rule = JSON.parse(await file.text());
                    if (!rule || typeof rule !== 'object' || Array.isArray(rule)) {
                        throw new Error();
                    }
                    rule.status = 'disabled';
                    request({operation: 'validate', rule}, validated => {
                        edit(validated);
                        dirty = true;
                        notice(t('Imported as a disabled draft. Verify the store IDs and method codes before saving.'));
                    });
                } catch (error) {
                    notice(t('Select one valid rule JSON file up to 300 KB.'), true);
                } finally {
                    upload.value = '';
                }
            });
            presets.forEach(p => shelf.append(button(p.name, () => edit(p), 'kk-preset')));
            const templates = node('details', 'kk-box', node('summary', '', t('Start from an example')), shelf);
            templates.open = config.rules.length === 0;
            page.replaceChildren(
                node('p', 'kk-help', t('Lower numbers run first. The first matching decision wins for each method. Preview rules never affect shoppers.')),
                node('div', 'kk-stores', ...config.stores.map(s => node('span', s.enabled ? 'kk-ok' : 'kk-warn',
                    s.name + ' · ' + (s.enabled ? t('Enforcement on') : t('Enforcement off'))))),
                templates,
                node('div', 'kk-filters', field(t('Find rules'), search),
                    field(t('Status'), select({'': t('All statuses'), ...status}, filter, v => { filter = v; rows(); })),
                    field(t('Method'), select({'': t('All types'), ...kinds}, typeFilter, v => { typeFilter = v; rows(); })),
                    button(t('Import JSON'), () => upload.click()), upload), resultCount, list
            );
            if (moveFocus) {
                focusHeading(bar.firstChild);
            }

            function rows() {
                const shown = config.rules.filter(r => (!filter || r.status === filter) && (!typeFilter || r.type === typeFilter)
                    && (r.name + ' ' + (r.methods || '') + ' ' + (r.notes || '') + ' #' + r.id).toLowerCase().includes(query.trim().toLowerCase()))
                    .sort((a, b) => a.priority - b.priority || a.id - b.id);
                resultCount.textContent = t('Rules shown') + ' ' + shown.length;
                if (!shown.length) {
                    list.replaceChildren(node('p', 'kk-empty', config.rules.length ? t('No matching rules.') :
                        t('No rules yet. Choose an example above or create your own rule.')));
                    return;
                }
                const selected = new Map(),
                    count = node('span', '', t('Selected') + ' 0 / ' + shown.length),
                    picker = select({...status, ...(config.canDelete ? {delete: t('Delete')} : {})}, 'preview', () => {}),
                    apply = button(t('Apply to selected'), () => {
                        const selection = Array.from(selected.values());
                        if (!selection.length || !window.confirm(t('Apply this change to all selected entries?') + ' ' +
                            picker.selectedOptions[0].text + ' · ' + selection.length)) { return; }
                        request({operation: 'bulk', selection, status: picker.value}, rules => {
                            config.rules = rules;
                            library();
                            notice(t('Selection updated.'));
                        });
                    }),
                    all = checkbox(t('Select all visible'), false, checked => {
                        selectors.forEach(control => { control.checked = checked; control.dispatchEvent(new Event('change')); });
                    }),
                    selectors = [],
                    table = tableWithHeaders([t('Select'), t('Priority'), t('Rule'), t('Status'), t('Method codes'), t('Scope'), t('Actions')]),
                    body = node('tbody');
                apply.disabled = true;
                shown.forEach(r => {
                    const scope = (r.stores || []).map(key => storeList[key] || '#' + key).join(', ') ||
                            (r.websites || []).map(key => config.stores.find(store => store.website === key)?.websiteName || '#' + key).join(', ') ||
                            t('All store views'),
                        rowName = r.name + ' #' + r.id,
                        label = checkbox(rowName, false, checked => {
                            if (checked) { selected.set(r.id, {id: r.id, revision: r.revision}); } else { selected.delete(r.id); }
                            apply.disabled = !selected.size;
                            count.textContent = t('Selected') + ' ' + selected.size + ' / ' + shown.length;
                            all.firstChild.checked = selected.size === shown.length;
                            all.firstChild.indeterminate = selected.size > 0 && selected.size < shown.length;
                        }),
                        editButton = button(t('Edit'), () => edit(r)),
                        copyButton = button(t('Copy'), () => { edit({...definition(r), status: 'disabled', name: r.name + ' ' + t('(copy)')}); changed(); });
                    selectors.push(label.firstChild);
                    label.firstChild.setAttribute('aria-label', t('Select') + ' ' + rowName);
                    editButton.setAttribute('aria-label', t('Edit') + ' ' + rowName);
                    copyButton.setAttribute('aria-label', t('Copy') + ' ' + rowName);
                    body.append(node('tr', '', node('td', '', label.firstChild), node('td', '', r.type === 'zone' ? '—' : String(r.priority)),
                        node('td', '', button(r.name, () => edit(r), 'kk-link'), node('small', '', '#' + r.id + ' · ' + kinds[r.type] +
                            (r.action ? ' · ' + actions[r.action] : ''))),
                        node('td', '', node('span', 'kk-' + r.status, status[r.status])),
                        node('td', '', node('code', '', r.methods || '—')), node('td', '', scope, node('small', '', channels[r.channel] || '')),
                        node('td', '', node('div', 'kk-row', editButton, copyButton))));
                });
                table.append(body);
                list.replaceChildren(node('div', 'kk-row kk-checks', all, count, field(t('Bulk action'), picker), apply),
                    scrollRegion(t('Checkout rules'), table));
            }
            rows();
        }

        function checkbox(title, checked, change) {
            const control = node('input');
            control.type = 'checkbox';
            control.checked = checked;
            control.addEventListener('change', () => change(control.checked));
            return node('label', '', control, title);
        }

        function assign(target = 'shipping', entity = '', moveFocus = true) {
            const fields = {shipping: t('Shipping method'), category: t('Category ID'), product_id: t('Product ID'), sku: t('Product SKU'),
                customer_group: t('Customer group ID'), customer_id: t('Customer ID'), company_id: t('Company ID')},
                make = () => ({field: target, value: String(entity), type: 'payment', methods: ''}),
                assignments = [make()],
                lines = node('div', 'kk-box'),
                add = button(t('Add assignment'), () => { assignments.push(make()); changed(); draw(assignments.length - 1); });
            dirty = false;
            notice();
            bar.replaceChildren(node('h2', '', t('Assign allowed methods')),
                button(t('Back to rules'), () => { if (leave()) { library(); } }),
                button(t('Save as previews'), () => request({operation: 'assign', assignments}, rules => {
                    config.rules = rules;
                    filter = 'preview';
                    query = typeFilter = '';
                    library();
                    notice(t('Preview rules created. Simulate checkout and review the allowed methods before activation.'));
                }), 'primary'));
            page.replaceChildren(node('p', 'kk-help', t('Each row creates a rule that blocks all unlisted methods. Multiple matching rows keep only their common methods. Separate values with commas.')),
                lines, add);
            function draw(focusRow = -1, focusType = false) {
                lines.replaceChildren();
                assignments.forEach((row, i) => {
                    const bind = key => value => { row[key] = value; changed(); },
                        methods = input(row.methods, bind('methods'), 'text', row.type === 'payment' ? 'checkmo, banktransfer' : 'flatrate_*'),
                        picker = select({'': t('Add a method…'), ...Object.fromEntries(Object.entries(config.methods[row.type] || {})
                            .map(([code, name]) => [code, name + ' · ' + code]))}, '', code => {
                            if (code) {
                                methods.value = row.methods = [...new Set([...row.methods.split(',').map(v => v.trim()).filter(Boolean), code])].join(', ');
                                changed();
                                picker.value = '';
                            }
                        }),
                        match = select(fields, row.field, v => {
                            row.field = v;
                            row.value = '';
                            if (v === 'shipping' && row.type !== 'payment') { row.type = 'payment'; row.methods = ''; }
                            changed();
                            draw(i);
                        }),
                        restrict = select(row.field === 'shipping' ? {payment: types.payment} : types, row.type, v => {
                            row.type = v;
                            row.methods = '';
                            changed();
                            draw(i, true);
                        });
                    lines.append(node('div', 'kk-group', fieldset(t('Assignment') + ' ' + (i + 1), node('div', 'kk-grid',
                        field(t('Match by'), match), field(t('Values'), input(row.value, bind('value')),
                            row.field === 'customer_group' ? Object.values(groupList).join(' · ') :
                                ['customer_id', 'company_id'].includes(row.field) ? t('Use up to ten IDs per row.') : ''),
                        field(t('Restrict'), restrict), field(t('Allowed methods'), methods), field(t('Configured shortcuts'), picker)),
                    ...(assignments.length > 1 ? [button(t('Remove row'), () => {
                        assignments.splice(i, 1);
                        changed();
                        draw(Math.min(i, assignments.length - 1));
                    }, 'kk-link')] : []))));
                    if (i === focusRow) {
                        (focusType ? restrict : match).focus();
                    }
                });
            }
            draw();
            if (moveFocus) {
                focusHeading(bar.firstChild);
            }
        }

        function prepare(source) {
            const copy = definition(source);
            return copy.type === 'zone' ? copy : {...blank(), ...copy, messages: {...copy.messages}};
        }

        function edit(source) {
            draft = prepare(source);
            id = source.id || 0;
            revision = source.revision || 0;
            dirty = false;
            renderEditor();
        }

        function save() {
            if (draft.status === 'active' && !window.confirm(t('Apply this rule to checkout in the selected stores?'))) {
                return;
            }
            request({operation: 'save', rule: draft, id, revision}, saved => {
                config.rules = config.rules.filter(r => r.id !== saved.id);
                config.rules.push(saved);
                query = filter = typeFilter = '';
                library();
                notice(t('Rule saved.') + ' ' + saved.name + ' · ' + status[saved.status]);
            });
        }

        function remove() {
            if (window.confirm(t('Permanently delete this rule and all its revisions?'))) {
                request({operation: 'delete', id, revision}, () => {
                    config.rules = config.rules.filter(r => r.id !== id);
                    library();
                    notice(t('Rule and history deleted.'));
                });
            }
        }

        function exportRule() {
            download(draft, 'checkout-rule-' + (id || 'draft') + '.json');
        }

        function download(data, filename) {
            const a = node('a');
            a.href = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], {type: 'application/json'}));
            a.download = filename;
            a.click();
            window.setTimeout(() => URL.revokeObjectURL(a.href), 1000);
        }

        function renderEditor(focusType = false) {
            notice();
            const bind = key => value => { draft[key] = value; changed(); },
                name = input(draft.name, bind('name')),
                method = input(draft.methods, bind('methods'));
            name.required = true;
            method.required = true;
            bar.replaceChildren(node('h2', '', id ? t('Edit rule') + ' #' + id : t('New rule')),
                button(t('Back to rules'), () => { if (leave()) { library(); } }),
                button(t('Test draft'), () => simulate()), button(t('Save rule'), () => {
                    if (name.reportValidity() && (draft.type === 'zone' || method.reportValidity())) {
                        save();
                    }
                }, 'primary'));
            const picker = select({'': t('Add a configured method…'), ...Object.fromEntries(
                    Object.entries(config.methods[draft.type] || {}).map(([code, title]) => [code, title + ' · ' + code]))}, '', value => {
                    if (value) {
                        const codes = draft.methods.split(',').map(v => v.trim()).filter(Boolean);
                        method.value = draft.methods = [...new Set([...codes, value])].join(', ');
                        picker.value = '';
                        changed();
                    }
                }),
                conditions = node('section', 'kk-box'),
                scope = node('div', 'kk-checks'),
                weekdays = node('div', 'kk-checks'),
                history = node('div', 'kk-history'),
                actionsBar = node('div', 'kk-row', button(t('Export JSON'), exportRule));
            method.placeholder = draft.type === 'payment' ? 'banktransfer, cashondelivery' : 'flatrate_flatrate, tablerate_*';

            function check(key, value, title) {
                const control = node('input');
                control.type = 'checkbox';
                control.checked = draft[key].includes(value);
                control.addEventListener('change', () => {
                    draft[key] = control.checked ? [...draft[key], value] : draft[key].filter(v => v !== value);
                    changed();
                });
                return node('label', '', control, title);
            }

            if (draft.type !== 'zone') {
                config.stores.forEach(s => scope.append(check('stores', s.id, storeList[s.id])));
                draft.stores.filter(key => !storeList[key]).forEach(key => scope.append(check('stores', key, t('Missing store') + ' #' + key)));
                days.forEach((d, i) => weekdays.append(check('days', i + 1, d)));
            }
            if (id) {
                actionsBar.append(button(t('Revision history'), () => request({operation: 'history', id}, entries => {
                    const title = node('h3', '', t('Earlier versions'));
                    history.replaceChildren(title);
                    if (!entries.length) {
                        history.append(t('No earlier revisions.'));
                    }
                    entries.forEach(r => history.append(node('div', 'kk-row',
                        node('span', '', 'v' + r.revision + ' · ' + r.updated_at + ' UTC · ' + t('Admin') + ' #' + r.admin_id + ' · ' + r.name),
                        button(t('Load as draft'), () => {
                            if (leave()) {
                                draft = prepare(r);
                                draft.status = 'preview';
                                changed();
                                renderEditor();
                                notice(t('Earlier version loaded in preview. Review the status before saving.'));
                            }
                        }))));
                    focusHeading(title);
                })));
                if (config.canDelete) {
                    actionsBar.append(button(t('Delete rule'), remove, 'kk-danger'));
                }
            }
            if (draft.type === 'zone') {
                bar.firstChild.textContent = id ? t('Edit delivery zone') + ' #' + id : t('New delivery zone');
                const areas = node('section', 'kk-box');
                const draw = (focusArea = -1) => {
                    areas.replaceChildren(node('h3', '', t('Areas')),
                        node('small', '', t('Match all filled fields in a row. Exclusions override inclusions. Use comma-separated values, * at either end or 01000..01999 for a postcode range.')));
                    draft.areas.forEach((area, i) => {
                        const update = key => value => { area[key] = value; changed(); },
                            mode = select({include: t('Include'), exclude: t('Exclude')}, area.mode, update('mode'));
                        areas.append(node('div', 'kk-group', fieldset(t('Area') + ' ' + (i + 1), node('div', 'kk-grid',
                            field(t('Action'), mode),
                            ...['country', 'region', 'city', 'postcode'].map(key => field(config.fields[key], input(area[key], update(key))))),
                        button(t('Remove area'), () => {
                            draft.areas.splice(i, 1);
                            changed();
                            draw(Math.min(i, draft.areas.length - 1));
                            if (!draft.areas.length) { areas.lastChild.focus(); }
                        }, 'kk-link'))));
                        if (i === focusArea) { mode.focus(); }
                    });
                    areas.append(button(t('Add area'), () => {
                        draft.areas.push({mode: 'include'});
                        changed();
                        draw(draft.areas.length - 1);
                    }));
                };
                draw();
                page.replaceChildren(node('div', 'kk-grid', field(t('Zone name'), name),
                    field(t('Status'), select(status, draft.status, bind('status'))),
                    field(t('Internal notes'), input(draft.notes, bind('notes')))), areas, actionsBar, history);
                focusHeading(bar.firstChild);
                return;
            }
            const websites = new Map(config.stores.map(store => [store.website, store.websiteName])),
                displays = {hide: t('Hide the method'), notice: t('Hide and explain on cart and checkout')},
                type = select(types, draft.type, value => {
                    if (draft.methods && !window.confirm(t('Clear method codes when switching the method type?'))) {
                        type.value = draft.type;
                        return;
                    }
                    draft.type = value;
                    if (draft.display === 'unavailable') { draft.display = 'hide'; }
                    draft.methods = '';
                    changed();
                    renderEditor(true);
                });
            if (draft.type === 'shipping') { displays.unavailable = t('Show as unavailable with a reason'); }
            page.replaceChildren(node('div', 'kk-box',
                node('div', 'kk-grid', field(t('Rule name'), name),
                    field(t('Status'), select(status, draft.status, bind('status'))),
                    field(t('Priority'), input(draft.priority, bind('priority'), 'number'), t('0 runs first. Ties use the lower rule ID.')),
                    field(t('Method type'), type),
                    field(t('Action'), select(actions, draft.action, bind('action')),
                        t('Keep protects native methods from later rules. It cannot enable a provider.')),
                    field(t('Configured shortcuts'), picker, t('Carrier shortcuts cover every service. Availability depends on the store.'))),
                field(t('Method codes'), method, t('Separate codes with commas. Use a trailing * to match a prefix.')),
                node('div', 'kk-grid', field(t('Checkout channel'), select({all: t('All channels'), ...channels}, draft.channel, bind('channel'))),
                    field(t('Internal notes'), input(draft.notes, bind('notes')))),
                node('div', 'kk-checks', checkbox(t('Stop lower-priority rules of this type when conditions match'), draft.stop, bind('stop'))),
                fieldset(t('Websites'), node('div', 'kk-checks', ...Array.from(websites, ([key, name]) => check('websites', key, name)))),
                fieldset(t('Store views'), scope, node('small', '', t('Empty selections include all. If both are set, both scopes must match.')))),
                node('section', 'kk-box', node('h3', '', t('Shopper experience')),
                    node('div', 'kk-grid', field(t('Blocked method'), select(displays, draft.display, bind('display'))),
                        field(t('Message'), input(draft.message, bind('message')), t('Plain text. Use {method} for the code and {products} for matching SKUs.'))),
                    ...(draft.type === 'shipping' ? [node('div', 'kk-checks', checkbox(t('Show one reason per carrier'), draft.once, bind('once')))] : []),
                    node('details', '', node('summary', '', t('Messages by store view')),
                        node('div', 'kk-grid', ...config.stores.map(store => field(storeList[store.id],
                            input(draft.messages[store.id], v => { draft.messages[store.id] = v; changed(); })))))),
                conditions,
                node('details', 'kk-box', node('summary', '', t('Promotions and exceptions')),
                    node('small', '', t('Exemptions win. Activation bypasses only the condition groups. Separate values with commas.')),
                    node('div', 'kk-grid', field(t('Activate for cart price rule IDs'), input(draft.activate_on, bind('activate_on'))),
                        field(t('Skip for cart price rule IDs'), input(draft.skip_on, bind('skip_on'))),
                        field(t('Skip for coupon codes'), input(draft.skip_coupons, bind('skip_coupons'))))),
                node('details', 'kk-box', node('summary', '', t('Schedule in store time')),
                    node('div', 'kk-grid', field(t('From date'), input(draft.from, bind('from'), 'date')),
                        field(t('Through date'), input(draft.to, bind('to'), 'date')),
                        field(t('Start time'), input(draft.start, bind('start'), 'time')),
                        field(t('End time'), input(draft.end, bind('end'), 'time'))), fieldset(t('Days of the week'), weekdays),
                    field(t('Skip dates'), input(draft.skip_dates, bind('skip_dates'), 'text', '2026-12-25, 2027-01-01')),
                    node('small', '', t('Leave days unchecked for every day. Overnight windows belong to the starting day. The end time is exclusive.'))),
                actionsBar, history);
            renderConditions();
            if (focusType) {
                type.focus();
            } else {
                focusHeading(bar.firstChild);
            }

            function renderConditions(groupFocus = -1, conditionFocus = -1, compareFocus = false) {
                const addCondition = () => ({field: 'country', operator: 'in', value: ''}),
                    refresh = (group, condition, compare) => { changed(); renderConditions(group, condition, compare); },
                    addGroup = button(t('Add group'), () => {
                        draft.groups.push({match: 'all', conditions: [addCondition()]});
                        refresh(draft.groups.length - 1, 0);
                    });
                let target = addGroup;
                conditions.replaceChildren(node('h3', '', t('Conditions')),
                    node('div', 'kk-row', field(t('Match groups'), select(joins, draft.match, bind('match'))), addGroup));
                if (!draft.groups.length) {
                    conditions.append(node('p', 'kk-warn', t('No conditions. This rule applies to every cart in scope.')));
                }
                draft.groups.forEach((group, index) => {
                    const item = (group.scope || 'cart') !== 'cart',
                        productField = key => config.itemFields.includes(key) || key.startsWith('attribute:'),
                        evaluate = select(scopes, group.scope || 'cart', v => {
                                if (v !== 'cart' && group.conditions.some(r => !productField(r.field))) {
                                    if (!window.confirm(t('Replace non-product conditions in this group with SKU fields?'))) {
                                        evaluate.value = group.scope || 'cart';
                                        return;
                                    }
                                    group.conditions = group.conditions.map(r => productField(r.field) ? r : {...addCondition(), field: 'sku'});
                                }
                                group.scope = v;
                                if (['count', 'quantity', 'amount'].includes(v)) {
                                    group.operator ||= 'gte';
                                    group.value ??= '1';
                                } else {
                                    delete group.operator;
                                    delete group.value;
                                }
                                refresh(index);
                            }),
                        controls = node('div', 'kk-row', field(t('Evaluate'), evaluate),
                            field(t('Match conditions'), select(joins, group.match, v => { group.match = v; changed(); }))),
                        box = fieldset(t('Condition group') + ' ' + (index + 1), controls);
                    if (index === groupFocus) { target = evaluate; }
                    if (['count', 'quantity', 'amount'].includes(group.scope)) {
                        controls.append(field(t('Compare total'), select(comparisons, group.operator, v => { group.operator = v; changed(); })),
                            field(t('Threshold'), input(group.value, v => { group.value = v; changed(); }, 'number')));
                    }
                    controls.append(button(t('Add condition'), () => {
                        group.conditions.push(item ? {...addCondition(), field: 'sku'} : addCondition());
                        refresh(index, group.conditions.length - 1);
                    }), button(t('Remove group'), () => {
                        draft.groups.splice(index, 1);
                        refresh(Math.min(index, Math.max(0, draft.groups.length - 1)));
                    }, 'kk-link'));
                    group.conditions.forEach((row, n) => {
                        const numeric = config.numeric.includes(row.field),
                            choices = Object.fromEntries(Object.entries({...config.fields, ...config.attributes}).filter(([key]) =>
                                item ? productField(key) : draft.type === 'payment' || !config.paymentOnly.includes(key) || key === row.field)),
                            op = numeric ? comparisons : row.field === 'zone' ? textOps :
                                {...textOps, ...presence, ...(row.field === 'registered' ? dates :
                                    companyValues[row.field] || ['sales_rule', 'catalog_rule', 'company_role_id'].includes(row.field) ? {} : contains)},
                            hints = {country: 'US, CA', postcode: 'K1A..K9Z, 01000..01999', sku: 'BULKY-*', virtual: 'yes, no',
                                shipping: 'flatrate_flatrate', customer_group: '0, 1', currency: 'USD, EUR', company_role_id: '3, 7',
                                ...Object.fromEntries(Object.entries(companyValues).map(([key, values]) => [key, Object.keys(values).join(', ')]))},
                            value = input(row.value, v => { row.value = v; changed(); }, 'text', numeric ? '100.00' : hints[row.field] || ''),
                            chooseField = select(choices, row.field, v => {
                                delete row.days;
                                delete row.statuses;
                                Object.assign(row, {field: v, operator: config.numeric.includes(v) ? 'gte' : 'in', value: ''});
                                refresh(index, n);
                            }),
                            compare = select(op, row.operator, v => { row.operator = v; refresh(index, n, true); }),
                            removeCondition = button(t('Remove'), () => {
                                group.conditions.splice(n, 1);
                                if (!group.conditions.length) {
                                    draft.groups.splice(index, 1);
                                    refresh(Math.min(index, Math.max(0, draft.groups.length - 1)));
                                    return;
                                }
                                refresh(index, Math.min(n, group.conditions.length - 1));
                            }, 'kk-link');
                        value.disabled = ['empty', 'present'].includes(row.operator);
                        removeCondition.setAttribute('aria-label', t('Remove condition') + ' ' + (n + 1));
                        if (index === groupFocus && n === conditionFocus) { target = compareFocus ? compare : chooseField; }
                        box.append(node('div', 'kk-condition',
                            field(t('Field'), chooseField), field(t('Comparison'), compare), field(t('Value'), value), removeCondition));
                        if (row.field === 'zone') {
                            const zones = config.rules.filter(r => r.type === 'zone').map(r => [r.id, r.name + ' · ' + status[r.status] + ' #' + r.id]),
                                choose = select({'': t('Add a delivery zone…'), ...Object.fromEntries(zones)}, '', key => {
                                    if (key) {
                                        value.value = row.value = [...new Set([...row.value.split(',').map(v => v.trim()).filter(Boolean), key])].join(', ');
                                        choose.value = '';
                                        changed();
                                    }
                                });
                            box.append(zones.length ? field(t('Saved zones'), choose) : node('small', '', t('Create a zone in the rule library first.')));
                        }
                        if (['order_count', 'order_sales'].includes(row.field)) {
                            const codes = input(row.statuses, v => { row.statuses = v; changed(); }),
                                choose = select({'': t('Add a status…'), ...config.statuses}, '', key => {
                                    if (key) {
                                        codes.value = row.statuses = [...new Set([...codes.value.split(',').map(v => v.trim()).filter(Boolean), key])].join(',');
                                        choose.value = '';
                                        changed();
                                    }
                                });
                            box.append(node('div', 'kk-grid', field(t('Lookback in days'), input(row.days ?? 0, v => {
                                row.days = v || 0;
                                changed();
                            }, 'number'), t('0 includes the entire history.')),
                            field(t('Order statuses'), codes, t('Leave blank for all statuses.')), field(t('Add status'), choose)));
                        }
                        if (row.field.includes(':')) {
                            const options = node('div', 'kk-row');
                            if (!config.attributes[row.field]) {
                                options.append(node('span', 'kk-warn', t('Unavailable attribute. Choose another field.')));
                            } else if (!value.disabled) {
                                options.append(button(t('Look up option IDs'), () => request({operation: 'options', field: row.field}, items => {
                                    const map = Object.fromEntries(items.map(item => [item.value, item.label + ' · ' + item.value]));
                                    const picker = select({'': t('Add an option…'), ...map}, '', key => {
                                        if (key) {
                                            const tokens = row.value.split(',').map(v => v.trim()).filter(Boolean);
                                            value.value = row.value = [...new Set([...tokens, key])].join(', ');
                                            changed();
                                            picker.value = '';
                                        }
                                    });
                                    options.replaceChildren(field(t('Attribute options'), picker,
                                        t('Up to 500 standard options. You can also enter option IDs manually.')));
                                    picker.focus();
                                })));
                            }
                            box.append(options);
                        }
                        if (row.field === 'customer_group') {
                            box.append(node('small', '', Object.values(groupList).join(' · ')));
                        }
                    });
                    conditions.append(node('div', 'kk-group', box));
                });
                conditions.append(node('small', '', t('Text accepts comma-separated values and * at either end. Postcode ranges use two dots. Amounts use the store base currency.')));
                if (groupFocus >= 0) { target.focus(); }
            }
        }

        function simulate(focusVirtual = false) {
            notice();
            const output = node('div', 'kk-output'),
                scope = node('small'),
                grid = node('div', 'kk-grid'),
                sample = node('div', 'kk-grid'),
                prices = node('div'),
                optional = node('div', 'kk-grid'),
                lines = node('div'),
                lineKeys = new Set(['sku', 'category', 'line_qty', 'line_price', 'line_total']),
                visible = new Set(['customer_group', 'virtual', 'country', 'postcode', 'region', 'city', 'subtotal', 'discounted', 'qty', 'weight', 'shipping']),
                windows = new Map(),
                addLine = button(t('Add product line'), () => { scenario.items.push({line_qty: '1'}); drawLines(scenario.items.length - 1); }),
                virtual = select({no: t('No'), yes: t('Yes')}, scenario.virtual, value => {
                    scenario.virtual = value;
                    simulate(true);
                }),
                update = key => value => {
                    scenario[key] = value;
                    output.replaceChildren();
                    if (key === 'store_id') { updateScope(); }
                    if (key === 'shipping_codes') { drawPrices(); }
                },
                run = () => request({operation: 'simulate', scenario, rule: draft, id, revision}, data => {
                    const heading = node('h3', '', t('Comparison') + ' · ' + data.now);
                    output.replaceChildren(heading);
                    if (!data.enabled) {
                        output.append(node('p', 'kk-warn', t('Enforcement is off for this store. Proposed results assume it is on.')));
                    }
                    if ('zone_match' in data) {
                        output.append(node('p', data.zone_match ? 'kk-ok' : 'kk-warn',
                            data.zone_match === null ? t('Enter the missing address fields to evaluate this zone.') :
                                data.zone_match ? t('Address is in this zone.') : t('Address is outside this zone.')));
                    }
                    data.empty.forEach(type => output.append(node('p', 'kk-warn', types[type] + ' · ' +
                        t('All candidate methods would be blocked. Review the rules or add an exception.'))));
                    const table = tableWithHeaders([t('Candidate'), t('Live'), t('Proposed'), t('Decision')]),
                        body = node('tbody'),
                        decision = blocked => node('span', blocked ? 'kk-warn' : 'kk-ok', blocked ? t('Blocked') : t('Kept'));
                    data.rows.forEach(row => {
                        const trace = node('details', '', node('summary', '', row.winner || t('No matching decision')));
                        row.trace.forEach(step => {
                            trace.append(node('p', '', step.name + ' · ' + results[step.result]));
                            const labels = {...textOps, ...presence, ...comparisons, ...contains, ...dates};
                            step.checks.forEach(check => trace.append(node('small', '',
                                (check.matched ? t('Matched') : t('Unmatched')) + ' · ' + t('Group') + ' ' + check.group + ' · ' +
                                (config.fields[check.field] || config.attributes[check.field] || scopes[check.field] || check.field) + ' ' +
                                ('actual' in check ? (check.actual === null ? t('Unknown') : check.actual) + ' ' : '') +
                                (['any_item', 'no_item', 'all_items'].includes(check.field) ? t('of') + ' ' + check.lines :
                                    labels[check.operator] + ' ' + check.value))));
                        });
                        body.append(node('tr', '', node('td', '', node('small', '', types[row.type]), node('code', '', row.code)),
                            node('td', '', decision(row.live)), node('td', '', decision(row.proposed)), node('td', '', trace)));
                    });
                    table.append(body);
                    output.append(scrollRegion(t('Method comparison'), table));
                    if (data.pairs.length) {
                        const matrix = tableWithHeaders([t('Shipping'), t('Live payments'), t('Proposed payments')]), rows = node('tbody');
                        data.pairs.forEach(pair => {
                            const cell = key => node('td', '', !pair.eligible[key] ? t('Shipping blocked') :
                                pair[key].length ? pair[key].join(', ') : node('span', 'kk-warn', t('No payment available')));
                            rows.append(node('tr', '', node('td', '', node('code', '', pair.code)), cell('live'), cell('proposed')));
                        });
                        matrix.append(rows);
                        output.append(node('h3', '', t('Payment by delivery method')), scrollRegion(t('Payment by delivery method'), matrix),
                            node('small', '', t('Each row uses the charge and total entered for that delivery or falls back to the sample cart.')));
                    }
                    if (data.rows.length) {
                        const expect = {};
                        for (const type of ['shipping', 'payment']) {
                            const offered = data.rows.filter(row => row.type === type);
                            if (offered.length) { expect[type] = offered.filter(row => !row.proposed).map(row => row.code); }
                        }
                        const eligible = data.pairs.filter(pair => pair.eligible.proposed);
                        if (eligible.length) {
                            expect.pairs = Object.fromEntries(eligible.map(pair => [pair.code, pair.proposed]));
                        }
                        const sample = JSON.parse(JSON.stringify(scenario));
                        sample.now = data.now;
                        output.append(node('div', 'kk-row', button(t('Export checkout test'), () => {
                            const test = {name: draft?.name || t('Checkout comparison'), scenario: sample, expect};
                            if (draft && id) {
                                test.replace = {id, revision};
                            }
                            download({cases: [test]}, 'checkout-test.json');
                        }), node('small', '', t('Save the synthetic cart and proposed results for the CLI. Export the draft separately.'))));
                    }
                    focusHeading(heading);
                });

            function updateScope() {
                const store = config.stores.find(s => s.id === Number(scenario.store_id));
                scope.textContent = store ? store.timezone + ' · ' + store.currency : '';
            }

            updateScope();
            bar.replaceChildren(node('h2', '', draft ? t('Test the draft') : t('Simulate checkout')),
                button(draft ? t('Back to draft') : t('Back to rules'), () => draft ? renderEditor() : library()),
                button(t('Compare methods'), run, 'primary'));
            grid.append(field(t('Store view'), select(storeList, scenario.store_id, update('store_id'))),
                field(t('Checkout channel'), select(channels, scenario.channel, update('channel'))),
                field(t('Local time'), input(scenario.now, update('now'), 'datetime-local'), t('Blank uses the current time.')));
            const fields = {...config.fields};
            delete fields.zone;
            [...config.rules.filter(r => r.id !== id && r.status !== 'disabled'), ...(draft ? [draft] : [])].forEach(rule => {
                if (rule.skip_on || rule.activate_on) { visible.add('sales_rule'); }
                if (rule.skip_coupons) { visible.add('coupon'); }
                (rule.groups || []).forEach(group => group.conditions.forEach(row => {
                    visible.add(row.field);
                    if ((group.scope || 'cart') !== 'cart') { lineKeys.add(row.field); }
                    if (['order_count', 'order_sales'].includes(row.field)) {
                        const key = Number(row.days || 0) + ':' + [...new Set((row.statuses || '').split(',').map(v => v.trim()))].join(',');
                        if (!windows.has(key)) { windows.set(key, new Set()); }
                        windows.get(key).add(row.field);
                    }
                    if (config.attributes[row.field]) {
                        fields[row.field] = config.attributes[row.field];
                    }
                }));
            });
            if (scenario.virtual === 'yes') {
                ['country', 'postcode', 'city', 'region'].forEach(key => {
                    visible.add('billing_' + key);
                    delete fields[key];
                });
                delete fields.shipping;
                delete fields.weight;
                delete fields.shipping_cost;
            }
            Object.entries(fields).forEach(([key, title]) => {
                let control;
                if (key === 'customer_group') {
                    control = select(groupList, scenario[key], update(key));
                } else if (key === 'virtual') {
                    control = virtual;
                } else if (companyValues[key]) {
                    control = select({'': t('Unknown'), ...companyValues[key]}, scenario[key] || '', update(key));
                } else if (key === 'company_role_id') {
                    control = input(scenario[key], update(key), 'text', '3, 7');
                } else {
                    control = input(scenario[key], update(key), config.numeric.includes(key) ? 'number' : 'text');
                }
                if (!windows.size || !['order_count', 'order_sales'].includes(key)) {
                    (visible.has(key) ? grid : optional).append(field(title, control));
                }
            });
            const history = scenario.history || {};
            delete scenario.history;
            windows.forEach((keys, key) => {
                scenario.history ||= {};
                scenario.history[key] = history[key] || {};
                keys.forEach(name => grid.append(field(fields[name] + ' · ' + key, input(scenario.history[key][name], v => {
                    scenario.history[key][name] = v;
                    output.replaceChildren();
                }, 'number'), t('Period in days and status codes. Zero days means all time.'))));
            });
            function drawLines(focusLine = -1) {
                lines.replaceChildren();
                output.replaceChildren();
                scenario.items.forEach((row, i) => {
                    const fieldsForLine = node('div', 'kk-grid', ...Array.from(lineKeys, key =>
                        field(fields[key] || key, input(row[key], v => {
                            row[key] = v;
                            output.replaceChildren();
                        }, config.numeric.includes(key) ? 'number' : 'text'))));
                    lines.append(node('div', 'kk-group', fieldset(t('Product line') + ' ' + (i + 1), fieldsForLine,
                        button(t('Remove line'), () => {
                            scenario.items.splice(i, 1);
                            drawLines(Math.min(i, scenario.items.length - 1));
                            if (!scenario.items.length) { addLine.focus(); }
                        }, 'kk-link'))));
                    if (i === focusLine) { fieldsForLine.querySelector('input').focus(); }
                });
            }
            drawLines();
            function drawPrices() {
                const keys = [...new Set(scenario.shipping_codes.split(',').map(v => v.trim()).filter(Boolean))];
                scenario.shipping_totals = Object.fromEntries(keys.filter(key => /^[a-zA-Z0-9_.:/-]+$/.test(key)).slice(0, 50)
                    .map(key => [key, Object.hasOwn(scenario.shipping_totals || {}, key) ? scenario.shipping_totals[key] : {}]));
                prices.replaceChildren();
                Object.entries(scenario.shipping_totals).forEach(([code, totals]) => {
                    prices.append(node('div', 'kk-group', node('code', '', code), node('div', 'kk-grid',
                        ...['shipping_cost', 'grand_total'].map(key => field(config.fields[key], input(totals[key], v => {
                            totals[key] = v;
                            output.replaceChildren();
                        }, 'number'))))));
                });
            }
            drawPrices();
            ['shipping', 'payment'].forEach(type => {
                const key = type + '_codes';
                sample.append(field(types[type], input(scenario[key], update(key))));
            });
            page.replaceChildren(node('p', 'kk-help', t('Live uses saved active rules. Proposed includes preview rules and the open draft, regardless of its status. Test sample data only.')),
                node('section', 'kk-box', node('h3', '', t('Candidate methods')), sample,
                    node('small', '', t('Enter exact codes separated by commas. This checks rules only. It does not request rates or contact payment providers.'))),
                node('section', 'kk-box', node('h3', '', t('Sample cart')), scope, grid,
                    node('small', '', t('Use comma-separated product values. Payment uses the selected shipping code. For virtual carts the destination is the billing address.'))),
                ...(scenario.virtual === 'yes' ? [] : [node('details', 'kk-box', node('summary', '', t('Amounts by delivery method')),
                    node('small', '', t('Enter the actual totals for each rate. Blank amounts use the sample cart.')), prices)]),
                node('details', 'kk-box', node('summary', '', t('Additional cart and customer facts')), optional),
                node('section', 'kk-box', node('h3', '', t('Product lines')),
                    node('small', '', t('Add separate products for mixed carts. Supplied line values take precedence over cart-level product fields.')),
                    lines, addLine),
                button(t('Compare methods'), run, 'primary'), output);
            if (focusVirtual) {
                virtual.focus();
            } else {
                focusHeading(bar.firstChild);
            }
        }

        window.addEventListener('beforeunload', event => {
            if (dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        if (['category', 'product_id'].includes(config.target) && config.entity > 0) {
            assign(config.target, config.entity, false);
        } else {
            library(false);
        }
    };
});
