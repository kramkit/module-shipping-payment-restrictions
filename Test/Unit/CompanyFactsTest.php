<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\CompanyServiceFactory;
use KramKit\ShippingPaymentRestrictions\Model\CustomerFacts;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\ResourceModel\Attribute\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;

class CompanyFactsTest extends TestCase
{
    private const FIELDS = [
        'company_id' => true,
        'company_status' => true,
        'company_user_status' => true,
        'company_admin' => true,
        'company_role_id' => true,
    ];

    public function testSelectedCompanyFactsStayWithTheirMembershipAndResetWithTheRequest(): void
    {
        $native = $this->createMock(CompanyServiceFactory::class);
        $native->method('isAvailable')->willReturn(true);
        $native->expects(self::exactly(4))->method('isEnabledForStore')->with(6)->willReturn(true);
        $native->method('selectedCompanyId')->willReturnOnConsecutiveCalls(17, 23, 23, 23);
        $native->expects(self::exactly(2))->method('membership')->with(42, 23)->willReturn(['status' => '0']);
        $native->expects(self::exactly(3))->method('company')->willReturnMap([
            [17, new DataObject(['id' => 17, 'status' => '1', 'super_user_id' => 42])],
            [23, new DataObject(['id' => 23, 'status' => '0', 'super_user_id' => 43])],
        ]);
        $native->expects(self::exactly(3))->method('roles')->willReturnMap([
            [42, 17, [new DataObject(['id' => 5, 'company_id' => 17])]],
            [42, 23, [
                new DataObject(['id' => 3, 'company_id' => 17]),
                new DataObject(['id' => 8, 'company_id' => 23]),
                new DataObject(['id' => 8, 'company_id' => 23]),
            ]],
        ]);
        $builder = $this->builder($native);
        $quote = $this->quote(4);

        self::assertSame([
            'company_id' => 17,
            'company_user_status' => 'active',
            'company_status' => 'approved',
            'company_admin' => 'yes',
            'company_role_id' => [5],
        ], $builder->build($quote, self::FIELDS));
        $selected = [
            'company_id' => 23,
            'company_user_status' => 'inactive',
            'company_status' => 'pending',
            'company_admin' => 'no',
            'company_role_id' => [8],
        ];
        self::assertSame($selected, $builder->build($quote, self::FIELDS));
        self::assertSame($selected, $builder->build($quote, self::FIELDS));
        $builder->_resetState();
        self::assertSame($selected, $builder->build($quote, self::FIELDS));
    }

    public function testUnassignedCompanyCannotSupplyCompanyFacts(): void
    {
        $native = $this->createMock(CompanyServiceFactory::class);
        $native->method('isAvailable')->willReturn(true);
        $native->method('isEnabledForStore')->willReturn(true);
        $native->method('selectedCompanyId')->willReturn(27);
        $native->expects(self::once())->method('membership')->with(42, 27)->willReturn(null);
        $native->expects(self::never())->method('company');
        $native->expects(self::never())->method('roles');

        self::assertSame(['company_id' => null], $this->builder($native)->build($this->quote(), self::FIELDS));
    }

    public function testCompanyLookupsAreSkippedForGuestAndMismatchedCustomer(): void
    {
        $native = $this->createMock(CompanyServiceFactory::class);
        $native->expects(self::never())->method('isAvailable');
        $native->expects(self::never())->method('selectedCompanyId');
        $quote = $this->quote(0);
        $quote->setCustomerIsGuest(true);
        self::assertSame([], $this->builder($native)->build($quote, self::FIELDS));
        $quote->setCustomerIsGuest(false);
        $quote->setCustomerId(91);
        self::assertSame([], $this->builder($native)->build($quote, self::FIELDS));
    }

    public function testAdminQuoteReadsTheAssignedCustomerDefaultCompany(): void
    {
        $native = $this->createMock(CompanyServiceFactory::class);
        $native->method('isAvailable')->willReturn(true);
        $native->method('isEnabledForStore')->willReturn(true);
        $native->expects(self::never())->method('selectedCompanyId');
        $native->expects(self::never())->method('membership');
        $native->expects(self::once())->method('company')->with(17)
            ->willReturn(new DataObject(['id' => 17, 'status' => '3', 'super_user_id' => 42]));
        $native->expects(self::once())->method('roles')->with(42, 17)->willReturn([]);

        $builder = $this->builder($native, UserContextInterface::USER_TYPE_ADMIN);
        self::assertSame([
            'company_id' => 17,
            'company_user_status' => 'active',
            'company_status' => 'blocked',
            'company_admin' => 'yes',
            'company_role_id' => [],
        ], $builder->build($this->quote(), self::FIELDS, [], true));
    }

    public function testDisabledStoreAndAbsentNativeModuleRetainOnlyTheApplicableCompanyId(): void
    {
        $native = $this->createMock(CompanyServiceFactory::class);
        $native->method('isAvailable')->willReturnOnConsecutiveCalls(false, true);
        $native->expects(self::once())->method('isEnabledForStore')->with(6)->willReturn(false);
        $native->expects(self::never())->method('selectedCompanyId');
        $native->expects(self::never())->method('company');
        $native->expects(self::never())->method('roles');
        $quote = $this->quote(2);
        $builder = $this->builder($native);

        self::assertSame(['company_id' => 17], $builder->build($quote, self::FIELDS));
        self::assertSame(['company_id' => null], $builder->build($quote, self::FIELDS));
    }

    private function builder(
        CompanyServiceFactory $native,
        int $type = UserContextInterface::USER_TYPE_CUSTOMER
    ): CustomerFacts {
        $user = $this->createStub(UserContextInterface::class);
        $user->method('getUserId')->willReturn(42);
        $user->method('getUserType')->willReturn($type);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getExtensionAttributes')->willReturn(new class {
            public function getCompanyAttributes(): DataObject
            {
                return new class (['company_id' => 17, 'status' => 1]) extends DataObject {
                    public function getCompanyId(): int
                    {
                        return $this->getData('company_id');
                    }

                    public function getStatus(): int
                    {
                        return $this->getData('status');
                    }
                };
            }
        });
        $customers = $this->createStub(CustomerRepositoryInterface::class);
        $customers->method('getById')->willReturn($customer);

        return new CustomerFacts(
            $this->createStub(CollectionFactory::class),
            $customers,
            $user,
            $this->createStub(ResourceConnection::class),
            $this->createStub(DateTime::class),
            $native
        );
    }

    private function quote(int $storeCalls = 1): Quote
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(6);
        $store->method('getWebsiteId')->willReturn(7);
        $quote = $this->createPartialMock(Quote::class, ['getStore']);
        $quote->expects(self::exactly($storeCalls))->method('getStore')->willReturn($store);
        $quote->setCustomerId(42)->setCustomerIsGuest(false);
        return $quote;
    }
}
