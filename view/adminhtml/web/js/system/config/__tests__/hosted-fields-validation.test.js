/**
 * Buckaroo Magento 2 payment module (https://www.buckaroo.eu/)
 *
 * Copyright (c) Buckaroo B.V.
 * See LICENSE for license details.
 *
 * Support: support@buckaroo.nl
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   MIT
 */
/**
 * Unit tests for system/config/hosted-fields-validation.js
 *
 * Covers when the Hosted Fields Client ID and Client Secret are required in the admin form: the mode is
 * selected as Test or Live on the scope being edited, or inherited as Test or Live from a parent scope.
 * Bancontact has its own credentials, required while its "Hosted Fields" setting is Yes.
 *
 * Run with:  npx jest --config view/adminhtml/web/js/system/config/__tests__/jest.config.js
 */

'use strict';

const RULE = 'buckaroo-required-if-hosted-fields-active';
const CREDIT_CARDS = {
    prefix: 'payment_us_buckaroo_magento2_payment_section_buckaroo_magento2_creditcards_',
    toggle: 'active'
};
const BANCONTACT = {
    prefix: 'payment_us_buckaroo_magento2_payment_section_buckaroo_magento2_mrcash_buckaroo_magento2_default_',
    toggle: 'hosted_fields'
};
const CREDENTIALS = ['hosted_fields_client_id', 'hosted_fields_client_secret'];

let elements;
let rules;
let init;
let PREFIX;
let TOGGLE;

/**
 * Minimal stand-in for the DOM elements the module reads
 */
function element(id, props) {
    return Object.assign({
        id,
        tagName: 'INPUT',
        value: '',
        disabled: false,
        classes: new Set(),
        data: {},
        handlers: {}
    }, props);
}

/**
 * Minimal jQuery covering the calls hosted-fields-validation.js makes
 */
function createJquery() {
    function wrap(list) {
        const first = list[0];

        return {
            length: list.length,
            prop: (name) => (first ? first[name] : undefined),
            val: () => (first ? first.value : undefined),
            attr: (name) => (first ? first[name] : undefined),
            data(key, value) {
                if (value === undefined) {
                    return first ? first.data[key] : undefined;
                }
                list.forEach((el) => { el.data[key] = value; });
                return this;
            },
            toggleClass(name, state) {
                list.forEach((el) => (state ? el.classes.add(name) : el.classes.delete(name)));
                return this;
            },
            on(event, handler) {
                list.forEach((el) => { el.handlers[event] = handler; });
                return this;
            },
            each(callback) {
                list.forEach((el, index) => callback.call(el, index, el));
                return this;
            }
        };
    }

    function $(selector) {
        if (selector === null || selector === undefined) {
            return wrap([]);
        }
        if (typeof selector !== 'string') {
            return wrap([selector]);
        }

        const endsWith = selector.match(/^select\[id\$="(.+)"\]$/);
        if (endsWith) {
            return wrap(Object.values(elements).filter((el) => el.tagName === 'SELECT' && el.id.endsWith(endsWith[1])));
        }
        if (selector.charAt(0) === '#') {
            const el = elements[selector.slice(1)];
            return wrap(el ? [el] : []);
        }

        throw new Error('Unsupported selector in test: ' + selector);
    }

    $.trim = (value) => String(value).trim();
    $.each = (list, callback) => list.forEach((item, index) => callback(index, item));
    $.validator = {
        addMethod: (name, method) => { rules[name] = method; }
    };

    return $;
}

/**
 * Build the config form rows and load the module the way RequireJS would
 *
 * @param {{mode: string, modeInherited?: boolean, credentialsInherited?: boolean}} form
 * @param {{prefix: string, toggle: string}} [method] Payment method group the credentials belong to
 */
function loadForm(form, method = CREDIT_CARDS) {
    elements = {};
    rules = {};
    PREFIX = method.prefix;
    TOGGLE = method.toggle;

    const add = (el) => { elements[el.id] = el; };

    add(element(PREFIX + TOGGLE, { tagName: 'SELECT', value: form.mode, disabled: !!form.modeInherited }));
    add(element(PREFIX + TOGGLE + '_inherit', { checked: !!form.modeInherited }));
    CREDENTIALS.forEach((field) => {
        add(element(PREFIX + field, { disabled: !!form.credentialsInherited }));
        add(element('row_' + PREFIX + field));
    });

    global.document = { getElementById: (id) => elements[id] || null };

    let factory;
    global.define = (deps, moduleFactory) => { factory = moduleFactory; };
    jest.isolateModules(() => require('../hosted-fields-validation'));
    init = factory(createJquery(), (text) => text);
    init();
}

function credential(field = 'hosted_fields_client_id') {
    return elements[PREFIX + field];
}

function isValid(value, field) {
    return rules[RULE](value, credential(field));
}

