<?php

declare(strict_types=1);

namespace BubbleHouse\Integration\Test\Unit\Setup\Patch\Data;

use BubbleHouse\Integration\Setup\Patch\Data\CreateCustomerRewardsAttributes;
use BubbleHouse\Integration\Setup\Patch\Data\UseIntegerCustomerPointsBalance;
use Magento\Customer\Model\Customer;
use Magento\Customer\Setup\CustomerSetup;
use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Eav\Model\Config;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UseIntegerCustomerPointsBalanceTest extends TestCase
{
    private const ATTRIBUTE_ID = 123;
    private const DECIMAL_TABLE = 'prefix_customer_entity_decimal';
    private const INT_TABLE = 'prefix_customer_entity_int';
    private const INSERT_SQL = 'INSERT INTO migrated_balances SELECT existing_balances';

    private ModuleDataSetupInterface|MockObject $moduleDataSetup;
    private CustomerSetup|MockObject $customerSetup;
    private AdapterInterface|MockObject $connection;
    private Config|MockObject $eavConfig;
    private UseIntegerCustomerPointsBalance $patch;

    protected function setUp(): void
    {
        $this->moduleDataSetup = $this->createMock(ModuleDataSetupInterface::class);
        $this->customerSetup = $this->createMock(CustomerSetup::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->eavConfig = $this->createMock(Config::class);
        $factory = $this->createMock(CustomerSetupFactory::class);
        $factory->expects(self::once())
            ->method('create')
            ->with(['setup' => $this->moduleDataSetup])
            ->willReturn($this->customerSetup);

        $this->patch = new UseIntegerCustomerPointsBalance($this->moduleDataSetup, $factory);
    }

    public function testApplyCopiesBalancesBeforeSwitchingTypeAndRemovingDecimalRows(): void
    {
        $this->expectAttribute('decimal');
        $this->expectMigrationSelect();
        $operations = [];

        $this->connection->expects(self::once())
            ->method('query')
            ->with(self::INSERT_SQL)
            ->willReturnCallback(static function () use (&$operations): void {
                $operations[] = 'copy balances';
            });
        $this->customerSetup->expects(self::once())
            ->method('updateAttribute')
            ->with(Customer::ENTITY, self::ATTRIBUTE_ID, 'backend_type', 'int')
            ->willReturnCallback(function () use (&$operations): CustomerSetup {
                $operations[] = 'switch backend type';
                return $this->customerSetup;
            });
        $this->connection->expects(self::once())
            ->method('delete')
            ->with(self::DECIMAL_TABLE, ['attribute_id = ?' => self::ATTRIBUTE_ID])
            ->willReturnCallback(static function () use (&$operations): int {
                $operations[] = 'delete decimal balances';
                return 2;
            });
        $this->customerSetup->expects(self::once())
            ->method('getEavConfig')
            ->willReturn($this->eavConfig);
        $this->eavConfig->expects(self::once())
            ->method('clear')
            ->willReturnCallback(function () use (&$operations): Config {
                $operations[] = 'clear EAV cache';
                return $this->eavConfig;
            });

        self::assertSame($this->patch, $this->patch->apply());
        self::assertSame([
            'copy balances',
            'switch backend type',
            'delete decimal balances',
            'clear EAV cache',
        ], $operations);
    }

    public function testApplySkipsAnAttributeAlreadyStoredAsAnInteger(): void
    {
        $this->expectAttribute('int');
        $this->moduleDataSetup->expects(self::never())->method('getConnection');
        $this->moduleDataSetup->expects(self::never())->method('getTable');
        $this->customerSetup->expects(self::never())->method('updateAttribute');
        $this->customerSetup->expects(self::never())->method('getEavConfig');

        self::assertSame($this->patch, $this->patch->apply());
    }

    public function testApplyDoesNotSwitchTypeOrDeleteBalancesWhenCopyFails(): void
    {
        $this->expectAttribute('decimal');
        $this->expectMigrationSelect();
        $failure = new RuntimeException('Unable to copy balances');
        $this->connection->expects(self::once())
            ->method('query')
            ->with(self::INSERT_SQL)
            ->willThrowException($failure);
        $this->customerSetup->expects(self::never())->method('updateAttribute');
        $this->connection->expects(self::never())->method('delete');
        $this->customerSetup->expects(self::never())->method('getEavConfig');

        $this->expectExceptionObject($failure);
        $this->patch->apply();
    }

    private function expectAttribute(string $backendType): void
    {
        $this->customerSetup->expects(self::once())
            ->method('getAttribute')
            ->with(Customer::ENTITY, CreateCustomerRewardsAttributes::POINTS_BALANCE_ATTRIBUTE_CODE)
            ->willReturn(['attribute_id' => self::ATTRIBUTE_ID, 'backend_type' => $backendType]);
    }

    private function expectMigrationSelect(): void
    {
        $this->moduleDataSetup->expects(self::once())
            ->method('getConnection')
            ->willReturn($this->connection);
        $this->moduleDataSetup->expects(self::exactly(2))
            ->method('getTable')
            ->willReturnMap([
                ['customer_entity_decimal', self::DECIMAL_TABLE],
                ['customer_entity_int', self::INT_TABLE],
            ]);

        $select = $this->createMock(Select::class);
        $this->connection->expects(self::once())->method('select')->willReturn($select);
        $select->expects(self::once())
            ->method('from')
            ->with(self::DECIMAL_TABLE, self::callback(static function (array $columns): bool {
                self::assertSame([0, 1, 'value'], array_keys($columns));
                self::assertSame('attribute_id', $columns[0]);
                self::assertSame('entity_id', $columns[1]);
                self::assertInstanceOf(Expression::class, $columns['value']);
                self::assertSame('TRUNCATE(value, 0)', (string) $columns['value']);
                return true;
            }))
            ->willReturnSelf();
        $conditions = [
            ['attribute_id = ?', self::ATTRIBUTE_ID],
            ['value IS NOT NULL', null],
        ];
        $select->expects(self::exactly(2))
            ->method('where')
            ->willReturnCallback(static function ($condition, $value = null) use ($select, &$conditions): Select {
                self::assertSame(array_shift($conditions), [$condition, $value]);
                return $select;
            });
        $this->connection->expects(self::once())
            ->method('insertFromSelect')
            ->with($select, self::INT_TABLE, ['attribute_id', 'entity_id', 'value'])
            ->willReturn(self::INSERT_SQL);
    }
}
