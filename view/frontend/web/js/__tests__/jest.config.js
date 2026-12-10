/** @type {import('jest').Config} */
module.exports = {
    testEnvironment: 'node',
    rootDir: '../',
    testMatch: ['<rootDir>/__tests__/*.test.js'],
    resetModules: true,
    clearMocks: true,
};
