'use strict';

/**
 * Loads an AMD module and returns its factory, so tests can pass their own dependencies.
 *
 * @param {String} path module path relative to this directory
 * @return {Function}
 */
module.exports = function loadFactory(path) {
    let factory;

    global.define = (deps, fn) => {
        factory = fn;
    };
    jest.isolateModules(() => require(path));
    delete global.define;

    return factory;
};
