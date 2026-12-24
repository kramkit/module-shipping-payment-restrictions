define([], function () {
    'use strict';

    return function (Shipping) {
        return Shipping.extend({
            selectShippingMethod: function (rate) {
                if (document.querySelector('.kramkit-rate-guard') &&
                    (!rate || rate.available === false || rate.error_message)) {
                    return false;
                }
                return this._super(rate);
            }
        });
    };
});
