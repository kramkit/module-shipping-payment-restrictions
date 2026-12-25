<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\RequestStateInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class RequestStateInterfaceTest extends TestCase
{
    public function testPublicContractKeepsItsDeclaredNameAndResetMethod(): void
    {
        $contract = new ReflectionClass(RequestStateInterface::class);
        self::assertTrue($contract->isInterface());
        self::assertSame(RequestStateInterface::class, $contract->getName());
        $method = $contract->getMethod('_resetState');
        self::assertTrue($method->isPublic());
        self::assertSame(0, $method->getNumberOfParameters());
        self::assertSame('void', (string)$method->getReturnType());
    }

    public function testCachedServicesKeepTheApplicableResetContract(): void
    {
        $hasNativeContract = interface_exists(ResetAfterRequestInterface::class);
        foreach (['Policy', 'CatalogAttributes', 'CustomerFacts', 'QuoteFacts', 'StockFacts', 'SourceForecast'] as $name) {
            $class = 'KramKit\\ShippingPaymentRestrictions\\Model\\' . $name;
            self::assertTrue(is_subclass_of($class, RequestStateInterface::class));
            self::assertSame($hasNativeContract, is_subclass_of($class, ResetAfterRequestInterface::class));
        }
    }
}
