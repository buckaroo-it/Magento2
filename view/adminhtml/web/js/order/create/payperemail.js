/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please send an email
 * to support@buckaroo.nl so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this module to newer
 * versions in the future. If you wish to customize this module for your
 * needs please contact support@buckaroo.nl for more information.
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   https://tldrlegal.com/license/mit-license
 */
/*browser:true*/
/*global define*/
define([], function () {
    'use strict';

    /**
     * The PayPerEmail fields are prefilled server-side; this module only fills fields that are still empty and
     * keeps the email in sync. Order fields used as a fallback, as [source id, target id] pairs.
     */
    var PREFILL_SOURCES = [
            ['email', 'buckaroo_magento2_payperemail_Email'],
            ['order-billing_address_firstname', 'buckaroo_magento2_payperemail_BillingFirstName'],
            ['order-billing_address_middlename', 'buckaroo_magento2_payperemail_BillingMiddleName'],
            ['order-billing_address_lastname', 'buckaroo_magento2_payperemail_BillingLastName']
        ],
        ORDER_EMAIL_ID = 'email',
        METHOD_EMAIL_ID = 'buckaroo_magento2_payperemail_Email',
        SYNC_FLAG = 'buckarooPpeEmailSync';

    /**
     * Copy the order values into PayPerEmail fields that are still empty.
     *
     * @returns {void}
     */
    function fillEmptyFields() {
        PREFILL_SOURCES.forEach(function (pair) {
            var source = document.getElementById(pair[0]),
                target = document.getElementById(pair[1]);

            if (target && target.value.length === 0 && source && source.value.length > 0) {
                target.value = source.value;
            }
        });
    }

    /**
     * Copy the order email into the PayPerEmail email when it changes. Changing the account email saves the quote
     * without reloading the payment block, so the server-side value would otherwise stay behind.
     *
     * @returns {void}
     */
    function bindEmailSync() {
        var orderEmail = document.getElementById(ORDER_EMAIL_ID);

        if (!orderEmail || orderEmail.dataset[SYNC_FLAG]) {
            return;
        }

        orderEmail.dataset[SYNC_FLAG] = '1';
        orderEmail.addEventListener('change', function () {
            // Looked up on change: the payment block may have been reloaded since this listener was bound.
            var methodEmail = document.getElementById(METHOD_EMAIL_ID);

            if (methodEmail) {
                methodEmail.value = orderEmail.value;
            }
        });
    }

    return function () {
        fillEmptyFields();
        bindEmailSync();
    };
});