function isMarkedRequired(field) {
    return elements['row_' + PREFIX + field].classes.has('buckaroo-required');
}

/**
 * Simulate the merchant ticking or unticking "Use Default" for the mode select
 *
 * @param {boolean} inherited
 */
function toggleModeInherit(inherited) {
    const select = elements[PREFIX + TOGGLE];

    elements[PREFIX + TOGGLE + '_inherit'].checked = inherited;
    select.disabled = inherited;
    elements[PREFIX + TOGGLE + '_inherit'].handlers.change();
}

afterEach(() => {
    delete global.document;
    delete global.define;
});

describe('mode selected on the scope being edited', () => {
    test.each(['1', '2'])('mode %s makes empty credentials invalid and marks them required', (mode) => {
        loadForm({ mode });

        CREDENTIALS.forEach((field) => {
            expect(isValid('', field)).toBe(false);
            expect(isValid('   ', field)).toBe(false);
            expect(isMarkedRequired(field)).toBe(true);
        });
    });

    test.each(['1', '2'])('mode %s accepts filled or masked credentials', (mode) => {
        loadForm({ mode });

        expect(isValid('client-id')).toBe(true);
        expect(isValid('******')).toBe(true);
    });

    test('mode off leaves empty credentials valid and not required', () => {
        loadForm({ mode: '0' });

        CREDENTIALS.forEach((field) => {
            expect(isValid('', field)).toBe(true);
            expect(isMarkedRequired(field)).toBe(false);
        });
    });

    test('changing the mode to Test marks the credentials required', () => {
        loadForm({ mode: '0' });

        elements[PREFIX + 'active'].value = '1';
        elements[PREFIX + 'active'].handlers.change();

        expect(isMarkedRequired('hosted_fields_client_id')).toBe(true);
        expect(isValid('')).toBe(false);
    });
});

describe('mode inherited from a parent scope', () => {
    test.each(['1', '2'])('inherited mode %s makes empty overridden credentials invalid and marks them required', (mode) => {
        loadForm({ mode, modeInherited: true });

        CREDENTIALS.forEach((field) => {
            expect(isValid('', field)).toBe(false);
            expect(isMarkedRequired(field)).toBe(true);
        });
    });

    test('inherited mode off leaves empty credentials valid and not required', () => {
        loadForm({ mode: '0', modeInherited: true });

        CREDENTIALS.forEach((field) => {
            expect(isValid('', field)).toBe(true);
            expect(isMarkedRequired(field)).toBe(false);
        });
    });

    test('credentials that are inherited themselves count as filled', () => {
        loadForm({ mode: '1', modeInherited: true, credentialsInherited: true });

        expect(isValid('')).toBe(true);
    });

    test('re-ticking "Use Default" goes back to the inherited mode, not the value picked meanwhile', () => {
        loadForm({ mode: '1', modeInherited: true });

        toggleModeInherit(false);
        elements[PREFIX + 'active'].value = '0';
        elements[PREFIX + 'active'].handlers.change();
        expect(isMarkedRequired('hosted_fields_client_id')).toBe(false);

        toggleModeInherit(true);
        expect(isMarkedRequired('hosted_fields_client_id')).toBe(true);
        expect(isValid('')).toBe(false);
    });

    test('ticking "Use Default" when the inherited mode is unknown does not block the form', () => {
        loadForm({ mode: '1' });

        toggleModeInherit(true);

        expect(isMarkedRequired('hosted_fields_client_id')).toBe(false);
        expect(isValid('')).toBe(true);
    });
});

describe('Bancontact Hosted Fields setting', () => {
    test('Yes makes empty Bancontact credentials invalid and marks them required', () => {
        loadForm({ mode: '1' }, BANCONTACT);

        CREDENTIALS.forEach((field) => {
            expect(isValid('', field)).toBe(false);
            expect(isMarkedRequired(field)).toBe(true);
        });
    });

    test('No leaves empty Bancontact credentials valid and not required', () => {
        loadForm({ mode: '0' }, BANCONTACT);

        CREDENTIALS.forEach((field) => {
            expect(isValid('', field)).toBe(true);
            expect(isMarkedRequired(field)).toBe(false);
        });
    });

    test('switching to Yes marks the Bancontact credentials required', () => {
        loadForm({ mode: '0' }, BANCONTACT);

        elements[PREFIX + TOGGLE].value = '1';
        elements[PREFIX + TOGGLE].handlers.change();

        expect(isMarkedRequired('hosted_fields_client_secret')).toBe(true);
        expect(isValid('', 'hosted_fields_client_secret')).toBe(false);
    });

    test('inherited Yes makes empty overridden Bancontact credentials invalid', () => {
        loadForm({ mode: '1', modeInherited: true }, BANCONTACT);

        expect(isValid('')).toBe(false);
        expect(isMarkedRequired('hosted_fields_client_id')).toBe(true);
    });
});
