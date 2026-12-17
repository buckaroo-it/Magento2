/**
 * Unit tests for creditcards/hosted-fields-error-gate.js
 *
 * Covers the shop-translatable messages (BTI-135): when the renderer passes its own
 * texts, they replace the SDK's pre-localized `event.data`; without them, the SDK
 * text is still shown as before.
 *
 * Run with:  npx jest --config view/frontend/web/js/view/checkout/creditcards/__tests__/jest.config.js
 */

'use strict';

const ERROR_IDS = {
    cardHolderName: 'cc-name-error',
    cardNumber: 'cc-number-error',
    expiryDate: 'cc-expiry-error',
    cvc: 'cc-cvc-error'
};

const SHOP_MESSAGES = {
    cardHolderName: { empty: 'Required (shop)', invalid: 'Bad name (shop)' },
    cardNumber: { empty: 'Required (shop)', invalid: 'Bad number (shop)' },
    expiryDate: { empty: 'Required (shop)', invalid: 'Bad date (shop)' },
    cvc: { empty: 'Required (shop)', invalid: 'Bad CVC (shop)' }
};

let elements;
let createErrorGate;

function text(fieldName) {
    return elements[ERROR_IDS[fieldName]].innerText;
}

function event(targetType, eventType, data) {
    return { targetType, eventType, data };
}

beforeEach(() => {
    jest.useFakeTimers();

    elements = {};
    Object.values(ERROR_IDS).forEach((id) => {
        elements[id] = { innerText: '' };
    });
    global.document = { getElementById: (id) => elements[id] || null };

    // UMD module: without AMD `define`, Node's CommonJS `this` (module.exports) is the root.
    ({ createErrorGate } = require('../hosted-fields-error-gate').BuckarooHostedFieldsErrorGate);
});

afterEach(() => {
    jest.useRealTimers();
    delete global.document;
});

describe('configured messages', () => {
    test('an invalid field shows the shop message instead of the SDK text', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('CardNumber', 'Blur'));
        gate.handle(event('CardNumber', 'Invalid', 'Ungültige Kartennummer'));
        jest.runAllTimers();

        expect(text('cardNumber')).toBe('Bad number (shop)');
    });

    test('each field uses its own invalid message', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        [['CardHolderName', 'cardHolderName'], ['ExpiryDate', 'expiryDate'], ['Cvc', 'cvc']]
            .forEach(([target]) => {
                gate.handle(event(target, 'Blur'));
                gate.handle(event(target, 'Invalid', 'sdk text'));
            });
        jest.runAllTimers();

        expect(text('cardHolderName')).toBe('Bad name (shop)');
        expect(text('expiryDate')).toBe('Bad date (shop)');
        expect(text('cvc')).toBe('Bad CVC (shop)');
    });

    test('empty fields show the shop required message once the shopper tries to pay', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('Cvc', 'Empty', 'CVC ist erforderlich'));
        jest.runAllTimers();
        expect(text('cvc')).toBe('');

        gate.showAll();

        expect(text('cvc')).toBe('Required (shop)');
    });

    test('a field that becomes valid clears the shop message', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('CardNumber', 'Blur'));
        gate.handle(event('CardNumber', 'Invalid', 'sdk'));
        jest.runAllTimers();
        gate.handle(event('CardNumber', 'Valid'));

        expect(text('cardNumber')).toBe('');
    });
});

describe('blank fields (SDK sends Empty, then Invalid with its "required" text)', () => {
    test('the Invalid that follows an Empty shows the shop required message', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('CardNumber', 'Blur'));
        gate.handle(event('CardNumber', 'Empty', null));
        gate.handle(event('CardNumber', 'Invalid', 'Kartennummer erforderlich'));
        jest.runAllTimers();

        expect(text('cardNumber')).toBe('Required (shop)');
    });

    test('typing again after the field was blank switches back to the invalid message', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('Cvc', 'Blur'));
        gate.handle(event('Cvc', 'Empty', null));
        gate.handle(event('Cvc', 'Invalid', 'CVC ist erforderlich'));
        gate.handle(event('Cvc', 'Invalid', 'Ungültige CVC'));
        jest.runAllTimers();

        expect(text('cvc')).toBe('Bad CVC (shop)');
    });

    test('a valid event in between forgets the pending Empty', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('ExpiryDate', 'Blur'));
        gate.handle(event('ExpiryDate', 'Empty', null));
        gate.handle(event('ExpiryDate', 'Valid'));
        gate.handle(event('ExpiryDate', 'Invalid', 'Ungültiges Ablaufdatum'));
        jest.runAllTimers();

        expect(text('expiryDate')).toBe('Bad date (shop)');
    });

    test('the first keystroke after focusing a blank field is a real invalid', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        // Focusing a blank field: SDK sends a lone Empty.
        gate.handle(event('ExpiryDate', 'Focus'));
        gate.handle(event('ExpiryDate', 'Empty', null));
        // The shopper types a moment later.
        jest.advanceTimersByTime(400);
        gate.handle(event('ExpiryDate', 'Invalid', 'Ungültiges Ablaufdatum'));
        gate.handle(event('ExpiryDate', 'Blur'));

        expect(text('expiryDate')).toBe('Bad date (shop)');
    });

    test('reset forgets the pending Empty', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS, messages: SHOP_MESSAGES });

        gate.handle(event('CardHolderName', 'Empty', null));
        gate.reset();
        gate.handle(event('CardHolderName', 'Blur'));
        gate.handle(event('CardHolderName', 'Invalid', 'Ungültiger Name'));
        jest.runAllTimers();

        expect(text('cardHolderName')).toBe('Bad name (shop)');
    });
});

describe('fallback to the SDK text', () => {
    test('without configured messages the SDK text is shown', () => {
        const gate = createErrorGate({ errorElementIds: ERROR_IDS });

        gate.handle(event('CardNumber', 'Blur'));
        gate.handle(event('CardNumber', 'Invalid', 'Ungültige Kartennummer'));
        jest.runAllTimers();

        expect(text('cardNumber')).toBe('Ungültige Kartennummer');
    });

    test('an empty or missing configured text falls back to the SDK text', () => {
        const gate = createErrorGate({
            errorElementIds: ERROR_IDS,
            messages: { cardNumber: { invalid: '' }, cvc: {} }
        });

        gate.handle(event('CardNumber', 'Blur'));
        gate.handle(event('CardNumber', 'Invalid', 'sdk number'));
        gate.handle(event('Cvc', 'Empty', 'sdk cvc required'));
        jest.runAllTimers();
        gate.showAll();

        expect(text('cardNumber')).toBe('sdk number');
        expect(text('cvc')).toBe('sdk cvc required');
    });
});
