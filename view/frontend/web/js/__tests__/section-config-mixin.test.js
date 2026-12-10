/**
 * Unit tests for section-config-mixin.js (BTI-2288)
 *
 * After a Buckaroo order, instant-purchase is refreshed only when the store provides it
 * (Magento_InstantPurchase enabled).
 *
 * Run with:  npx jest --config view/frontend/web/js/__tests__/jest.config.js
 */

'use strict';

const loadFactory = require('./amd');

const ORDER_URL = 'https://shop.example/rest/default/V1/buckaroo/payment-information';
const GUEST_ORDER_URL = 'https://shop.example/rest/default/V1/guest-buckaroo/AbC123/payment-information';
const ORDER_SECTIONS = ['cart', 'last-ordered-items', 'captcha', 'messages'];

let mixin;
let sectionConfig;
let knownSections;

const wrapper = {
    wrap: (original, wrapperFn) => function (...args) {
        return wrapperFn.call(this, original.bind(this), ...args);
    },
};

beforeEach(() => {
    knownSections = [...ORDER_SECTIONS, 'instant-purchase'];

    const optionalSections = loadFactory('../model/optional-customer-sections')();
    mixin = loadFactory('../section-config-mixin')(wrapper, optionalSections);
    sectionConfig = mixin({
        getAffectedSections: (url) => (url.includes('payment-information') ? [...ORDER_SECTIONS] : ['messages']),
        getSectionNames: () => knownSections,
    });
});

test('a logged-in order refreshes instant-purchase when the store provides it', () => {
    expect(sectionConfig.getAffectedSections(ORDER_URL)).toEqual([...ORDER_SECTIONS, 'instant-purchase']);
});

test('skips instant-purchase when Magento_InstantPurchase is disabled', () => {
    knownSections = [...ORDER_SECTIONS];

    expect(sectionConfig.getAffectedSections(ORDER_URL)).toEqual(ORDER_SECTIONS);
});

test('leaves the guest order URL unchanged', () => {
    expect(sectionConfig.getAffectedSections(GUEST_ORDER_URL)).toEqual(ORDER_SECTIONS);
});

test('leaves other URLs unchanged', () => {
    expect(sectionConfig.getAffectedSections('/rest/default/V1/carts/mine/payment-information'))
        .toEqual(ORDER_SECTIONS);
    expect(sectionConfig.getAffectedSections('/customer/account/editPost')).toEqual(['messages']);
});

test('does not add instant-purchase twice', () => {
    expect(mixin.addOptionalSections(['cart', 'instant-purchase'], ORDER_URL, knownSections))
        .toEqual(['cart', 'instant-purchase']);
});

test('leaves the sections unchanged when the list of known sections is missing', () => {
    expect(mixin.addOptionalSections(['cart'], ORDER_URL, undefined)).toEqual(['cart']);
});
