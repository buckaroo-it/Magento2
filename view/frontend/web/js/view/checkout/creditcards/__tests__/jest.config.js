/** @type {import('jest').Config} */
module.exports = {
    testEnvironment: 'node',
    rootDir: '../',
    testMatch: ['**/__tests__/**/*.test.js'],
    resetModules: true,
    clearMocks: true,
};
