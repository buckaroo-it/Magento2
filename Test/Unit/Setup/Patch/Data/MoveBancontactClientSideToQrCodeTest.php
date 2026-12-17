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

use Buckaroo\Magento2\Setup\Patch\Data\MoveBancontactClientSideToQrCode;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MoveBancontactClientSideToQrCodeTest extends TestCase
{
    public function testMovesEveryScopesValueToTheQrCodeSetting(): void
    {
        $connection = $this->createConnection(
            [
                ['scope' => 'default', 'scope_id' => '0', 'value' => '1'],
                ['scope' => 'stores', 'scope_id' => '2', 'value' => '0'],
            ],
            []
        );
        $connection->expects($this->once())->method('insertMultiple')->with('core_config_data', [
            ['scope' => 'default', 'scope_id' => 0, 'path' => MoveBancontactClientSideToQrCode::NEW_PATH, 'value' => '1'],
            ['scope' => 'stores', 'scope_id' => 2, 'path' => MoveBancontactClientSideToQrCode::NEW_PATH, 'value' => '0'],
        ]);
        $connection->expects($this->once())->method('delete')
            ->with('core_config_data', ['path = ?' => MoveBancontactClientSideToQrCode::OLD_PATH]);

        $this->createPatch($connection)->apply();
    }

    public function testKeepsAQrCodeValueThatAlreadyExistsForThatScope(): void
    {
        $connection = $this->createConnection(
            [
                ['scope' => 'default', 'scope_id' => '0', 'value' => '1'],
                ['scope' => 'websites', 'scope_id' => '1', 'value' => '1'],
            ],
            [['scope' => 'default', 'scope_id' => '0']]
        );
        $connection->expects($this->once())->method('insertMultiple')->with('core_config_data', [
            ['scope' => 'websites', 'scope_id' => 1, 'path' => MoveBancontactClientSideToQrCode::NEW_PATH, 'value' => '1'],
        ]);
        $connection->expects($this->once())->method('delete');

        $this->createPatch($connection)->apply();
    }

    public function testInsertsNothingWithoutAClientSideValue(): void
    {
        $connection = $this->createConnection([], []);
        $connection->expects($this->never())->method('insertMultiple');
        $connection->expects($this->once())->method('delete');

        $this->createPatch($connection)->apply();
    }

    /**
     * @param array $clientSideRows Saved client_side rows
     * @param array $qrCodeRows     Saved qr_code rows
     *
     * @return AdapterInterface|MockObject
     */
    private function createConnection(array $clientSideRows, array $qrCodeRows)
    {
        $pathsBySelect = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () use (&$pathsBySelect) {
            $select = $this->createMock(Select::class);
            $select->method('from')->willReturnSelf();
            $select->method('where')->willReturnCallback(
                function ($condition, $path) use ($select, &$pathsBySelect) {
                    $this->assertSame('path = ?', $condition);
                    $pathsBySelect[spl_object_id($select)] = $path;
                    return $select;
                }
            );
            return $select;
        });
        $connection->method('fetchAll')->willReturnCallback(
            function ($select) use (&$pathsBySelect, $clientSideRows, $qrCodeRows) {
                return $pathsBySelect[spl_object_id($select)] === MoveBancontactClientSideToQrCode::OLD_PATH
                    ? $clientSideRows
                    : $qrCodeRows;
            }
        );

        return $connection;
    }

    /**
     * @param AdapterInterface $connection
     *
     * @return MoveBancontactClientSideToQrCode
     */
    private function createPatch(AdapterInterface $connection): MoveBancontactClientSideToQrCode
    {
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);

        return new MoveBancontactClientSideToQrCode($setup);
    }
}
