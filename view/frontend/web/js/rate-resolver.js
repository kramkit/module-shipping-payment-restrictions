define(['mage/utils/wrapper'], function (wrapper) {
    'use strict';

    return function (resolver) {
        resolver.resolveShippingRates = wrapper.wrap(resolver.resolveShippingRates, function (resolve, rates) {
            if (!document.querySelector('.kramkit-rate-guard')) {
                return resolve(rates);
            }
            // Keep the original rows for rendering. Only eligible rates can restore a saved selection.
            return resolve(rates.filter(function (rate) {
                return rate.available !== false && !rate.error_message;
            }));
        });
        return resolver;
    };
});
