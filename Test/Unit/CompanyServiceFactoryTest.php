<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Test\Unit;

use KramKit\ShippingPaymentRestrictions\Model\CompanyServiceFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection;
use Magento\Framework\DataObject;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CompanyServiceFactoryTest extends TestCase
{
    #[DataProvider('companyAssignments')]
    public function testMembershipRequiresBothAccountAndCompanyId(array $row, ?array $expected): void
    {
        $collection = $this->createMock(Collection::class);
        $filters = [];
        $collection->expects(self::exactly(2))->method('addFilter')->willReturnCallback(
            static function ($field, $value) use ($collection, &$filters): Collection {
                $filters[$field] = $value;
                return $collection;
            }
        );
        $collection->expects(self::once())->method('getFirstItem')->willReturn(new DataObject($row));
        $objects = $this->createMock(ObjectManagerInterface::class);
        $objects->expects(self::once())->method('create')
            ->with('Magento\Company\Model\ResourceModel\Customer\Collection')->willReturn($collection);
        $factory = new CompanyServiceFactory(
            $objects,
            $this->createStub(Manager::class),
            $this->createStub(ScopeConfigInterface::class)
        );

        self::assertSame($expected, $factory->membership(42, 17));
        self::assertSame(['customer_id' => 42, 'company_id' => 17], $filters);
    }

    public static function companyAssignments(): array
    {
        return [
            'assigned' => [['customer_id' => '42', 'company_id' => '17', 'status' => '0'], ['status' => '0']],
            'different account' => [['customer_id' => '43', 'company_id' => '17', 'status' => '1'], null],
            'different company' => [['customer_id' => '42', 'company_id' => '18', 'status' => '1'], null],
            'missing' => [[], null],
        ];
    }
}
