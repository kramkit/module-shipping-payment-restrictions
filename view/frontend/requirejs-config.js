var config = {
    config: {
        mixins: {
            'Magento_Checkout/js/model/checkout-data-resolver': {
                'KramKit_ShippingPaymentRestrictions/js/rate-resolver': true
            },
            'Magento_Checkout/js/view/shipping': {
                'KramKit_ShippingPaymentRestrictions/js/shipping-view': true
            }
        }
    }
};
