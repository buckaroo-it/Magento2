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

use Buckaroo\Magento2\Setup\Patch\Data\MigrateBancontactClientSideToQrCode;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The Bancontact Client Side setting offered the QR code; its saved values move, per scope, to the
 * QR code setting, a QR code setting that already exists is kept, and the old rows are removed.
 */
class MigrateBancontactClientSideToQrCodeTest extends TestCase
{
    private const OLD = 'payment/buckaroo_magento2_mrcash/client_side';
    private const NEW = 'payment/buckaroo_magento2_mrcash/qr_code';

    public function testMovesEachScopesValueAndKeepsAnExistingQrCodeSetting(): void
    {
        $connection = $this->createConnection(
            [['scope' => 'websites', 'scope_id' => '1']],
            [
                ['scope' => 'default', 'scope_id' => '0', 'value' => '1'],
                ['scope' => 'websites', 'scope_id' => '1', 'value' => '1'],
                ['scope' => 'stores', 'scope_id' => '3', 'value' => '0'],
            ]
        );

        $connection->expects($this->once())->method('insertMultiple')->with('core_config_data', [
            ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW, 'value' => '1'],
            ['scope' => 'stores', 'scope_id' => 3, 'path' => self::NEW, 'value' => '0'],
        ]);
        $connection->expects($this->once())->method('delete')->with('core_config_data', ['path = ?' => self::OLD]);

        $patch = $this->createPatch($connection);
        $this->assertSame($patch, $patch->apply());
    }

    public function testInsertsNothingWithoutAClientSideSetting(): void
    {
        $connection = $this->createConnection([], []);
        $connection->expects($this->never())->method('insertMultiple');
        $connection->expects($this->once())->method('delete')->with('core_config_data', ['path = ?' => self::OLD]);

        $this->createPatch($connection)->apply();
    }

    public function testHasNoDependenciesOrAliases(): void
    {
        $this->assertSame([], MigrateBancontactClientSideToQrCode::getDependencies());
        $this->assertSame([], $this->createPatch($this->createMock(AdapterInterface::class))->getAliases());
    }

    /**
     * Answers the QR code lookup with $qrCodeRows and the Client Side lookup with $clientSideRows.
     *
     * @param array $qrCodeRows
     * @param array $clientSideRows
     *
     * @return AdapterInterface|MockObject
     */
    private function createConnection(array $qrCodeRows, array $clientSideRows): AdapterInterface
    {
        $queries = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () use (&$queries) {
            $select = $this->createMock(Select::class);
            $id = spl_object_id($select);
            $select->method('from')->willReturnCallback(function ($table, $cols) use ($select, $id, &$queries) {
                $queries[$id]['from'] = [$table, $cols];
                return $select;
            });
            $select->method('where')->willReturnCallback(function ($cond, $value) use ($select, $id, &$queries) {
                $queries[$id]['where'] = [$cond, $value];
                return $select;
            });
            return $select;
        });

        $connection->method('fetchAll')->willReturnCallback(
            function ($select) use (&$queries, $qrCodeRows, $clientSideRows) {
                $query = $queries[spl_object_id($select)];
                if ($query['where'] === ['path = ?', self::NEW]) {
                    $this->assertSame(['core_config_data', ['scope', 'scope_id']], $query['from']);
                    return $qrCodeRows;
                }
                $this->assertSame(['path = ?', self::OLD], $query['where']);
                $this->assertSame(['core_config_data', ['scope', 'scope_id', 'value']], $query['from']);
                return $clientSideRows;
            }
        );

        return $connection;
    }

    /**
     * @param AdapterInterface $connection
     *
     * @return MigrateBancontactClientSideToQrCode
     */
    private function createPatch(AdapterInterface $connection): MigrateBancontactClientSideToQrCode
    {
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);
        $setup->expects($this->any())->method('startSetup');
        $setup->expects($this->any())->method('endSetup');

        return new MigrateBancontactClientSideToQrCode($setup);
    }
}
