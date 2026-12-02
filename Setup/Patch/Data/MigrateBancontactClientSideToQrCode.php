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

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Keep the Bancontact QR code available where the Client Side setting offered it.
 *
 * The Bancontact Client Side setting showed both a card form and a QR code option in the checkout. The card form is
 * replaced by Hosted Fields and the QR code got its own setting, so every saved Client Side value moves, per scope,
 * to the QR code setting, unless that scope already has one. The Hosted Fields setting is left off: it also needs the
 * Hosted Fields credentials, so a merchant switches it on knowingly.
 */
class MigrateBancontactClientSideToQrCode implements DataPatchInterface
{
    public const OLD_PATH = 'payment/buckaroo_magento2_mrcash/client_side';
    public const NEW_PATH = 'payment/buckaroo_magento2_mrcash/qr_code';

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     */
    public function __construct(ModuleDataSetupInterface $moduleDataSetup)
    {
        $this->moduleDataSetup = $moduleDataSetup;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $this->moduleDataSetup->startSetup();

        $connection = $this->moduleDataSetup->getConnection();
        $configTable = $this->moduleDataSetup->getTable('core_config_data');

        $alreadySet = [];
        foreach ($connection->fetchAll(
            $connection->select()->from($configTable, ['scope', 'scope_id'])->where('path = ?', self::NEW_PATH)
        ) as $row) {
            $alreadySet[$row['scope'] . '/' . (int)$row['scope_id']] = true;
        }

        $newRows = [];
        foreach ($connection->fetchAll(
            $connection->select()->from($configTable, ['scope', 'scope_id', 'value'])->where('path = ?', self::OLD_PATH)
        ) as $row) {
            if (!isset($alreadySet[$row['scope'] . '/' . (int)$row['scope_id']])) {
                $newRows[] = [
                    'scope'    => $row['scope'],
                    'scope_id' => (int)$row['scope_id'],
                    'path'     => self::NEW_PATH,
                    'value'    => $row['value'],
                ];
            }
        }

        if ($newRows) {
            $connection->insertMultiple($configTable, $newRows);
        }
        $connection->delete($configTable, ['path = ?' => self::OLD_PATH]);

        $this->moduleDataSetup->endSetup();

        return $this;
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
