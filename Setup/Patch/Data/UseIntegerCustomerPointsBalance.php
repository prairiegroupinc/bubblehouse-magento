<?php

declare(strict_types=1);

namespace BubbleHouse\Integration\Setup\Patch\Data;

use Magento\Customer\Model\Customer;
use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class UseIntegerCustomerPointsBalance implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly CustomerSetupFactory $customerSetupFactory
    ) {
    }

    public function apply(): self
    {
        $customerSetup = $this->customerSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $attribute = $customerSetup->getAttribute(
            Customer::ENTITY,
            CreateCustomerRewardsAttributes::POINTS_BALANCE_ATTRIBUTE_CODE
        );
        if ($attribute['backend_type'] !== 'decimal') {
            return $this;
        }

        $connection = $this->moduleDataSetup->getConnection();
        $decimalTable = $this->moduleDataSetup->getTable('customer_entity_decimal');
        $select = $connection->select()
            ->from($decimalTable, [
                'attribute_id',
                'entity_id',
                'value' => new Expression('TRUNCATE(value, 0)'),
            ])
            ->where('attribute_id = ?', $attribute['attribute_id'])
            ->where('value IS NOT NULL');

        // Changing the EAV type alone would leave existing balances in the old table.
        $connection->query($connection->insertFromSelect(
            $select,
            $this->moduleDataSetup->getTable('customer_entity_int'),
            ['attribute_id', 'entity_id', 'value']
        ));
        $customerSetup->updateAttribute(Customer::ENTITY, $attribute['attribute_id'], 'backend_type', 'int');
        $connection->delete($decimalTable, ['attribute_id = ?' => $attribute['attribute_id']]);
        $customerSetup->getEavConfig()->clear();

        return $this;
    }

    public static function getDependencies(): array
    {
        return [CreateCustomerRewardsAttributes::class];
    }

    public function getAliases(): array
    {
        return [];
    }
}
