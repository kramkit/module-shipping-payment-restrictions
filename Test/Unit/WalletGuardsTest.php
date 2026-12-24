<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\Policy;
use KramKit\ShippingPaymentRestrictions\Plugin\ExpressCartShortcuts;
use KramKit\ShippingPaymentRestrictions\Plugin\ExpressStart;
use KramKit\ShippingPaymentRestrictions\Plugin\HostedCheckout;
use KramKit\ShippingPaymentRestrictions\Plugin\PaymentServicesLegacyOrder;
use KramKit\ShippingPaymentRestrictions\Plugin\PaymentServicesStart;
use Magento\Checkout\Block\QuoteShortcutButtons;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Paypal\Block\Bml\Shortcut as CreditShortcut;
use Magento\Paypal\Block\Express\Shortcut;
use Magento\Paypal\Model\Express\Checkout;
use Magento\Paypal\Model\PayflowExpress\Checkout as Payflow;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

class WalletGuardsTest extends TestCase
{
    public function testAdobeSmartButtonsUseTheRequestedWalletAndTheRecoveredQuote(): void
    {
        $quote = $this->createStub(Quote::class);
        $address = (new ReflectionClass(Address::class))->newInstanceWithoutConstructor();
        $quote->method('getShippingAddress')->willReturn($address);
        $policy = $this->createMock(Policy::class);
        $policy->expects(self::once())->method('assertAvailable')
            ->with($quote, 'payment', 'payment_services_paypal_apple_pay')
            ->willReturnCallback(static function () use ($address): void {
                self::assertSame('H2K 2P2', $address->getData('postcode'));
                throw new LocalizedException(new Phrase('Apple Pay unavailable.'));
            });
        $start = new PaymentServicesStart($policy);
        $helper = new stdClass();
        $address->setData('postcode', '75001');

        $create = static function (string $source, string $mode) use ($start, $helper, $quote, $address): void {
            self::assertSame('applepay', $source);
            self::assertSame('test-mode', $mode);
            $address->setData('postcode', 'H2K 2P2');
            $start->beforeReserveAndGetOrderIncrementId($helper, $quote);
            self::fail('An unavailable wallet reached the provider call.');
        };
        try {
            $start->aroundCreatePayPalOrder(new stdClass(), $create, 'applepay', 'test-mode');
            self::fail('Expected a payment restriction.');
        } catch (LocalizedException $failure) {
            self::assertSame('Apple Pay unavailable.', $failure->getMessage());
        }

        $start->beforeReserveAndGetOrderIncrementId($helper, $quote);
    }

    public function testAdobePaymentOrderServiceAlsoChecksAConflictingWalletSource(): void
    {
        $quote = $this->createStub(Quote::class);
        $codes = [];
        $policy = $this->createMock(Policy::class);
        $policy->expects(self::exactly(2))->method('assertAvailable')
            ->with($quote, 'payment', self::isString())
            ->willReturnCallback(static function (Quote $quote, string $type, string $code) use (&$codes): void {
                $codes[] = $code;
            });
        $start = new PaymentServicesStart($policy);
        $service = new stdClass();
        $method = 'payment_services_paypal_smart_buttons';
        $arguments = [$method, 'googlepay', 361, 'CHECKOUT', false, null];

        $create = static function (...$actual) use ($start, $quote, $arguments): string {
            self::assertSame($arguments, $actual);
            $start->beforeReserveAndGetOrderIncrementId(new stdClass(), $quote);
            return 'allowed';
        };

        self::assertSame('allowed', $start->aroundCreate($service, $create, ...$arguments));
        self::assertSame([$method, 'payment_services_paypal_google_pay'], $codes);
    }

    public function testAdobeLegacyOrderDoesNotCallTheControllerForARestrictedPayment(): void
    {
        $blocked = new LocalizedException(new Phrase('Choose a different payment method.'));
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(91);
        $quote->method('hasItems')->willReturn(true);
        $session = $this->createStub(Session::class);
        $session->method('getQuoteId')->willReturn(91);
        $session->method('getQuote')->willReturn($quote);
        $request = $this->createMock(Http::class);
        $request->expects(self::exactly(2))->method('getPost')->with('payment_source')
            ->willReturnOnConsecutiveCalls('ideal', 'vault');
        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setHttpResponseCode')->with(500)->willReturnSelf();
        $result->expects(self::once())->method('setData')
            ->with(['response' => ['error' => $blocked->getMessage()]])->willReturnSelf();
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_JSON)->willReturn($result);
        $policy = $this->createMock(Policy::class);
        $policy->expects(self::exactly(2))->method('assertAvailable')
            ->with($quote, 'payment', self::isString())
            ->willReturnCallback(static function (Quote $quote, string $type, string $code) use ($blocked): void {
                if ($code === 'payment_services_paypal_apm') {
                    throw $blocked;
                }
                self::assertSame('payment_services_paypal_vault', $code);
            });
        $plugin = new PaymentServicesLegacyOrder($session, $request, $results, $policy);

