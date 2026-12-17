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
define([
    'jquery',
    'mage/translate',
    'jquery/validate'
], function ($, $t) {
    'use strict';

    var ruleName = 'buckaroo-required-if-hosted-fields-active',
        credentialPattern = /hosted_fields_client_(id|secret)$/,
        // Test, Live (Credit and Debit Cards) or Yes (Bancontact)
        enabledModes = ['1', '2'],
        inheritedModeKey = 'buckarooInheritedMode',
        // The select that turns Hosted Fields on, in the same group as the credentials
        toggles = [
            {idSuffix: 'buckaroo_magento2_creditcards_active', field: 'active'},
            {idSuffix: 'buckaroo_magento2_mrcash_buckaroo_magento2_default_hosted_fields', field: 'hosted_fields'}
        ];

    /**
     * Find the select that turns Hosted Fields on for a credential input
     *
     * @param {HTMLElement} element
     * @returns {jQuery}
     */
    function getActiveSelect(element) {
        var prefix = element.id.replace(credentialPattern, ''),
            i,
            select;

        for (i = 0; i < toggles.length; i++) {
            select = document.getElementById(prefix + toggles[i].field);

            if (select) {
                return $(select);
            }
        }

        return $(null);
    }

    /**
     * Get the mode this scope runs with: the selected value, or the value inherited from the parent scope
     * while "Use Default" / "Use Website" is checked. The inherited value is only known when the page was
     * loaded with the mode inherited; the server-side check covers the other cases.
     *
     * @param {jQuery} $active
     * @returns {string|null}
     */
    function getMode($active) {
        var inheritedMode;

        if (!$active.prop('disabled')) {
            return String($active.val());
        }

        inheritedMode = $active.data(inheritedModeKey);

        return inheritedMode === undefined ? null : String(inheritedMode);
    }

    /**
     * Whether the mode for this scope turns Hosted Fields on (Test, Live or Yes), either selected or inherited
     *
     * @param {jQuery} $active
     * @returns {boolean}
     */
    function isEnabled($active) {
        return $active.length > 0 && enabledModes.indexOf(getMode($active)) !== -1;
    }

    $.validator.addMethod(
        ruleName,
        function (value, element) {
            // Inherited credentials ("Use Default" / "Use Website") are disabled and count as filled.
            if (element.disabled || !isEnabled(getActiveSelect(element))) {
                return true;
            }

            return $.trim(value) !== '';
        },
        $t('This is a required field.')
    );

    /**
     * Show the required marker on the credential rows while Hosted Fields are on
     *
     * @param {jQuery} $active
     * @param {string} field Name of the select's setting
     */
    function toggleRequired($active, field) {
        var prefix = $active.attr('id').slice(0, -field.length),
            required = isEnabled($active);

        $.each(['hosted_fields_client_id', 'hosted_fields_client_secret'], function (index, field) {
            $('#row_' + prefix + field).toggleClass('buckaroo-required', required);
        });
    }

    return function () {
        toggles.forEach(function (toggle) {
            $('select[id$="' + toggle.idSuffix + '"]').each(function () {
                var $select = $(this),
                    $inherit = $('#' + this.id + '_inherit');

                if ($select.prop('disabled')) {
                    $select.data(inheritedModeKey, String($select.val()));
                }

                toggleRequired($select, toggle.field);
                $select.on('change', function () {
                    toggleRequired($select, toggle.field);
                });
                $inherit.on('change', function () {
                    toggleRequired($select, toggle.field);
                });
            });
        });
    };
});
