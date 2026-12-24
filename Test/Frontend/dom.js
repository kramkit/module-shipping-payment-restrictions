'use strict';

// Minimal DOM contract for running the module's controls and live regions without a browser.
function makeDocument() {
    const document = {};

    class Element {
        constructor(tagName) {
            this.tagName = tagName;
            this.className = '';
            this.attributes = {};
            this.dataset = {};
            this.elements = [];
            this.listeners = {};
            this.parent = null;
            this.replacements = 0;
        }

        get firstChild() { return this.elements[0]; }
        get lastChild() { return this.elements.at(-1); }
        get children() { return this.elements.filter(child => child instanceof Element); }
        get isConnected() { return document.body.contains(this); }
        get textContent() { return this.elements.map(child => child instanceof Element ? child.textContent : child).join(''); }
        set textContent(value) { this.replaceChildren(String(value)); }

        append(...children) {
            for (const child of children) {
                if (child instanceof Element) {
                    if (child.tagName === '#fragment') {
                        this.append(...child.elements.slice());
                        continue;
                    }
                    if (child.parent) {
                        child.parent.elements = child.parent.elements.filter(element => element !== child);
                    }
                    child.parent = this;
                }
                this.elements.push(child instanceof Element ? child : String(child));
            }
        }

        appendChild(child) { this.append(child); }
        add(option) { this.append(option); }
        replaceChildren(...children) {
            this.children.forEach(child => { child.parent = null; });
            this.elements = [];
            this.replacements += 1;
            this.append(...children);
            if (!document.activeElement?.isConnected) {
                document.activeElement = document.body;
            }
        }

        setAttribute(name, value) { this.attributes[name] = String(value); }
        getAttribute(name) { return this.attributes[name]; }
        removeAttribute(name) { delete this.attributes[name]; }
        contains(target) { return target === this || this.children.some(child => child.contains(target)); }
        descendants() { return this.children.flatMap(child => [child, ...child.descendants()]); }
        querySelector(selector) {
            return this.descendants().find(element => selector[0] === '.' ? element.className.split(' ').includes(selector.slice(1)) :
                selector[0] === '#' ? element.id === selector.slice(1) : element.tagName === selector);
        }

        addEventListener(name, listener) { this.listeners[name] = listener; }
        dispatchEvent(event) { this.listeners[event.type]?.(event); }
        click() { this.focus(); this.dispatchEvent({type: 'click'}); }
        focus() {
            if (this.isConnected) {
                document.activeElement = this;
            }
        }
        scrollIntoView() {}
        reportValidity() {
            if (this.required && !this.value) {
                this.focus();
                return false;
            }
            return true;
        }
    }

    document.body = new Element('body');
    document.activeElement = document.body;
    document.createElement = name => new Element(name);
    document.createDocumentFragment = () => new Element('#fragment');
    document.querySelector = selector => document.body.querySelector(selector);
    document.getElementById = id => document.body.querySelector('#' + id);
    document.Option = function (text, value) {
        const option = new Element('option');
        option.value = value;
        option.append(text);
        return option;
    };
    return document;
}

function ajaxQueue() {
    const requests = [];

    function ajax(options) {
        const success = [], failure = [];
        const request = {
            options,
            always(handler) { success.push(handler); failure.push(handler); return this; },
            done(handler) { success.push(handler); return this; },
            fail(handler) { failure.push(handler); return this; },
            resolve(payload) { success.forEach(handler => handler(payload)); },
            reject(status = 'error') { failure.forEach(handler => handler({}, status)); },
            abort() { this.reject('abort'); }
        };
        requests.push(request);
        return request;
    }

    return {ajax, requests};
}

module.exports = {makeDocument, ajaxQueue};
