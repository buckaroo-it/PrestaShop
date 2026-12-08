/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * @author    Buckaroo.nl <plugins@buckaroo.nl>
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */
// Run with: node --test tests/js/
const test = require('node:test');
const assert = require('node:assert/strict');
const { renderBuckarooError } = require('../../views/js/buckaroo-error.js');

// Minimal element: records text and children; parsing markup is not supported.
function createElement(tagName) {
    const element = {
        tagName: tagName.toUpperCase(),
        className: '',
        id: '',
        attributes: {},
        children: [],
        textContent: '',
        setAttribute(name, value) {
            this.attributes[name] = String(value);
        },
        appendChild(child) {
            this.children.push(child);
            return child;
        },
        prepend(child) {
            this.children.unshift(child);
        },
    };
    Object.defineProperty(element, 'innerHTML', {
        set() {
            throw new Error('innerHTML must not be used');
        },
    });

    return element;
}

function createDocument(target) {
    return {
        createElement,
        querySelector: () => target,
    };
}

function findItem(wrapper) {
    return wrapper.children[0].children[0].children[0];
}

test('a message containing markup renders as text', () => {
    const target = createElement('div');
    const message = '<b>Declined</b> &amp; <i>try again</i>';

    const wrapper = renderBuckarooError(createDocument(target), message);

    assert.equal(target.children[0], wrapper);
    const item = findItem(wrapper);
    assert.equal(item.tagName, 'LI');
    assert.equal(item.textContent, message);
    assert.equal(item.children.length, 0);
});

test('the alert keeps the theme classes and role', () => {
    const wrapper = renderBuckarooError(createDocument(createElement('div')), 'Declined');

    assert.equal(wrapper.className, 'js-buckaroo-payment-error');
    const alert = wrapper.children[0];
    assert.equal(alert.className, 'alert alert-danger');
    assert.equal(alert.attributes.role, 'alert');
    assert.equal(alert.children[0].id, 'buckaroo-notifications');
});

test('nothing is added without a message or a target', () => {
    const target = createElement('div');

    assert.equal(renderBuckarooError(createDocument(target), ''), null);
    assert.equal(renderBuckarooError(createDocument(target), undefined), null);
    assert.equal(renderBuckarooError(createDocument(target), { toString: () => 'x' }), null);
    assert.equal(target.children.length, 0);
    assert.equal(renderBuckarooError(createDocument(null), 'Declined'), null);
});
