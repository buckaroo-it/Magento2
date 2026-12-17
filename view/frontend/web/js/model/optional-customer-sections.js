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
 * Customer data sections that belong to optional Magento modules and must be refreshed
 * after a Buckaroo order, but only when the store provides them.
 *
 * They are not listed in etc/frontend/sections.xml: that file cannot depend on another
 * module, and requesting a section of a disabled module makes the whole section reload
 * fail with a 400.
 */
define([], function () {
    'use strict';

    var ORDER_ROUTES = [
        {
            url: /\/rest\/[^/]+\/v1\/buckaroo\/payment-information\/?(\?.*)?$/i,
            sections: ['instant-purchase']
        }
    ];

    return {
        names: ['instant-purchase'],

        /**
         * @param {String} url
         * @return {Array}
         */
        getSectionsForUrl: function (url) {
            var i;

            if (typeof url !== 'string') {
                return [];
            }

            for (i = 0; i < ORDER_ROUTES.length; i++) {
                if (ORDER_ROUTES[i].url.test(url)) {
                    return ORDER_ROUTES[i].sections.slice();
                }
            }

            return [];
        }
    };
});
