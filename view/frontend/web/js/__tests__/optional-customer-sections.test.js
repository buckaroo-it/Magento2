/**
 * Unit tests for model/optional-customer-sections.js (BTI-2288)
 *
 * Run with:  npx jest --config view/frontend/web/js/__tests__/jest.config.js
 */

'use strict';

const loadFactory = require('./amd');

let optionalSections;

beforeEach(() => {
    optionalSections = loadFactory('../model/optional-customer-sections')();
});

test('a logged-in Buckaroo order refreshes instant-purchase', () => {
    expect(optionalSections.getSectionsForUrl('https://shop.example/rest/default/V1/buckaroo/payment-information'))
        .toEqual(['instant-purchase']);
});

test('matches any store code and a query string', () => {
    expect(optionalSections.getSectionsForUrl('/rest/nl_store/V1/buckaroo/payment-information?x=1'))
        .toEqual(['instant-purchase']);
});

test('other URLs get no optional sections', () => {
    [
        '/rest/default/V1/guest-buckaroo/AbC123/payment-information',
        '/rest/default/V1/carts/mine/payment-information',
        '/rest/default/V1/buckaroo/payment-information/extra',
        '/customer/account/editPost',
        undefined,
    ].forEach((url) => expect(optionalSections.getSectionsForUrl(url)).toEqual([]));
});

test('returns a copy that callers may change', () => {
    optionalSections.getSectionsForUrl('/rest/default/V1/buckaroo/payment-information').push('x');

    expect(optionalSections.getSectionsForUrl('/rest/default/V1/buckaroo/payment-information'))
        .toEqual(['instant-purchase']);
});

test('names lists every optional section', () => {
    expect(optionalSections.names).toEqual(['instant-purchase']);
});
