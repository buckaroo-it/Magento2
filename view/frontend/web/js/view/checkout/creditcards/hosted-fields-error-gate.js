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

(function (root, factory) {
    'use strict';

    var gate = factory();

    root.BuckarooHostedFieldsErrorGate = gate;

    if (typeof define === 'function' && define.amd) {
        define([], function () {
            return gate;
        });
    }
}(typeof window !== 'undefined' ? window : this, function () {
    'use strict';

    /**
     * Absorbs event bursts and the ordering race between a Blur and the trailing
     * Invalid event for the same keystroke. Not a user-facing delay: a shopper only
     * ever waits this long when a message is about to appear anyway.
     */
    var RENDER_DEBOUNCE_MS = 250;

    /**
     * A blank field is reported as an Empty event and, in the same burst, an Invalid
     * event carrying the SDK's "required" text. Focusing a blank field also sends a
     * lone Empty, and the first keystroke after it sends a genuine Invalid, so only an
     * Invalid arriving this soon after the Empty counts as "required".
     */
    var EMPTY_INVALID_PAIR_MS = 100;

    var TARGET_CARD_HOLDER_NAME = 'CardHolderName';
    var TARGET_CARD_NUMBER = 'CardNumber';
    var TARGET_EXPIRY_DATE = 'ExpiryDate';
    var TARGET_CVC = 'Cvc';

    var EVENT_BLUR = 'Blur';
    var EVENT_FOCUS = 'Focus';
    var EVENT_VALID = 'Valid';
    var EVENT_INVALID = 'Invalid';
    var EVENT_EMPTY = 'Empty';

    var EMPTY_FIELD_STATE = {
        message: '',
        isValid: false,
        isEmpty: true,
        isTouched: false
    };

    /**
     * Resolve the SDK's target type names, falling back to the literals when the SDK
     * is not (yet) on the page or renames its enum.
     *
     * @returns {Object}
     */
    function resolveTargetTypes() {
        var sdk = typeof window !== 'undefined' ? window.BuckarooHostedFieldsSdk : null;
        var enumerated = sdk && sdk.EventTargetType ? sdk.EventTargetType : {};

        return {
            cardHolderName: enumerated.CardHolderName || TARGET_CARD_HOLDER_NAME,
            cardNumber: enumerated.CardNumber || TARGET_CARD_NUMBER,
            expiryDate: enumerated.ExpiryDate || TARGET_EXPIRY_DATE,
            cvc: enumerated.Cvc || TARGET_CVC
        };
    }

    /**
     * Write a message into an error element, if that element is on the page.
     *
     * @param {String} elementId
     * @param {String} message
     */
    function writeMessage(elementId, message) {
        var element = document.getElementById(elementId);

        if (element) {
            element.innerText = message;
        }
    }

    /**
     * @param {Object} options
     * @param {Object} options.errorElementIds Element ids keyed by field name:
     *                                         cardHolderName, cardNumber, expiryDate, cvc
     * @param {Object} [options.messages]      Optional texts keyed by field name, each
     *                                         { empty: String, invalid: String }. They
     *                                         replace the SDK's own (pre-localized) text so
     *                                         the shop can translate them; a missing text
     *                                         falls back to what the SDK reports.
     * @returns {Object}
     */
    function createErrorGate(options) {
        var errorElementIds = (options || {}).errorElementIds || {};
        var messages = (options || {}).messages || {};
        var targetTypes = resolveTargetTypes();

        /** Maps an SDK target type onto our field name. */
        var fieldNamesByTarget = {};
        var states = {};
        var timers = {};

        /** When each field last reported Empty, to recognise its paired Invalid. */
        var emptyReportedAt = {};

        /**
         * "This field is required" is only fair once the shopper tries to pay. While
         * they are still working through the form an untouched empty field is not a
         * mistake, so those messages stay hidden until showAll() opens the gate.
         */
        var isShowingEmptyMessages = false;

        fieldNamesByTarget[targetTypes.cardHolderName] = 'cardHolderName';
        fieldNamesByTarget[targetTypes.cardNumber] = 'cardNumber';
        fieldNamesByTarget[targetTypes.expiryDate] = 'expiryDate';
        fieldNamesByTarget[targetTypes.cvc] = 'cvc';

        Object.keys(errorElementIds).forEach(function (fieldName) {
            states[fieldName] = EMPTY_FIELD_STATE;
            timers[fieldName] = null;
            emptyReportedAt[fieldName] = null;
        });

        /**
         * Pick the text to show for a field: the shop's own message when configured,
         * otherwise the one the SDK sent along with the event.
         *
         * @param {String} fieldName
         * @param {String} kind 'empty' or 'invalid'
         * @param {*} sdkMessage
         * @returns {String}
         */
        function resolveMessage(fieldName, kind, sdkMessage) {
            var configured = messages[fieldName] ? messages[fieldName][kind] : null;

            if (typeof configured === 'string' && configured !== '') {
                return configured;
            }

            return sdkMessage || '';
        }

        /**
         * @param {String} fieldName
         * @returns {Boolean} Whether an Invalid arriving now belongs to an Empty.
         */
        function isPairedWithEmpty(fieldName) {
            var reportedAt = emptyReportedAt[fieldName];

            return reportedAt !== null && Date.now() - reportedAt <= EMPTY_INVALID_PAIR_MS;
        }

        function cancelPendingRender(fieldName) {
            if (timers[fieldName] !== null) {
                clearTimeout(timers[fieldName]);
                timers[fieldName] = null;
            }
        }

        /**
         * Render what the current state says should be visible for this field.
         *
         * @param {String} fieldName
         */
        function render(fieldName) {
            var state = states[fieldName];
            var isReportable = !state.isEmpty || isShowingEmptyMessages;
            var shouldShow = state.isTouched && !state.isValid && isReportable;

            writeMessage(errorElementIds[fieldName], shouldShow ? state.message : '');
        }

        /**
         * Replace a field's state and render immediately.
         *
         * @param {String} fieldName
         * @param {Object} changes
         */
        function applyAndRender(fieldName, changes) {
            cancelPendingRender(fieldName);
            states[fieldName] = Object.assign({}, states[fieldName], changes);
            render(fieldName);
        }

        /**
         * Replace a field's state, then render after the debounce window — but only
         * for a field the shopper has already left once. An untouched field stays
         * silent no matter what it reports while being filled in.
         *
         * @param {String} fieldName
         * @param {Object} changes
         */
        function applyAndRenderDebounced(fieldName, changes) {
            cancelPendingRender(fieldName);
            states[fieldName] = Object.assign({}, states[fieldName], changes);

            if (!states[fieldName].isTouched) {
                return;
            }

            timers[fieldName] = setTimeout(function () {
                timers[fieldName] = null;
                render(fieldName);
            }, RENDER_DEBOUNCE_MS);
        }

        return {
            /**
             * Feed the gate every event the SDK session emits.
             *
             * @param {Object} event
             */
            handle: function (event) {
                if (!event) {
                    return;
                }

                var fieldName = fieldNamesByTarget[event.targetType];

                if (!fieldName || !errorElementIds[fieldName]) {
                    return;
                }

                switch (event.eventType) {
                    case EVENT_FOCUS:
                        // The shopper is working on this field again: get out of the way.
                        applyAndRender(fieldName, { isTouched: false });
                        break;

                    case EVENT_BLUR:
                        applyAndRender(fieldName, { isTouched: true });
                        break;

                    case EVENT_VALID:
                        emptyReportedAt[fieldName] = null;
                        applyAndRender(fieldName, {
                            isValid: true,
                            isEmpty: false,
                            message: ''
                        });
                        break;

                    case EVENT_INVALID:
                        applyAndRenderDebounced(fieldName, {
                            isValid: false,
                            isEmpty: false,
                            message: resolveMessage(
                                fieldName,
                                isPairedWithEmpty(fieldName) ? 'empty' : 'invalid',
                                event.data
                            )
                        });
                        emptyReportedAt[fieldName] = null;
                        break;

                    case EVENT_EMPTY:
                        emptyReportedAt[fieldName] = Date.now();
                        // Keep the message for the place order attempt, but stay quiet
                        // about a field the shopper simply has not reached yet.
                        applyAndRenderDebounced(fieldName, {
                            isValid: false,
                            isEmpty: true,
                            message: resolveMessage(fieldName, 'empty', event.data)
                        });
                        break;

                    default:
                        // Filled and any future event type carry no display meaning.
                        break;
                }
            },

            /**
             * Surface every outstanding message at once, for the place order attempt.
             */
            showAll: function () {
                isShowingEmptyMessages = true;

                Object.keys(states).forEach(function (fieldName) {
                    applyAndRender(fieldName, { isTouched: true });
                });
            },

            /**
             * Drop all state and clear the error elements, for a form reset.
             */
            reset: function () {
                isShowingEmptyMessages = false;

                Object.keys(states).forEach(function (fieldName) {
                    cancelPendingRender(fieldName);
                    states[fieldName] = EMPTY_FIELD_STATE;
                    emptyReportedAt[fieldName] = null;
                    writeMessage(errorElementIds[fieldName], '');
                });
            }
        };
    }

    return {
        createErrorGate: createErrorGate
    };
}));
