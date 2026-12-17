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
/** @type {import('jest').Config} */
module.exports = {
    testEnvironment: 'node',
    rootDir: '../',
    testMatch: ['**/__tests__/**/*.test.js'],
    resetModules: true,
    clearMocks: true,
};
