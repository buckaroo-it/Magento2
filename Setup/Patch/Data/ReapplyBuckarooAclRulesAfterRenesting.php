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

use Magento\Framework\Acl\Data\CacheInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Psr\Log\LoggerInterface;

/**
 * Keep the stored permissions of existing admin roles in effect after the Buckaroo ACL resources moved
 * under Sales > Operations > Orders > Actions and Stores > Other Settings.
 *
 * Magento applies the authorization_rule rows in rule_id order, and a rule on a resource also applies
 * to every resource below it. A role saved before the move has its Buckaroo rows ahead of the rows of
 * their new parents, so the parent rule would override the role's own Buckaroo choice. The patch
 * writes those rows again, unchanged, at the end of the table, so each role's Buckaroo rules are
 * applied after their parents exactly as before. Resource identifiers and permissions stay the same.
 */
class ReapplyBuckarooAclRulesAfterRenesting implements DataPatchInterface
{
    /**
     * Moved resources, parents before their children so a parent never overrides its own children.
     */
    public const RESOURCES = [
        'Buckaroo_Magento2::paylink',
        'Buckaroo_Magento2::extend_reservation',
        'Buckaroo_Magento2::buckaroo_giftcards',
        'Buckaroo_Magento2::Log',
        'Buckaroo_Magento2::Log_save',
        'Buckaroo_Magento2::Log_delete',
        'Buckaroo_Magento2::Log_update',
        'Buckaroo_Magento2::Log_view',
    ];

    /**
     * @var ModuleDataSetupInterface
     */
    private ModuleDataSetupInterface $moduleDataSetup;

    /**
     * @var CacheInterface
     */
    private CacheInterface $aclDataCache;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param CacheInterface           $aclDataCache
     * @param LoggerInterface          $logger
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        CacheInterface $aclDataCache,
        LoggerInterface $logger
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->aclDataCache = $aclDataCache;
        $this->logger = $logger;
    }

    /**
     * @inheritdoc
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('authorization_rule');

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['rule_id', 'role_id', 'resource_id', 'privileges', 'permission'])
                ->where('resource_id IN (?)', self::RESOURCES)
        );

        if ($rows === []) {
            return $this;
        }

        $connection->beginTransaction();
        try {
            $connection->delete($table, ['rule_id IN (?)' => array_column($rows, 'rule_id')]);
            $connection->insertMultiple($table, $this->sortForReinsert($rows));
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->aclDataCache->clean();

        $this->logger->info(sprintf(
            '[BUCKAROO] ReapplyBuckarooAclRulesAfterRenesting: re-applied %d Buckaroo ACL rule(s) for %d role(s).',
            count($rows),
            count(array_unique(array_column($rows, 'role_id')))
        ));

        return $this;
    }

    /**
     * Order the rows per role, parents before children, and drop rule_id so new ids are assigned.
     *
     * @param array[] $rows
     *
     * @return array[]
     */
    private function sortForReinsert(array $rows): array
    {
        $position = array_flip(self::RESOURCES);

        usort($rows, static function (array $left, array $right) use ($position): int {
            return [$left['role_id'], $position[$left['resource_id']]]
                <=> [$right['role_id'], $position[$right['resource_id']]];
        });

        return array_map(static function (array $row): array {
            return [
                'role_id'     => $row['role_id'],
                'resource_id' => $row['resource_id'],
                'privileges'  => $row['privileges'],
                'permission'  => $row['permission'],
            ];
        }, $rows);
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
