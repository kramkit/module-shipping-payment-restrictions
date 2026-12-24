<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Model;

/** The order-creation sources used by Adobe Payment Services. */
class PaymentServicesMethod
{
    public const SMART_BUTTONS = 'payment_services_paypal_smart_buttons';
    public const APPLE_PAY = 'payment_services_paypal_apple_pay';
    public const GOOGLE_PAY = 'payment_services_paypal_google_pay';

    public static function forSource(string $source): ?string
    {
        return match ($source) {
            'paypal', 'paylater', 'venmo' => self::SMART_BUTTONS,
            'applepay' => self::APPLE_PAY,
            'googlepay' => self::GOOGLE_PAY,
            'cc' => 'payment_services_paypal_hosted_fields',
            'vault' => 'payment_services_paypal_vault',
            'fastlane' => 'payment_services_paypal_fastlane',
            'apm', 'bancontact', 'blik', 'eps', 'ideal', 'mybank', 'p24' => 'payment_services_paypal_apm',
            default => null,
        };
    }

    public static function forSmartButtonsSource(string $source): string
    {
        return match ($source) {
            'applepay' => self::APPLE_PAY,
            'googlepay' => self::GOOGLE_PAY,
            default => self::SMART_BUTTONS,
        };
    }
}
