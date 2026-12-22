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

namespace Buckaroo\Magento2\Test\Unit\Setup\Patch\Data;

use Buckaroo\Magento2\Setup\Patch\Data\SetCartOnPartPayments;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SetCartOnPartPaymentsTest extends TestCase
{
    /** @var array[] The table and conditions of every executed select */
    private $selects = [];

    /** @var array[] */
    private $updates = [];

    /** @var string[] */
    private $warnings = [];

    public function testCartIsTakenFromTheOrderAndElseFromTheOnlyActiveCart(): void
    {
        // 100000001 has an order, 100000002 two orders, 000000003 only a cart, 100000004 nothing
        $this->apply(
            [5 => '100000001', 6 => '100000002', 8 => '000000003', 9 => '100000001', 12 => '100000004'],
            ['100000001', '100000002', '100000002'],
            ['100000001' => '11'],
            ['000000003' => '13'],
            ['100000002', '100000004', '100000004']
        );

        $this->assertSame([[11, [5, 9]], [13, [8]]], $this->updates);
        $numbers = ['100000001', '100000002', '000000003', '100000004'];
        $this->assertSame([
            ['p_group', ['quote_id IS NULL' => null, 'entity_id > ?' => 0]],
            ['p_sales_order', [
                'increment_id IN (?)' => $numbers,
                'quote_id IS NOT NULL' => null,
                'GROUP BY' => 'increment_id',
                'COUNT(*) = ?' => 1,
            ]],
            ['p_sales_order', ['increment_id IN (?)' => $numbers]],
            ['p_quote', [
                'reserved_order_id IN (?)' => ['000000003', '100000004'],
                'is_active = ?' => 1,
                'GROUP BY' => 'reserved_order_id',
                'COUNT(*) = ?' => 1,
            ]],
            ['p_group', ['quote_id IS NULL' => null, 'status = ?' => '190']],
        ], $this->selects);
        $this->assertSame(
            ['[BUCKAROO] SetCartOnPartPayments: no cart found for the part-payments under 100000002, 100000004.'],
            $this->warnings
        );
    }

    public function testCartsAreNotReadWhenEveryNumberHasAnOrder(): void
    {
        $this->apply([5 => '100000001'], ['100000001'], ['100000001' => '11'], ['100000001' => '99']);

        $this->assertSame([[11, [5]]], $this->updates);
        $this->assertNotContains('p_quote', array_column($this->selects, 0));
    }

    public function testNothingIsDoneWithoutPartPayments(): void
    {
        $this->apply([], [], [], []);

        $this->assertSame([], $this->updates);
        $this->assertCount(1, $this->selects);
    }

    public function testRowsAreHandledInBatchesByTheirId(): void
    {
        $rows = array_fill(1, 501, '100000001');
        $this->apply($rows, ['100000001'], ['100000001' => '11'], []);

        $this->assertSame([[11, range(1, 500)], [11, [501]]], $this->updates);
        $starts = [];
        foreach (array_column($this->selects, 1) as $conditions) {
            if (isset($conditions['entity_id > ?'])) {
                $starts[] = $conditions['entity_id > ?'];
            }
        }
        $this->assertSame([0, 500], $starts);
    }

    private function apply(array $rows, array $withOrder, array $orderCarts, array $activeCarts, array $left = []): void
    {
        $open = new \SplObjectStorage();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn(): Select => $this->createSelect($open));
        $run = function (Select $select) use ($open): array {
            $this->selects[] = [$open[$select]['table'], $open[$select]['conditions']];

            return $open[$select];
        };
        $connection->method('fetchCol')->willReturnCallback(static function (Select $select) use ($run, $withOrder, $left): array {
            return $run($select)['table'] === 'p_group' ? $left : $withOrder;
        });
        $connection->method('fetchPairs')->willReturnCallback(
            static function (Select $select) use ($run, $rows, $orderCarts, $activeCarts): array {
                $query = $run($select);
                if ($query['table'] === 'p_group') {
                    $lastId = $query['conditions']['entity_id > ?'];
                    $left = array_filter($rows, static fn(int $id): bool => $id > $lastId, ARRAY_FILTER_USE_KEY);

                    return array_slice($left, 0, $query['limit'], true);
                }

                return $query['table'] === 'p_quote' ? $activeCarts : $orderCarts;
            }
        );
        $connection->method('update')->willReturnCallback(function (string $table, array $bind, array $where): int {
            $this->assertSame('p_group', $table);
            $this->assertSame(['entity_id IN (?)'], array_keys($where));
            $this->updates[] = [$bind['quote_id'], $where['entity_id IN (?)']];

            return 1;
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnCallback(
            static fn(string $name): string => $name === 'buckaroo_magento2_group_transaction' ? 'p_group' : 'p_' . $name
        );

        $patch = new SetCartOnPartPayments($setup, $logger);
        $this->assertSame($patch, $patch->apply());
        $this->assertSame([], $patch->getAliases());
        $this->assertSame([], SetCartOnPartPayments::getDependencies());
    }

    private function createSelect(\SplObjectStorage $open): Select
    {
        $select = $this->createMock(Select::class);
        $open[$select] = ['table' => '', 'conditions' => [], 'limit' => 0];
        $condition = static function (string $condition, $value = null) use ($open, $select): Select {
            $data = $open[$select];
            $data['conditions'][$condition] = $value;
            $open[$select] = $data;

            return $select;
        };
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnCallback(static function (int $limit) use ($open, $select): Select {
            $open[$select] = ['limit' => $limit] + $open[$select];

            return $select;
        });
        $select->method('group')->willReturnCallback(static fn(string $column): Select => $condition('GROUP BY', $column));
        $select->method('where')->willReturnCallback($condition);
        $select->method('having')->willReturnCallback($condition);
        $select->method('from')->willReturnCallback(static function (string $table) use ($open, $select): Select {
            $open[$select] = ['table' => $table] + $open[$select];

            return $select;
        });

        return $select;
    }
}
