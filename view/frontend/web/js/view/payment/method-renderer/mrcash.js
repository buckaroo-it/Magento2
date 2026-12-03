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
/*global define, requirejs*/
define(
    [
        'jquery',
        'buckaroo/checkout/payment/default',
        'Magento_Checkout/js/model/payment/additional-validators',
        'Buckaroo_Magento2/js/action/place-order',
        'ko',
        'mage/url',
        'mageUtils',
        'buckaroo/checkout/common',
        'buckaroo/checkout/creditcards/error-gate'
    ],
    function (
        $,
        Component,
        additionalValidators,
        placeOrderAction,
        ko,
        urlBuilder,
        utils,
        checkoutCommon,
        errorGate
    ) {
        'use strict';

        /**
         * How the shopper pays with Bancontact; stored as the payment's client_side_mode.
         * The redirect has no mode: it is the standard Bancontact flow.
         */
        var MODE_HOSTED_FIELDS = 'cc';
        var MODE_QR_CODE = 'mobile';
        var MODE_REDIRECT = 'redirect';

        var HOSTED_FIELDS_SERVICE = 'BancontactMrCash';

        var FIELD_WRAPPERS = ['#bc-name-wrapper', '#bc-number-wrapper', '#bc-expiry-wrapper'];

        /**
         * A token is treated as expired this long before it really expires: more than the refresh
         * timer's own margin, so a submission never races the timed refresh.
         */
        var TOKEN_EXPIRY_MARGIN_MS = 2000;

        return Component.extend({
            defaults: {
                template: 'Buckaroo_Magento2/payment/buckaroo_magento2_mrcash',
                checkoutMode: MODE_REDIRECT,
                sessionToken: null
            },
            redirectAfterPlaceOrder: false,

            sdkClient: null,
            hostedFieldsErrorGate: null,
            tokenExpiresAt: null,
            tokenRefreshTimer: null,

            /**
             * Increased by every Hosted Fields initialisation; a pending one that is no longer the
             * latest drops its result instead of mounting a second set of fields.
             */
            hostedFieldsGeneration: 0,

            initObservable: function () {
                this._super().observe(['checkoutMode']);

                this.oauthTokenError = ko.observable('');
                this.paymentError = ko.observable('');
                this.isHostedFieldsValid = ko.observable(false);
                this.isResetting = ko.observable(false);
                this.isSubmitting = ko.observable(false);

                this.checkoutMode(this.getCheckoutModes()[0].value);

                this.isHostedFieldsMode = ko.computed(function () {
                    return this.checkoutMode() === MODE_HOSTED_FIELDS;
                }, this);

                /*
                 * Bancontact's own condition for its Place Order button, on top of Magento's shared
                 * isPlaceOrderActionAllowed (billing address, order in progress): valid card details in the
                 * Hosted Fields mode and no submission in progress. The shared observable is left to Magento,
                 * so nothing leaks into the other payment methods.
                 */
                this.canPlaceBancontactOrder = ko.computed(function () {
                    return !(this.isHostedFieldsMode() && !this.isHostedFieldsValid()) && !this.isSubmitting();
                }, this);

                return this;
            },

            /**
             * The ways to pay that are enabled, in display order
             *
             * @returns {Array<{value: String, label: String}>}
             */
            getCheckoutModes: function () {
                var modes = [];

                if (this.buckaroo.useHostedFields) {
                    modes.push({value: MODE_HOSTED_FIELDS, label: $.mage.__('Bancontact card')});
                } else {
                    modes.push({value: MODE_REDIRECT, label: $.mage.__('Bancontact card or app')});
                }

                if (this.buckaroo.useQrCode) {
                    modes.push({value: MODE_QR_CODE, label: $.mage.__('Bancontact QR code')});
                }

                return modes;
            },

            /**
             * A choice is only shown when more than one way to pay is enabled
             *
             * @returns {Boolean}
             */
            hasModeChoice: function () {
                return this.getCheckoutModes().length > 1;
            },

            /**
             * Called from afterRender each time the Hosted Fields container is rendered
             */
            initHostedFieldsContainer: function () {
                this.removeHostedFieldIframes();
                this.isHostedFieldsValid(false);
                this.oauthTokenError('');
                this.paymentError('');
                this.getOAuthToken();
            },

            /**
             * Retrieve an OAuth token for the Bancontact Hosted Fields and mount them.
             */
            async getOAuthToken() {
                const generation = ++this.hostedFieldsGeneration;

                // Forget the previous session: until this one is mounted nothing can be submitted through it.
                // Its refresh timer and pending field messages are cancelled with it.
                clearTimeout(this.tokenRefreshTimer);
                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.reset();
                }
                this.sdkClient = null;
                this.hostedFieldsErrorGate = null;
                this.tokenExpiresAt = null;
                this.isHostedFieldsValid(false);

                try {
                    const response = await $.ajax({
                        url: urlBuilder.build('/buckaroo/credentialschecker/gettoken'),
                        type: 'POST',
                        headers: {
                            'X-Requested-From': 'MagentoFrontend'
                        },
                        data: {
                            form_key: checkoutCommon.getFormKey(),
                            payment_method: this.getCode()
                        }
                    });

                    if (!this.isCurrentGeneration(generation)) {
                        return;
                    }

                    if (response.error) {
                        this.oauthTokenError(this.getUnavailableMessage());
                        return;
                    }

                    this.tokenExpiresAt = Date.now() + response.data.expires_in * 1000;
                    this.scheduleTokenRefresh(response.data.expires_in);

                    await this.initHostedFields(response.data.access_token, generation);
                } catch (error) {
                    if (this.isCurrentGeneration(generation)) {
                        this.oauthTokenError(this.getUnavailableMessage());
                    }
                }
            },

            /**
             * Whether an initialisation is still the latest one
             *
             * @param {Number} generation
             * @returns {Boolean}
             */
            isCurrentGeneration: function (generation) {
                return generation === this.hostedFieldsGeneration;
            },

            /**
             * @returns {String}
             */
            getUnavailableMessage: function () {
                return $.mage.__('An error occurred, please try another payment method or try again later.');
            },

            /**
             * Reload the fields just before the token expires.
             *
             * @param {Number} expiresIn Seconds
             */
            scheduleTokenRefresh: function (expiresIn) {
                clearTimeout(this.tokenRefreshTimer);
                this.tokenRefreshTimer = setTimeout(() => {
                    // Never tear the fields down while their details are being submitted.
                    if (this.isHostedFieldsMode() && this.isChecked() === this.getCode() && !this.isSubmitting()) {
                        this.resetHostedFields(
                            $.mage.__('We are refreshing the payment form, because the session has expired.')
                        );
                    }
                }, Math.max(expiresIn * 1000 - 1000, 0));
            },

            removeHostedFieldIframes: function () {
                FIELD_WRAPPERS.forEach(function (selector) {
                    $(selector + ' iframe').remove();
                });
            },

            /**
             * Start a new Hosted Fields session, optionally showing why.
             *
             * @param {String} [errorMsg]
             */
            async resetHostedFields(errorMsg = '') {
                if (this.isResetting()) {
                    return;
                }

                this.isResetting(true);
                this.removeHostedFieldIframes();

                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.reset();
                }

                this.sessionToken = null;
                this.isHostedFieldsValid(false);
                this.oauthTokenError('');
                this.paymentError(typeof errorMsg === 'string' ? errorMsg : '');

                try {
                    await this.getOAuthToken();
                } finally {
                    this.isResetting(false);
                }
            },

            clearFields: function () {
                if (!this.isResetting() && !this.isSubmitting()) {
                    this.resetHostedFields($.mage.__('Payment form has been cleared.'));
                }

                return false;
            },

            /**
             * Mount the cardholder name, card number and expiry date; Bancontact cards have no CVC.
             *
             * @param {String} accessToken
             */
            async initHostedFields(accessToken, generation) {
                try {
                    const sdk = await this.loadHostedFieldsSdk();
                    if (!this.isCurrentGeneration(generation)) {
                        return;
                    }

                    const client = new sdk.HFClient(accessToken);
                    client.setLanguage(document.documentElement.lang.split(/[-_]/)[0]);
                    client.setSupportedServices([HOSTED_FIELDS_SERVICE]);

                    const gate = errorGate.createErrorGate({
                        errorElementIds: {
                            cardHolderName: 'bc-name-error',
                            cardNumber: 'bc-number-error',
                            expiryDate: 'bc-expiry-error'
                        },
                        messages: this.getValidationMessages()
                    });

                    // Events of a session that is no longer the latest are ignored.
                    await client.startSession((event) => {
                        if (!this.isCurrentGeneration(generation)) {
                            return;
                        }

                        client.handleValidation(event);
                        gate.handle(event);

                        const valid = client.formIsValid();
                        this.isHostedFieldsValid(valid);

                        if (valid) {
                            this.paymentError('');
                        }
                    });

                    if (!this.isCurrentGeneration(generation)) {
                        return;
                    }

                    this.sdkClient = client;
                    this.hostedFieldsErrorGate = gate;

                    // Drop whatever an earlier initialisation mounted, right before mounting this one.
                    this.removeHostedFieldIframes();

                    const styling = this.getFieldStyling();
                    const placeholders = this.buckaroo.placeholders || {};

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
                } catch (error) {
                    if (this.isCurrentGeneration(generation)) {
                        this.paymentError(
                            $.mage.__('An error occurred while initializing the payment form. Please try again.')
                        );
                    }
                }
            },

            /**
             * Load Buckaroo's Hosted Fields SDK only when the fields are shown.
             *
             * @returns {Promise<Object>}
             */
            loadHostedFieldsSdk: function () {
                return new Promise(function (resolve, reject) {
                    require(['BuckarooHostedFieldsSdk'], function (sdk) {
                        resolve(sdk || window.BuckarooHostedFieldsSdk);
                    }, function (error) {
                        // Forget the failed load, so the next initialisation fetches the script again. The SDK
                        // is mapped to its URL in requirejs-config.js, so undefine the ids RequireJS reports.
                        ((error && error.requireModules) || []).forEach(function (id) {
                            try {
                                requirejs.undef(id);
                            } catch (e) {
                                // Not registered: nothing to forget.
                            }
                        });
                        reject(error);
                    });
                });
            },

            /**
             * Field styling from the Credit and Debit Card Hosted Fields settings, with the same defaults.
             *
             * @returns {Object}
             */
            getFieldStyling: function () {
                const configured = this.buckaroo.styling || {};
                const pick = (value, fallback) => (value && String(value).trim() !== '') ? value : fallback;
                const borderColor = pick(configured.borderColor, '');

                const styling = {
                    fontSize: pick(configured.fontSize, '14px'),
                    fontStyle: 'normal',
                    fontWeight: 400,
                    fontFamily: pick(configured.fontFamily, 'Open Sans, Helvetica Neue, Helvetica, Arial, sans-serif'),
                    textAlign: 'left',
                    textTransform: 'none',
                    background: pick(configured.backgroundColor, '#fefefe'),
                    color: pick(configured.textColor, '#333333'),
                    placeholderColor: pick(configured.placeholderColor, '#888888'),
                    borderRadius: pick(configured.borderRadius, '5px'),
                    padding: '8px 10px',
                    boxShadow: 'none',
                    transition: 'border-color 0.2s ease, box-shadow 0.2s ease',
                    cardLogoStyling: {
                        height: '80%',
                        position: 'absolute',
                        border: '1px solid #d6d6d6',
                        borderRadius: '4px',
                        opacity: '1',
                        transition: 'all 0.3s ease',
                        right: '5px',
                        backgroundColor: 'inherit'
                    }
                };

                if (borderColor) {
                    styling.border = '1px solid ' + borderColor;
                }

                return styling;
            },

            /**
             * Validation texts run through Magento's translations, as for the credit cards.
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
             * Place the order; in the Hosted Fields mode first submit the card details for a token.
             */
            placeOrder: function (data, event) {
                if (event) {
                    event.preventDefault();
                }

                if (!this.isHostedFieldsMode()) {
                    return this._super(data, event);
                }

                this.placeHostedFieldsOrder();
                return false;
            },

            async placeHostedFieldsOrder() {
                // The button is only styled as disabled: one submission at a time, not while the fields are
                // being (re)loaded, and only while Magento allows placing an order (e.g. a billing address is set).
                if (this.isSubmitting() || this.isResetting() || !this.isPlaceOrderActionAllowed()) {
                    return;
                }

                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.showAll();
                }

                if (!this.sdkClient || !this.isHostedFieldsValid() || !this.sdkClient.formIsValid()) {
                    return;
                }

                if (!this.validate() || !additionalValidators.validate()) {
                    return;
                }

                this.isSubmitting(true);

                if (Date.now() > this.tokenExpiresAt - TOKEN_EXPIRY_MARGIN_MS) {
                    await this.resetHostedFields($.mage.__('Session expired, please try again.'));
                    this.isSubmitting(false);
                    return;
                }

                try {
                    const token = await this.sdkClient.submitSession();
                    if (!token || typeof token !== 'string' || token.indexOf('Error submitting session') === 0) {
                        throw new Error('No Hosted Fields token');
                    }
                    this.sessionToken = token;
                } catch (error) {
                    await this.resetHostedFields($.mage.__('Payment processing failed. Please try again.'));
                    this.isSubmitting(false);
                    return;
                }

                // Buckaroo's redirect is followed, and without one the shopper goes to the success page,
                // so the flag stays set on success.
                $.when(placeOrderAction(this.getData(), true, this.messageContainer))
                    .fail(async () => {
                        await this.resetHostedFields();
                        this.isSubmitting(false);
                    })
                    .done(this.afterPlaceOrder.bind(this));
            },

            getData: function () {
                const mode = this.checkoutMode();
                const additionalData = {};

                // Always sent, so a mode left on a restored quote by an earlier attempt is replaced.
                additionalData.client_side_mode = mode;
                if (mode === MODE_HOSTED_FIELDS) {
                    additionalData.customer_encrypteddata = this.sessionToken;
                }

                return {
                    method: this.item.method,
                    po_number: null,
                    additional_data: additionalData
                };
            },

            /**
             * Open the store's QR code page with only the transaction key, or follow Buckaroo's redirect.
             */
            afterPlaceOrder: function () {
                const response = window.checkoutConfig.payment.buckaroo.responseData;

                if (this.checkoutMode() === MODE_QR_CODE && response && response.Key) {
                    utils.submit({
                        url: this.buckaroo.redirecturl,
                        data: {Key: response.Key}
                    });
                    return;
                }

                checkoutCommon.redirectHandle(response);
            }
        });
    }
);
