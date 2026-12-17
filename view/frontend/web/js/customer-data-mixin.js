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
 * Removes optional sections the store does not provide from the browser's list of
 * sections still to reload (see model/optional-customer-sections).
 *
 * Earlier versions requested these sections after every Buckaroo order. A name stays in
 * that list until its section loads, so when the providing module is disabled the failing
 * request repeated on every page view. Only the optional sections are checked; other
 * pending reloads are left to Magento.
 *
 * sectionConfig.getSectionNames() lists the sections the server can return: Magento builds
 * it from the registered section sources (Magento\Customer\CustomerData\SectionPool).
 */
define([
    'jquery',
    'Magento_Customer/js/section-config',
    'mage/utils/wrapper',
    'Buckaroo_Magento2/js/model/optional-customer-sections',
    'jquery/jquery-storageapi'
], function ($, sectionConfig, wrapper, optionalSections) {
    'use strict';

    var INVALIDATION_NAMESPACE = 'mage-cache-storage-section-invalidation';

    /**
     * @param {Object} invalidationStorage
     * @param {Array} knownSectionNames
     */
    function removeUnavailableSections(invalidationStorage, knownSectionNames) {
        // Without the list of known sections there is nothing to compare against.
        if (!Array.isArray(knownSectionNames) || knownSectionNames.length === 0) {
            return;
        }

        invalidationStorage.keys().forEach(function (sectionName) {
            if (optionalSections.names.indexOf(sectionName) !== -1 &&
                knownSectionNames.indexOf(sectionName) === -1
            ) {
                invalidationStorage.remove(sectionName);
            }
        });
    }

    /**
     * @param {Object} customerData
     * @return {Object}
     */
    function mixin(customerData) {
        customerData.init = wrapper.wrap(customerData.init, function (originalInit) {
            try {
                removeUnavailableSections(
                    $.initNamespaceStorage(INVALIDATION_NAMESPACE).localStorage,
                    sectionConfig.getSectionNames()
                );
            } catch (e) {
                // Storage can be unavailable (private browsing); customer data must still load.
            }

            return originalInit();
        });

        return customerData;
    }

    mixin.removeUnavailableSections = removeUnavailableSections;

    return mixin;
});
