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
 * Adds the sections of optional modules to the sections refreshed after a Buckaroo order,
 * only when the store provides them (see model/optional-customer-sections).
 *
 * sectionConfig.getSectionNames() lists the sections the server can return: Magento builds
 * it from the registered section sources (Magento\Customer\CustomerData\SectionPool), so a
 * section of a disabled module is not in it.
 */
define([
    'mage/utils/wrapper',
    'Buckaroo_Magento2/js/model/optional-customer-sections'
], function (wrapper, optionalSections) {
    'use strict';

    /**
     * @param {Array} affectedSections
     * @param {String} url
     * @param {Array} knownSectionNames
     * @return {Array}
     */
    function addOptionalSections(affectedSections, url, knownSectionNames) {
        if (!Array.isArray(knownSectionNames)) {
            return affectedSections;
        }

        optionalSections.getSectionsForUrl(url).forEach(function (sectionName) {
            if (knownSectionNames.indexOf(sectionName) !== -1 && affectedSections.indexOf(sectionName) === -1) {
                affectedSections.push(sectionName);
            }
        });

        return affectedSections;
    }

    /**
     * @param {Object} sectionConfig
     * @return {Object}
     */
    function mixin(sectionConfig) {
        sectionConfig.getAffectedSections = wrapper.wrap(
            sectionConfig.getAffectedSections,
            function (originalGetAffectedSections, url) {
                return addOptionalSections(originalGetAffectedSections(url), url, sectionConfig.getSectionNames());
            }
        );

        return sectionConfig;
    }

    mixin.addOptionalSections = addOptionalSections;

    return mixin;
});
