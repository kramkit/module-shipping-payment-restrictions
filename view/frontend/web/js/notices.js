define(['require', 'jquery', 'mage/cookies'], function (require, $) {
    'use strict';

    function location(address) {
        if (!address || !address.countryId) {
            return null;
        }

        return {
            country_id: address.countryId,
            region_id: address.regionId || '',
            region: address.region || '',
            region_code: address.regionCode || '',
            city: address.city || '',
            postcode: address.postcode || ''
        };
    }

    function render(element, messages) {
        var fragment;

        messages = messages.filter(function (message) {
            return typeof message === 'string';
        });
        if (element.children.length === messages.length && messages.every(function (message, index) {
            return element.children[index].textContent === message;
        })) {
            return;
        }

        fragment = document.createDocumentFragment();
        messages.forEach(function (message) {
            var wrapper = document.createElement('div'),
                text = document.createElement('div');

            wrapper.className = 'message notice';
            text.dir = 'auto';
            text.textContent = message;
            wrapper.appendChild(text);
            fragment.appendChild(wrapper);
        });

        element.textContent = '';
        element.appendChild(fragment);
    }

    return function (config, element) {
        if (!window.checkoutConfig) {
            return;
        }

        require([
            'Magento_Checkout/js/model/quote',
            'Magento_Checkout/js/model/shipping-service',
            'Magento_Checkout/js/model/payment/method-list',
            'Magento_Customer/js/customer-data'
        ], function (quote, shippingService, payments, customerData) {
            var totals = quote.getTotals(),
                rates = shippingService.getShippingRates(),
                cart = customerData.get('cart'),
                previous = '',
                pending,
                timer;

            function refresh(initial) {
                var shippingMethod = quote.shippingMethod(),
                    paymentMethod = quote.paymentMethod(),
                    currentTotals = totals() || {},
                    estimate = {
                        shipping: location(quote.shippingAddress()),
                        billing: location(quote.billingAddress()),
                        method: shippingMethod ? shippingMethod.carrier_code + '_' + shippingMethod.method_code : ''
                    },
                    signature = JSON.stringify([
                        estimate, (cart() || {}).data_id, currentTotals.base_grand_total, currentTotals.base_subtotal,
                        currentTotals.base_subtotal_with_discount, currentTotals.coupon_code, currentTotals.items_qty,
                        paymentMethod && paymentMethod.method,
                        rates().map(function (rate) {
                            return [rate.carrier_code, rate.method_code, rate.available];
                        }),
                        payments().map(function (payment) {
                            return payment.method;
                        })
                    ]);

                if (signature === previous) {
                    return;
                }
                previous = signature;
                if (initial && !estimate.shipping && !estimate.billing && !estimate.method) {
                    return;
                }

                clearTimeout(timer);
                if (pending) {
                    pending.abort();
                }

                timer = setTimeout(function () {
                    var formKey = $.mage.cookies.get('form_key') || window.FORM_KEY,
                        request;

                    if (!formKey || !element.isConnected) {
                        previous = '';
                        return;
                    }

                    request = $.ajax({
                        url: config.url,
                        type: 'POST',
                        data: $.extend({form_key: formKey, include_unavailable: config.unavailable ? '1' : '0'}, estimate),
                        dataType: 'json',
                        global: false,
                        timeout: 10000
                    });
                    pending = request;
                    request.done(function (response) {
                        if (pending === request && previous === signature && element.isConnected) {
                            if (response && Array.isArray(response.messages)) {
                                render(element, response.messages);
                            } else {
                                previous = '';
                            }
                        }
                    }).fail(function (xhr, status) {
                        if (pending === request && status !== 'abort' && previous === signature) {
                            previous = '';
                        }
                    }).always(function () {
                        if (pending === request) {
                            pending = null;
                        }
                    });
                }, 300);
            }

            [quote.shippingAddress, quote.billingAddress, quote.shippingMethod, quote.paymentMethod,
                totals, rates, payments, cart]
                .forEach(function (observable) {
                    observable.subscribe(function () {
                        refresh(false);
                    });
                });
            refresh(true);
        });
    };
});