        self::assertSame($result, $plugin->aroundExecute(new stdClass(), static function (): never {
            self::fail('The controller must not start a restricted payment.');
        }));
        $native = $this->createStub(Json::class);
        self::assertSame($native, $plugin->aroundExecute(new stdClass(), static fn() => $native));
    }

    #[DataProvider('nativeCreditMethods')]
    public function testNativePayPalCreditIsCheckedAtReservation(string $class, string $base, string $credit): void
    {
        if (!class_exists($class)) {
            self::markTestSkipped('Native PayPal is optional.');
        }

        $quote = $this->createStub(Quote::class);
        $policy = $this->createMock(Policy::class);
        $seen = [];
        $policy->expects(self::exactly(3))->method('assertAvailable')
            ->with($quote, 'payment', self::isString())
            ->willReturnCallback(static function ($quote, $type, string $code) use (&$seen, $credit): void {
                $seen[] = $code;
                if ($code === $credit) {
                    throw new LocalizedException(new Phrase('PayPal Credit unavailable.'));
                }
            });
        $checkout = $this->createStub($class);
        $start = new ExpressStart($policy);
        $start->beforeSetIsBml($checkout, true);
        $reserve = static function () use ($start, $quote): string {
            $start->beforeReserveOrderId($quote);
            return 'provider call';
        };

        try {
            $start->aroundStart($checkout, $reserve);
            self::fail('The provider call must not run for restricted PayPal Credit.');
        } catch (LocalizedException $failure) {
            self::assertSame('PayPal Credit unavailable.', $failure->getMessage());
        }
        $start->beforeReserveOrderId($quote);
        $start->beforeSetIsBml($checkout, false);
        self::assertSame('provider call', $start->aroundStart($checkout, $reserve));
        self::assertSame([$base, $credit, $base], $seen);
    }

    public static function nativeCreditMethods(): array
    {
        return [
            'PayPal' => [Checkout::class, 'paypal_express', 'paypal_express_bml'],
            'Payflow' => [Payflow::class, 'payflow_express', 'payflow_express_bml'],
        ];
    }

    public function testCartCanHidePayPalCreditWithoutHidingOrdinaryPayPal(): void
    {
        if (!class_exists(CreditShortcut::class)) {
            self::markTestSkipped('Native PayPal is optional.');
        }
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(91);
        $session = $this->createStub(Session::class);
        $session->method('getQuoteId')->willReturn(91);
        $session->method('getQuote')->willReturn($quote);
        $request = $this->createStub(Http::class);
        $request->method('getFullActionName')->willReturn('checkout_cart_index');
        $policy = $this->createMock(Policy::class);
        $policy->expects(self::exactly(2))->method('blocked')->with($quote, 'payment', self::isArray())
            ->willReturnCallback(static fn(Quote $quote, string $type, array $codes) =>
                in_array('paypal_express_bml', $codes, true) ? ['paypal_express_bml' => []] : []);
        $plugin = new ExpressCartShortcuts($request, $session, $policy);

        $credit = $this->createStub(CreditShortcut::class);
        $credit->method('getAlias')->willReturn('product.info.addtocart.paypalbml');
        $regular = $this->createStub(Shortcut::class);
        $regular->method('getAlias')->willReturn('product.info.addtocart.paypal');
        $container = $this->createStub(QuoteShortcutButtons::class);
        $registered = [];
        $register = static function ($block) use (&$registered): void {
            $registered[] = $block;
        };

        $plugin->aroundAddShortcut($container, $register, $credit);
        $plugin->aroundAddShortcut($container, $register, $regular);
        self::assertSame([$regular], $registered);
    }

    public function testStripeHostedPreparationChecksTheExplicitCodeBeforeHandoff(): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('isVirtual')->willReturn(true);
        $quote->expects(self::never())->method('getPayment');
        $quote->expects(self::never())->method('getShippingAddress');
        $policy = $this->createMock(Policy::class);
        $policy->expects(self::once())->method('assertAvailable')
            ->with($quote, 'payment', 'stripe_payments_checkout')
            ->willThrowException(new LocalizedException(new Phrase('Stripe Checkout unavailable.')));
        $this->expectExceptionMessage('Stripe Checkout unavailable.');

        (new HostedCheckout($policy))->beforePrepare(new stdClass(), $quote, 'stripe_payments_checkout');
    }
}
