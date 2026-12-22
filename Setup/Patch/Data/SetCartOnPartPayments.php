<?php
/**
 * Buckaroo Magento 2 payment module (https://www.buckaroo.eu/)
 *
 * Copyright (c) Buckaroo B.V.
 * See LICENSE for license details.
 *
 * Support: support@buckaroo.nl
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   MIT
 */
declare(strict_types=1);

namespace Buckaroo\Magento2\Setup\Patch\Data;

use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Psr\Log\LoggerInterface;

/**
 * Store the cart on the giftcard and voucher part-payments that were made before the column existed.
 *
 * The cart is that of the order with the number, or else the only active cart that has the number reserved.
 * A row for which neither is found keeps no cart; the numbers of successful ones are logged.
 */
class SetCartOnPartPayments implements DataPatchInterface
{
    private const BATCH_SIZE = 500;

    /**
     * @var ModuleDataSetupInterface
     */
    private ModuleDataSetupInterface $moduleDataSetup;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param LoggerInterface          $logger
     */
    public function __construct(ModuleDataSetupInterface $moduleDataSetup, LoggerInterface $logger)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->logger = $logger;
    }

    /**
     * @inheritdoc
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('buckaroo_magento2_group_transaction');

        // Rows are updated by their primary key: the column with the order number has no index
        $lastId = 0;
        do {
            $rows = $connection->fetchPairs(
                $connection->select()
                    ->from($table, ['entity_id', 'order_id'])
                    ->where('quote_id IS NULL')
                    ->where('entity_id > ?', $lastId)
                    ->order('entity_id ASC')
                    ->limit(self::BATCH_SIZE)
            );
            if ($rows === []) {
                break;
            }
            $lastId = (int)array_key_last($rows);

            foreach ($this->groupByCart($rows) as $quoteId => $entityIds) {
                $connection->update($table, ['quote_id' => $quoteId], ['entity_id IN (?)' => $entityIds]);
            }
        } while (count($rows) === self::BATCH_SIZE);

        if ($lastId > 0) {
            $this->logNumbersWithoutCart($table);
        }

        return $this;
    }

    /**
     * Log the numbers of successful part-payments for which no cart was found
     *
     * @param string $table
     *
     * @return void
     */
    private function logNumbersWithoutCart(string $table): void
    {
        $connection = $this->moduleDataSetup->getConnection();
        $orderIds = $connection->fetchCol(
            $connection->select()
                ->from($table, ['order_id'])
                ->where('quote_id IS NULL')
                ->where('status = ?', '190')
        );

        if ($orderIds !== []) {
            $this->logger->warning(sprintf(
                '[BUCKAROO] SetCartOnPartPayments: no cart found for the part-payments under %s.',
                implode(', ', array_unique($orderIds))
            ));
        }
    }

    /**
     * The rows per cart, without the rows for which no cart is found
     *
     * @param string[] $rows Order number per row
     *
     * @return array<int, int[]>
     */
    private function groupByCart(array $rows): array
    {
        $orderIds = array_values(array_unique(array_map('strval', $rows)));
        $quoteIds = $this->getCartsOfOrders($orderIds);
        $withoutOrder = array_values(array_diff($orderIds, $this->getOrderNumbers($orderIds)));
        if ($withoutOrder !== []) {
            $quoteIds += $this->getActiveCarts($withoutOrder);
        }

        $rowsByCart = [];
        foreach ($rows as $entityId => $orderId) {
            if (isset($quoteIds[$orderId])) {
                $rowsByCart[(int)$quoteIds[$orderId]][] = (int)$entityId;
            }
        }

        return $rowsByCart;
    }

    /**
     * The numbers that belong to an order
     *
     * @param string[] $orderIds
     *
     * @return string[]
     */
    private function getOrderNumbers(array $orderIds): array
    {
        $connection = $this->moduleDataSetup->getConnection();

        return $connection->fetchCol(
            $connection->select()
                ->from($this->moduleDataSetup->getTable('sales_order'), ['increment_id'])
                ->where('increment_id IN (?)', $orderIds)
        );
    }

    /**
     * The cart per order number, for numbers that one order has
     *
     * @param string[] $orderIds
     *
     * @return array<int|string, string>
     */
    private function getCartsOfOrders(array $orderIds): array
    {
        $select = $this->moduleDataSetup->getConnection()->select()
            ->from($this->moduleDataSetup->getTable('sales_order'), ['increment_id', 'quote_id' => 'MIN(quote_id)'])
            ->where('increment_id IN (?)', $orderIds)
            ->where('quote_id IS NOT NULL')
            ->group('increment_id');

        return $this->fetchSingleMatches($select);
    }

    /**
     * The cart per reserved order number, for numbers that one active cart has
     *
     * @param string[] $orderIds
     *
     * @return array<int|string, string>
     */
    private function getActiveCarts(array $orderIds): array
    {
        $select = $this->moduleDataSetup->getConnection()->select()
            ->from($this->moduleDataSetup->getTable('quote'), ['reserved_order_id', 'quote_id' => 'MIN(entity_id)'])
            ->where('reserved_order_id IN (?)', $orderIds)
            ->where('is_active = ?', 1)
            ->group('reserved_order_id');

        return $this->fetchSingleMatches($select);
    }

    /**
     * Fetch the pairs of a grouped select, without the numbers that more than one row has
     *
     * @param Select $select
     *
     * @return array<int|string, string>
     */
    private function fetchSingleMatches(Select $select): array
    {
        $select->having('COUNT(*) = ?', 1);

        return $this->moduleDataSetup->getConnection()->fetchPairs($select);
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
