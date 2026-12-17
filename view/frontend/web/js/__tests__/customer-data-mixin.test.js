/**
 * Unit tests for customer-data-mixin.js (BTI-2288)
 *
 * When the store does not provide instant-purchase, the name is removed from the browser's
 * list of sections to reload; every other pending reload is kept.
 *
 * Run with:  npx jest --config view/frontend/web/js/__tests__/jest.config.js
 */

'use strict';

const loadFactory = require('./amd');

const CORE_SECTIONS = ['cart', 'customer', 'last-ordered-items', 'messages'];

let mixin;
let invalidation;
let knownSections;
let initNamespaceStorage;

function fakeStorage(names) {
    const items = new Set(names);

    return {
        keys: () => Array.from(items),
        remove: (name) => items.delete(name),
    };
}

const wrapper = {
    wrap: (original, wrapperFn) => function (...args) {
        return wrapperFn.call(this, original.bind(this), ...args);
    },
};

beforeEach(() => {
    knownSections = [...CORE_SECTIONS, 'captcha'];
    invalidation = fakeStorage([]);
    initNamespaceStorage = jest.fn(() => ({ localStorage: invalidation }));

    const optionalSections = loadFactory('../model/optional-customer-sections')();
    const sectionConfig = { getSectionNames: () => knownSections };

    mixin = loadFactory('../customer-data-mixin')({ initNamespaceStorage }, sectionConfig, wrapper, optionalSections);
});

function initWith(storedNames) {
    invalidation = fakeStorage(storedNames);
    const originalInit = jest.fn(() => invalidation.keys());
    const customerData = mixin({ init: originalInit });

    return { reloaded: customerData.init(), originalInit };
}

test('removes instant-purchase when Magento_InstantPurchase is disabled, before customer data loads', () => {
    const { reloaded, originalInit } = initWith(['instant-purchase', 'cart']);

    expect(originalInit).toHaveBeenCalledTimes(1);
    expect(reloaded).toEqual(['cart']);
    expect(initNamespaceStorage).toHaveBeenCalledWith('mage-cache-storage-section-invalidation');
});

test('keeps instant-purchase when Magento_InstantPurchase is enabled', () => {
    knownSections = [...CORE_SECTIONS, 'captcha', 'instant-purchase'];

    const { reloaded } = initWith(['instant-purchase']);

    expect(reloaded).toEqual(['instant-purchase']);
});

test('keeps every pending section that is not one of the optional sections', () => {
    const { reloaded } = initWith(['cart', 'checkout-data', 'some-third-party-section', 'captcha']);

    expect(reloaded).toEqual(['cart', 'checkout-data', 'some-third-party-section', 'captcha']);
});

test('removes nothing when the list of known sections is missing', () => {
    knownSections = [];

    const { reloaded } = initWith(['instant-purchase', 'cart']);

    expect(reloaded).toEqual(['instant-purchase', 'cart']);
});

test('still loads customer data when browser storage is unavailable', () => {
    initNamespaceStorage.mockImplementation(() => {
        throw new Error('SecurityError');
    });
    const originalInit = jest.fn();

    mixin({ init: originalInit }).init();

    expect(originalInit).toHaveBeenCalledTimes(1);
});
