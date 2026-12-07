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

use Buckaroo\Magento2\Setup\Patch\Data\ReapplyBuckarooAclRulesAfterRenesting;
use Magento\Framework\Acl\Data\CacheInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Magento applies authorization_rule rows in rule_id order and a rule also covers the resources below it.
 * The patch moves each role's Buckaroo rows, unchanged, behind the rows of their new parents.
 */
class ReapplyBuckarooAclRulesAfterRenestingTest extends TestCase
{
    public function testRewritesBuckarooRowsUnchangedPerRoleWithParentsBeforeChildren(): void
    {
        $connection = $this->createConnection([
            $this->row(31, 7, 'Buckaroo_Magento2::Log_view', 'allow'),
            $this->row(12, 3, 'Buckaroo_Magento2::paylink', 'deny'),
            $this->row(30, 7, 'Buckaroo_Magento2::Log', 'allow'),
            $this->row(11, 3, 'Buckaroo_Magento2::Log', 'deny'),
            $this->row(29, 7, 'Buckaroo_Magento2::extend_reservation', 'allow', 'read'),
        ]);

        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())
            ->method('delete')
            ->with('authorization_rule', ['rule_id IN (?)' => ['31', '12', '30', '11', '29']]);
        $connection->expects($this->once())
            ->method('insertMultiple')
            ->with('authorization_rule', [
                $this->newRow(3, 'Buckaroo_Magento2::paylink', 'deny'),
                $this->newRow(3, 'Buckaroo_Magento2::Log', 'deny'),
                $this->newRow(7, 'Buckaroo_Magento2::extend_reservation', 'allow', 'read'),
                $this->newRow(7, 'Buckaroo_Magento2::Log', 'allow'),
                $this->newRow(7, 'Buckaroo_Magento2::Log_view', 'allow'),
            ]);
        $connection->expects($this->once())->method('commit');

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())->method('clean');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with('[BUCKAROO] ReapplyBuckarooAclRulesAfterRenesting: re-applied 5 Buckaroo ACL rule(s) for 2 role(s).');

        $this->createPatch($connection, $cache, $logger)->apply();
    }

    public function testOrdersRolesNumericallyWhenTheDatabaseReturnsStrings(): void
    {
        $connection = $this->createConnection([
            $this->row(2, 10, 'Buckaroo_Magento2::paylink', 'allow'),
            $this->row(1, 9, 'Buckaroo_Magento2::paylink', 'deny'),
        ]);
        $connection->expects($this->once())
            ->method('insertMultiple')
            ->with('authorization_rule', [
                $this->newRow(9, 'Buckaroo_Magento2::paylink', 'deny'),
                $this->newRow(10, 'Buckaroo_Magento2::paylink', 'allow'),
            ]);

        $this->createPatch($connection, $this->createMock(CacheInterface::class))->apply();
    }

    public function testCoversExactlyTheMovedResourcesWithParentsFirst(): void
    {
        // Buckaroo_Magento2::configuration did not move and keeps its rows
        $this->assertSame(
            [
                'Buckaroo_Magento2::paylink',
                'Buckaroo_Magento2::extend_reservation',
                'Buckaroo_Magento2::buckaroo_giftcards',
                'Buckaroo_Magento2::Log',
                'Buckaroo_Magento2::Log_save',
                'Buckaroo_Magento2::Log_delete',
                'Buckaroo_Magento2::Log_update',
                'Buckaroo_Magento2::Log_view',
            ],
            ReapplyBuckarooAclRulesAfterRenesting::RESOURCES
        );
    }

    public function testDoesNothingWhenNoRoleHasBuckarooRules(): void
    {
        $connection = $this->createConnection([]);
        $connection->expects($this->never())->method('beginTransaction');
        $connection->expects($this->never())->method('delete');
        $connection->expects($this->never())->method('insertMultiple');

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('clean');

        $this->createPatch($connection, $cache)->apply();
    }

    public function testRollsBackAndRethrowsWhenTheRewriteFails(): void
    {
        $connection = $this->createConnection([$this->row(5, 2, 'Buckaroo_Magento2::Log', 'allow')]);
        $connection->method('insertMultiple')->willThrowException(new \RuntimeException('insert failed'));
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('commit');

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('clean');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('insert failed');

        $this->createPatch($connection, $cache)->apply();
    }

    public function testHasNoDependenciesOrAliases(): void
    {
        $patch = new ReapplyBuckarooAclRulesAfterRenesting(
            $this->createMock(ModuleDataSetupInterface::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(LoggerInterface::class)
        );

        $this->assertSame([], ReapplyBuckarooAclRulesAfterRenesting::getDependencies());
        $this->assertSame([], $patch->getAliases());
    }

    /**
     * Answers the rule lookup with $rows, and only when it is limited to the moved resources.
     *
     * @param array[] $rows
     *
     * @return AdapterInterface|MockObject
     */
    private function createConnection(array $rows)
    {
        $select = $this->createMock(Select::class);
        $select->method('from')
            ->with('authorization_rule', ['rule_id', 'role_id', 'resource_id', 'privileges', 'permission'])
            ->willReturnSelf();
        $select->expects($this->once())
            ->method('where')
            ->with('resource_id IN (?)', ReapplyBuckarooAclRulesAfterRenesting::RESOURCES)
            ->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->with($select)->willReturn($rows);

        return $connection;
    }

    /**
     * @param AdapterInterface     $connection
     * @param CacheInterface       $cache
     * @param LoggerInterface|null $logger
     *
     * @return ReapplyBuckarooAclRulesAfterRenesting
     */
    private function createPatch(
        AdapterInterface $connection,
        CacheInterface $cache,
        ?LoggerInterface $logger = null
    ): ReapplyBuckarooAclRulesAfterRenesting {
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->with('authorization_rule')->willReturn('authorization_rule');

        return new ReapplyBuckarooAclRulesAfterRenesting(
            $setup,
            $cache,
            $logger ?? $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * A row as the database adapter returns it, with numeric columns as strings.
     *
     * @return array<string, mixed>
     */
    private function row(int $ruleId, int $roleId, string $resource, string $permission, ?string $privileges = null): array
    {
        return [
            'rule_id'     => (string)$ruleId,
            'role_id'     => (string)$roleId,
            'resource_id' => $resource,
            'privileges'  => $privileges,
            'permission'  => $permission,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function newRow(int $roleId, string $resource, string $permission, ?string $privileges = null): array
    {
        return [
            'role_id'     => (string)$roleId,
            'resource_id' => $resource,
            'privileges'  => $privileges,
            'permission'  => $permission,
        ];
    }
}
