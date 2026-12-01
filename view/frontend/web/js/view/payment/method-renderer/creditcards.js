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
        'jquery',
        'buckaroo/checkout/payment/default',
        'Magento_Checkout/js/model/payment/additional-validators',
        'Buckaroo_Magento2/js/action/place-order',
        'ko',
        'mage/url',
        'Magento_Checkout/js/checkout-data',
        'Magento_Checkout/js/action/select-payment-method',
        'buckaroo/checkout/common',
        'BuckarooHostedFieldsSdk',
        'buckaroo/checkout/creditcards/error-gate'

    ],
    function (
        $,
        Component,
        additionalValidators,
        placeOrderAction,
        ko,
        urlBuilder,
        checkoutData,
        selectPaymentMethodAction,
        checkoutCommon,
        BuckarooHostedFieldsSdk,
        errorGate
    ) {
        'use strict';

        return Component.extend({
            defaults: {
                template: 'Buckaroo_Magento2/payment/buckaroo_magento2_creditcards',
                encryptedCardData: null,
                service: null
            },

            oauthTokenError: ko.observable(''),
            paymentError: ko.observable(''),
            isPayButtonDisabled: ko.observable(false),
            isResetting: ko.observable(false),
            sdkClient: null,
            hostedFieldsErrorGate: null,
            tokenExpiresAt: null,

            /**
             * Initialize component and retrieve OAuth token.
             */
            initialize: function (options) {
                this._super(options);

                // Subscribe to isPayButtonDisabled to sync with isPlaceOrderActionAllowed
                // This ensures the default payment button is also disabled when hosted fields are invalid
                this.isPayButtonDisabled.subscribe(function(disabled) {
                    if (this.isChecked() === this.getCode()) {
                        this.isPlaceOrderActionAllowed(!disabled);
                    }
                }.bind(this));

                this.isChecked.subscribe(function(selectedMethod) {
                    if (selectedMethod === this.getCode()) {
                        this.isPlaceOrderActionAllowed(!this.isPayButtonDisabled());
                    } else {
                        this.isPlaceOrderActionAllowed(true);
                    }
                }.bind(this));

                return this;
            },

            /**
             * Called from afterRender in the template, ensuring DOM is ready.
             *
             * The template binds this inside a `ko if` on the selected method, so it
             * runs again every time the shopper switches away from credit cards and
             * back. Drop any iframes left by a previous mount first, otherwise the
             * new session's fields are appended next to the stale ones.
             */
            initCreditCardFields: function () {
                this.removeHostedFieldIframes();
                this.getOAuthToken();
            },

            /**
             * Retrieve OAuth token via AJAX.
             */
            async getOAuthToken() {
                try {
                    const response = await $.ajax({
                        url: urlBuilder.build('/buckaroo/credentialschecker/gettoken'),
                        type: 'POST',
                        headers: {
                            'X-Requested-From': 'MagentoFrontend'
                        },
                        data: { form_key: checkoutCommon.getFormKey() }
                    });
                    if (response.error) {
                        this.oauthTokenError($.mage.__("An error occurred, please try another payment method or try again later."));
                    } else {
                        const accessToken = response.data.access_token;
                        const issuers = response.data.issuers;
                        const expiresIn = response.data.expires_in; // lifetime in seconds

                        this.tokenExpiresAt = Date.now() + expiresIn * 1000;

                        this.scheduleTokenRefresh(expiresIn);

                        await this.initHostedFields(accessToken, issuers);
                    }
                } catch (error) {
                    this.oauthTokenError($.mage.__("An error occurred, please try another payment method or try again later."));
                }
            },

            /**
             * Schedule token refresh before expiry.
             */
            scheduleTokenRefresh: function(expiresIn) {
                const refreshTime = Math.max(expiresIn * 1000 - 1000, 0);
                setTimeout(() => {
                    this.resetHostedFields($.mage.__("We are refreshing the payment form, because the session has expired."));
                }, refreshTime);
            },

            /**
             * Remove hosted field iframes from the DOM.
             */
            removeHostedFieldIframes: function() {
                $('#cc-name-wrapper iframe').remove();
                $('#cc-number-wrapper iframe').remove();
                $('#cc-expiry-wrapper iframe').remove();
                $('#cc-cvc-wrapper iframe').remove();
            },

            /**
             * Unified function to reset hosted fields.
             * @param {String} [errorMsg] Optional error message to display.
             */
            async resetHostedFields(errorMsg = '') {
                // Prevent multiple simultaneous reset operations
                if (this.isResetting()) {
                    return;
                }

                this.isResetting(true);
                this.removeHostedFieldIframes();

                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.reset();
                }

                // Clear all payment data and errors
                this.encryptedCardData = null;
                this.service = null;
                this.oauthTokenError('');
                this.paymentError('');

                // Only display error message if it's actually a string
                if (typeof errorMsg === 'string' && errorMsg.length > 0) {
                    this.paymentError(errorMsg);
                }

                try {
                    await this.getOAuthToken();
                } catch (error) {
                    this.paymentError($.mage.__("An error occurred while refreshing the payment form. Please try again."));
                } finally {
                    // Keep button disabled after reset - validation callback will enable it when form is valid
                    this.isPayButtonDisabled(true);
                    this.isResetting(false);
                }
            },

            /**
             * Click handler for the clear button.
             */
            clearFields: function() {
                // Prevent multiple clicks while already resetting
                if (this.isResetting()) {
                    return false;
                }
                this.resetHostedFields($.mage.__("Payment form has been cleared."));
                return false; // Prevent default action
            },



            /**
             * Initialize hosted fields using the OAuth token and issuers.
             *
             * @param {String} accessToken
             * @param {Array} issuers
             */
            async initHostedFields(accessToken, issuers) {
                try {
                    this.sdkClient = new BuckarooHostedFieldsSdk.HFClient(accessToken);
                    const locale = document.documentElement.lang;
                    const languageCode = locale.split('_')[0];
                    this.sdkClient.setLanguage(languageCode);
                    this.sdkClient.setSupportedServices(issuers);

                    this.hostedFieldsErrorGate = errorGate.createErrorGate({
                        errorElementIds: {
                            cardHolderName: 'cc-name-error',
                            cardNumber: 'cc-number-error',
                            expiryDate: 'cc-expiry-error',
                            cvc: 'cc-cvc-error'
                        },
                        messages: this.getValidationMessages()
                    });

                    // Start the session and update the pay button state based on validation.
                    await this.sdkClient.startSession((event) => {
                        this.sdkClient.handleValidation(event);
                        this.hostedFieldsErrorGate.handle(event);

                        this.isPayButtonDisabled(!this.sdkClient.formIsValid());
                        this.service = this.sdkClient.getService();

                        // Clear payment error when form becomes valid
                        if (this.sdkClient.formIsValid()) {
                            this.paymentError('');
                        }
                    });

                    // Styling for hosted fields.
                    const cardLogoStyling = {
                        height: "80%",
                        position: 'absolute',
                        border: '1px solid #d6d6d6',
                        borderRadius: "4px",
                        opacity: '1',
                        transition: 'all 0.3s ease',
                        right: '5px',
                        backgroundColor: 'inherit'
                    };

                    // Get configured styling or fallback to defaults
                    const configuredStyling = this.buckaroo.styling || {};

                    // Helper function to get non-empty value or default
                    const getStyleValue = (value, defaultValue) => {
                        return (value && value.trim() !== '') ? value : defaultValue;
                    };

                    const borderColor = getStyleValue(configuredStyling.borderColor, '');

                    const styling = {
                        fontSize: getStyleValue(configuredStyling.fontSize, "14px"),
                        fontStyle: "normal",
                        fontWeight: 400,
                        fontFamily: getStyleValue(configuredStyling.fontFamily, 'Open Sans, Helvetica Neue, Helvetica, Arial, sans-serif'),
                        textAlign: 'left',
                        textTransform: 'none',
                        background: getStyleValue(configuredStyling.backgroundColor, '#fefefe'),
                        color: getStyleValue(configuredStyling.textColor, '#333333'),
                        placeholderColor: getStyleValue(configuredStyling.placeholderColor, '#888888'),
                        borderRadius: getStyleValue(configuredStyling.borderRadius, '5px'),
                        padding: '8px 10px',
                        boxShadow: 'none',
                        transition: 'border-color 0.2s ease, box-shadow 0.2s ease',
                        cardLogoStyling: cardLogoStyling
                    };

                    if (borderColor) {
                        styling.border = '1px solid ' + borderColor;
                    }



                    // Get configured placeholders or fallback to defaults
                    const placeholders = this.buckaroo.placeholders || {};
                    const cardholderNamePlaceholder = placeholders.cardholderName || "John Doe";
                    const cardNumberPlaceholder = placeholders.cardNumber || "555x xxxx xxxx xxxx";
                    const cvcPlaceholder = placeholders.cvc || "1234";
                    const expiryDatePlaceholder = placeholders.expiryDate || "MM / YY";

                    // Mount hosted fields concurrently.
                    const mountCardHolderNamePromise = this.sdkClient.mountCardHolderName("#cc-name-wrapper", {
                        id: "ccname",
                        placeHolder: cardholderNamePlaceholder,
                        labelSelector: "#cc-name-label",
                        baseStyling: styling
                    }).then(field => {
                        field.focus();
                        return field;
                    });

                    const mountCardNumberPromise = this.sdkClient.mountCardNumber("#cc-number-wrapper", {
                        id: "cc",
                        placeHolder: cardNumberPlaceholder,
                        labelSelector: "#cc-number-label",
                        baseStyling: styling
                    });

                    const mountCvcPromise = this.sdkClient.mountCvc("#cc-cvc-wrapper", {
                        id: "cvc",
                        placeHolder: cvcPlaceholder,
                        labelSelector: "#cc-cvc-label",
                        baseStyling: styling
                    });

                    const mountExpiryPromise = this.sdkClient.mountExpiryDate("#cc-expiry-wrapper", {
                        id: "expiry",
                        placeHolder: expiryDatePlaceholder,
                        labelSelector: "#cc-expiry-label",
                        baseStyling: styling
                    });

                    await Promise.all([
                        mountCardHolderNamePromise,
                        mountCardNumberPromise,
                        mountCvcPromise,
                        mountExpiryPromise
                    ]);

                    this.initCvcTooltip();
                } catch (error) {
                    this.paymentError($.mage.__("An error occurred while initializing the payment form. Please try again."));
                }
            },

            /**
             * Validation texts for the hosted fields, run through Magento's translation
             * layer instead of using the SDK's built-in wording, so merchants can adjust
             * them per store view (i18n CSV, theme translations or inline translation).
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
                    },
                    cvc: {
                        empty: requiredMessage,
                        invalid: $.mage.__('Please enter a valid CVC code.')
                    }
                };
            },

            /**
             * Initialize CVC tooltip functionality
             */
            initCvcTooltip: function() {
                const tooltipButton = $('.buckaroo-cvc-tooltip-button');
                const tooltip = $('.buckaroo-cvc-tooltip');

                if (tooltipButton.length && tooltip.length) {
                    tooltipButton.on('mouseenter', function() {
                        tooltip.stop(true, true).fadeIn(200);
                    });

                    tooltipButton.on('mouseleave', function() {
                        tooltip.stop(true, true).fadeOut(150);
                    });

                    tooltipButton.on('click', function(e) {
                        e.preventDefault();
                        return false;
                    });
                }
            },

            /**
             * Knockout click handler for the pay button.
             *
             * @param {Object} data - The view model data.
             * @param {Event} event - The event object.
             */
            onPayClick: async function(data, event) {
                event.preventDefault();
                this.isPayButtonDisabled(true);

                if (this.hostedFieldsErrorGate) {
                    this.hostedFieldsErrorGate.showAll();
                }

                // Check if the token has expired before processing payment.
                if (Date.now() > this.tokenExpiresAt) {
                    await this.resetHostedFields($.mage.__("We are refreshing the payment form, because the session has expired."));
                    this.paymentError($.mage.__("Session expired, please try again."));
                    this.isPayButtonDisabled(false);
                    return;
                }

                try {
                    const paymentToken = await this.sdkClient.submitSession();
                    if (!paymentToken) {
                        throw new Error("Failed to get encrypted card data.");
                    }
                    this.encryptedCardData = paymentToken;
                    this.service = this.sdkClient.getService();
                    this.finalizePlaceOrder(event);
                } catch (error) {
                    // Reset hosted fields session when payment token generation fails
                    await this.resetHostedFields($.mage.__("Payment processing failed. Please try again."));
                    this.isPayButtonDisabled(false);
                }
            },

            /**
             * Finalize placing the order.
             *
             * @param {Event} event
             */
            finalizePlaceOrder: function (event) {
                if (event) {
                    event.preventDefault();
                }
                if (!this.encryptedCardData) {
                    this.paymentError($.mage.__("Payment token is missing. Please try again."));
                    return;
                }
                if (this.validate() && additionalValidators.validate()) {
                    this.isPlaceOrderActionAllowed(false);
                    const placeOrder = placeOrderAction(
                        this.getData(),
                        this.redirectAfterPlaceOrder,
                        this.messageContainer
                    );
                    $.when(placeOrder)
                        .fail(async (jqXHR) => {
                            this.isPlaceOrderActionAllowed(true);
                            await this.resetHostedFields();
                        })
                        .done(this.afterPlaceOrder.bind(this));
                    return true;
                }
                return false;
            },

            /**
             * After order placement, handle the redirect.
             */
            afterPlaceOrder: function () {
                var response = window.checkoutConfig.payment.buckaroo.responseData;

                checkoutCommon.redirectHandle(response);
            },

            /**
             * Retrieve the payment data.
             *
             * @returns {Object}
             */
            getData: function() {
                return {
                    "method": this.item.method,
                    "po_number": null,
                    "additional_data": {
                        "customer_encrypteddata": this.encryptedCardData,
                        "customer_creditcardcompany": this.service
                    }
                };
            },

            /**
             * Select this payment method.
             *
             * @returns {Boolean}
             */
            selectPaymentMethod: function () {
                selectPaymentMethodAction(this.getData());
                checkoutData.setSelectedPaymentMethod(this.item.method);
                return true;
            }
        });
    }
);
