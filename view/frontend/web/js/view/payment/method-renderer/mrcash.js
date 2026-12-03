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
/*browser:true*/
/*global define*/
define(
    [
        'require',
        'jquery',
        'ko',
        'mage/url',
        'mageUtils',
        'buckaroo/checkout/payment/default',
        'Magento_Checkout/js/model/payment/additional-validators',
        'Buckaroo_Magento2/js/action/place-order',
        'buckaroo/checkout/common',
        'buckaroo/checkout/creditcards/error-gate'
    ],
    function (
        require,
        $,
        ko,
        urlBuilder,
        utils,
        Component,
        additionalValidators,
        placeOrderAction,
        checkoutCommon,
        errorGate
    ) {
        'use strict';

        /** Choice the shopper makes when the QR code is offered next to the card */
        var PAYMENT_MODE_CARD = 'card',
            PAYMENT_MODE_QR = 'qr';

        /** Checkout mode sent with the order; the server pays with the Hosted Fields session for "hosted_fields" */
        var CHECKOUT_MODE_HOSTED_FIELDS = 'hosted_fields',
            CHECKOUT_MODE_REDIRECT = 'redirect';

        return Component.extend({
            defaults: {
                template: 'Buckaroo_Magento2/payment/buckaroo_magento2_mrcash',
                paymentMode: PAYMENT_MODE_CARD,
                hostedFieldsError: '',
                isHostedFieldsValid: false
            },

            redirectAfterPlaceOrder: false,
            sdkClient: null,
            hostedFieldsErrorGate: null,
            sessionId: null,
            sessionExpiresAt: 0,
            refreshTimer: null,

            /**
             * Incremented for every Hosted Fields session, so a session that is still starting when a newer one
             * replaces it (re-render, Clear, refresh) never mounts its fields.
             */
            sessionCount: 0,

            initObservable: function () {
                this._super().observe(['paymentMode', 'hostedFieldsError', 'isHostedFieldsValid']);

                this.usesHostedFields = ko.pureComputed(function () {
                    return Boolean(this.buckaroo.hostedFields) && this.paymentMode() === PAYMENT_MODE_CARD;
                }, this);

                this.showHostedFields = ko.pureComputed(function () {
                    return this.isChecked() === this.getCode() && this.usesHostedFields();
                }, this);

                this.canPlaceOrder = ko.pureComputed(function () {
                    return this.isChecked() === this.getCode()
                        && (!this.usesHostedFields() || this.isHostedFieldsValid());
                }, this);

                this.showHostedFields.subscribe(function (visible) {
                    if (!visible) {
                        this.stopHostedFieldsSession();
                    }
                }, this);

                return this;
            },

            /**
             * Called from afterRender once the Hosted Fields containers are in the DOM
             */
            initHostedFields: function () {
                this.startHostedFieldsSession('');
            },

            /**
             * Click handler of the Clear link
             *
             * @returns {boolean}
             */
            clearHostedFields: function () {
                this.startHostedFieldsSession($.mage.__('Payment form has been cleared.'));

                return false;
            },

            /**
             * Start a new Hosted Fields session, replacing the current one
             *
             * @param {string} message Shown above the fields once they are reset
             */
            async startHostedFieldsSession(message) {
                var session = this.stopHostedFieldsSession();

                this.hostedFieldsError(message);

                try {
                    const token = await this.fetchToken();
                    const sdk = await this.loadSdk();

                    if (session !== this.sessionCount) {
                        return;
                    }

                    this.sessionExpiresAt = Date.now() + token.expires_in * 1000;
                    this.refreshTimer = setTimeout(function () {
                        this.startHostedFieldsSession(
                            $.mage.__('We are refreshing the payment form, because the session has expired.')
                        );
                    }.bind(this), Math.max(token.expires_in * 1000 - 1000, 0));

                    await this.mountHostedFields(sdk, token, session);
                } catch (error) {
                    if (session === this.sessionCount) {
                        this.hostedFieldsError(
                            $.mage.__('An error occurred, please try another payment method or try again later.')
                        );
                    }
                }
            },

            /**
             * End the current Hosted Fields session and remove its fields
             *
             * @returns {number} Number of the session that may start next
             */
            stopHostedFieldsSession: function () {
                clearTimeout(this.refreshTimer);
                this.refreshTimer = null;
                this.sdkClient = null;
                this.sessionId = null;
                this.isHostedFieldsValid(false);

                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.reset();
                    this.hostedFieldsErrorGate = null;
                }

                $('#bc-name-wrapper, #bc-number-wrapper, #bc-expiry-wrapper').empty();

                return ++this.sessionCount;
            },

            /**
             * Request a Hosted Fields token for the Bancontact credentials
             *
             * @returns {Promise<{access_token: string, expires_in: number, issuers: string[]}>}
             */
            async fetchToken() {
                const response = await $.ajax({
                    url: urlBuilder.build('/buckaroo/credentialschecker/gettoken'),
                    type: 'POST',
                    headers: {'X-Requested-From': 'MagentoFrontend'},
                    data: {
                        form_key: checkoutCommon.getFormKey(),
                        payment_method: this.getCode()
                    }
                });

                if (response.error) {
                    throw new Error(response.message);
                }

                return response.data;
            },

            /**
             * Load the Hosted Fields SDK only when Bancontact Hosted Fields are shown
             *
             * @returns {Promise<Object>}
             */
            loadSdk: function () {
                return new Promise(function (resolve, reject) {
                    require(['BuckarooHostedFieldsSdk'], resolve, function (error) {
                        // Let the next session (Clear, reselecting Bancontact) try to load it again
                        (error.requireModules || []).forEach(function (module) {
                            require.undef(module);
                        });
                        reject(error);
                    });
                });
            },

            /**
             * Start the SDK session and mount the Bancontact fields (Bancontact cards have no CVC)
             *
             * @param {Object} sdk
             * @param {Object} token
             * @param {number} session
             */
            async mountHostedFields(sdk, token, session) {
                const client = new sdk.HFClient(token.access_token);
                const gate = errorGate.createErrorGate({
                    errorElementIds: {
                        cardHolderName: 'bc-name-error',
                        cardNumber: 'bc-number-error',
                        expiryDate: 'bc-expiry-error'
                    },
                    messages: this.getValidationMessages()
                });
                const styling = this.getHostedFieldsStyling();
                const placeholders = this.buckaroo.placeholders || {};

                client.setLanguage(document.documentElement.lang.split(/[-_]/)[0]);
                client.setSupportedServices(token.issuers);

                this.sdkClient = client;
                this.hostedFieldsErrorGate = gate;

                await client.startSession(function (event) {
                    if (session !== this.sessionCount) {
                        return;
                    }

                    client.handleValidation(event);
                    gate.handle(event);
                    this.isHostedFieldsValid(client.formIsValid());

                    if (this.isHostedFieldsValid()) {
                        this.hostedFieldsError('');
                    }
                }.bind(this));

                if (session !== this.sessionCount) {
                    return;
                }

                await Promise.all([
                    client.mountCardHolderName('#bc-name-wrapper', {
                        id: 'bcname',
                        placeHolder: placeholders.cardholderName || 'John Doe',
                        labelSelector: '#bc-name-label',
                        baseStyling: styling
                    }),
                    client.mountCardNumber('#bc-number-wrapper', {
                        id: 'bcnumber',
                        placeHolder: placeholders.cardNumber || '6703 xxxx xxxx xxxx',
                        labelSelector: '#bc-number-label',
                        baseStyling: styling
                    }),
                    client.mountExpiryDate('#bc-expiry-wrapper', {
                        id: 'bcexpiry',
                        placeHolder: placeholders.expiryDate || 'MM / YY',
                        labelSelector: '#bc-expiry-label',
                        baseStyling: styling
                    })
                ]);
            },

            /**
             * Field styling from the Bancontact Hosted Fields settings, with the Credit Card defaults
             *
             * @returns {Object}
             */
            getHostedFieldsStyling: function () {
                const configured = this.buckaroo.styling || {};
                const value = function (key, fallback) {
                    return configured[key] ? configured[key] : fallback;
                };
                const styling = {
                    fontSize: value('fontSize', '14px'),
                    fontStyle: 'normal',
                    fontWeight: 400,
                    fontFamily: value('fontFamily', 'Open Sans, Helvetica Neue, Helvetica, Arial, sans-serif'),
                    textAlign: 'left',
                    textTransform: 'none',
                    background: value('backgroundColor', '#fefefe'),
                    color: value('textColor', '#333333'),
                    placeholderColor: value('placeholderColor', '#888888'),
                    borderRadius: value('borderRadius', '5px'),
                    padding: '8px 10px',
                    boxShadow: 'none',
                    transition: 'border-color 0.2s ease, box-shadow 0.2s ease'
                };

                if (configured.borderColor) {
                    styling.border = '1px solid ' + configured.borderColor;
                }

                return styling;
            },

            /**
             * Validation texts, run through Magento's translations like the Credit Card Hosted Fields
             *
             * @returns {Object}
             */
            getValidationMessages: function () {
                const requiredMessage = $.mage.__('This is a required field.');

                return {
                    cardHolderName: {
                        empty: requiredMessage,
                        invalid: $.mage.__('Please enter a valid cardholder name.')
                    },
                    cardNumber: {
                        empty: requiredMessage,
                        invalid: $.mage.__('Please enter a valid card number.')
                    },
                    expiryDate: {
                        empty: requiredMessage,
                        invalid: $.mage.__('Please enter a valid expiry date.')
                    }
                };
            },

            /**
             * @inheritdoc
             */
            placeOrder: function (data, event) {
                if (event) {
                    event.preventDefault();
                }

                if (!this.isPlaceOrderActionAllowed() || !this.validate() || !additionalValidators.validate()) {
                    return false;
                }

                if (this.usesHostedFields()) {
                    this.payWithHostedFields();
                } else {
                    this.submitOrder(false);
                }

                return true;
            },

            /**
             * Submit the Hosted Fields session, then place the order with it
             */
            async payWithHostedFields() {
                const client = this.sdkClient;

                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.showAll();
                }

                if (!client || !this.isHostedFieldsValid()) {
                    return;
                }

                if (Date.now() > this.sessionExpiresAt) {
                    this.startHostedFieldsSession($.mage.__('Session expired, please try again.'));
                    return;
                }

                this.isPlaceOrderActionAllowed(false);

                try {
                    this.sessionId = await client.submitSession();
                } catch (error) {
                    this.sessionId = null;
                }

                if (client !== this.sdkClient) {
                    // The session was replaced (refresh, Clear) while it was being submitted
                    this.isPlaceOrderActionAllowed(true);
                    return;
                }

                if (!this.sessionId) {
                    this.isPlaceOrderActionAllowed(true);
                    this.startHostedFieldsSession($.mage.__('Payment processing failed. Please try again.'));
                    return;
                }

                this.submitOrder(true);
            },

            /**
             * Place the order
             *
             * @param {boolean} redirectOnSuccess Go to the success page when Buckaroo needs no redirect
             */
            submitOrder: function (redirectOnSuccess) {
                this.isPlaceOrderActionAllowed(false);

                $.when(placeOrderAction(this.getData(), redirectOnSuccess, this.messageContainer))
                    .fail(function () {
                        this.isPlaceOrderActionAllowed(true);

                        // A Hosted Fields session can only be paid once
                        if (this.usesHostedFields()) {
                            this.startHostedFieldsSession('');
                        }
                    }.bind(this))
                    .done(this.afterPlaceOrder.bind(this));
            },

            /**
             * Show the QR code page for a QR code payment; card payments are redirected by the place order action
             */
            afterPlaceOrder: function () {
                var response = window.checkoutConfig.payment.buckaroo.responseData;

                if (this.paymentMode() === PAYMENT_MODE_QR && response.RequiredAction !== undefined) {
                    utils.submit({
                        url: this.buckaroo.redirecturl,
                        data: response
                    });
                }
            },

            /**
             * @inheritdoc
             */
            getData: function () {
                var additionalData = {client_side_mode: this.getCheckoutMode()};

                if (additionalData.client_side_mode === CHECKOUT_MODE_HOSTED_FIELDS) {
                    additionalData.customer_encrypteddata = this.sessionId;
                }

                return {
                    method: this.item.method,
                    po_number: null,
                    additional_data: additionalData
                };
            },

            /**
             * @returns {string}
             */
            getCheckoutMode: function () {
                if (this.buckaroo.qrCode && this.paymentMode() === PAYMENT_MODE_QR) {
                    return PAYMENT_MODE_QR;
                }

                return this.usesHostedFields() ? CHECKOUT_MODE_HOSTED_FIELDS : CHECKOUT_MODE_REDIRECT;
            }
        });
    }
);
