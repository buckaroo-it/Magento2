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
use Magento\Config\App\Config\Source\EnvironmentConfigSource;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The Bancontact Client Side setting offered the QR code; its values move, per scope, to the QR code
 * setting, a QR code setting that already exists is kept, and the old rows are removed. Values kept in
 * app/etc/config.php or env.php are migrated too and win over the database.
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

    /**
     * Pipeline deployments keep Client Side in app/etc/config.php or env.php: those values are migrated,
     * a file value wins over the database, and website and store view codes become their ids.
     */
    public function testMigratesClientSideKeptInTheConfigFiles(): void
    {
        $connection = $this->createConnection([], [['scope' => 'default', 'scope_id' => '0', 'value' => '0']]);

        $connection->expects($this->once())->method('insertMultiple')->with('core_config_data', [
            ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW, 'value' => '1'],
            ['scope' => 'websites', 'scope_id' => 2, 'path' => self::NEW, 'value' => '1'],
            ['scope' => 'stores', 'scope_id' => 5, 'path' => self::NEW, 'value' => '0'],
        ]);
        $connection->expects($this->once())->method('delete')->with('core_config_data', ['path = ?' => self::OLD]);

        $this->createPatch($connection, [
            'default'  => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => 1]]],
            'websites' => [
                'base'    => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '1']]],
                'removed' => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '1']]],
                'other'   => ['general' => ['locale' => ['code' => 'nl_NL']]],
            ],
            'stores'   => ['be_fr' => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '0']]]],
        ])->apply();
    }

    public function testKeepsAQrCodeSettingKeptInTheConfigFiles(): void
    {
        $connection = $this->createConnection([], []);
        $connection->expects($this->never())->method('insertMultiple');

        $this->createPatch($connection, [
            'default' => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '1', 'qr_code' => '0']]],
        ])->apply();
    }

    /**
     * CONFIG__DEFAULT__PAYMENT__BUCKAROO_MAGENTO2_MRCASH__CLIENT_SIDE and friends are migrated too,
     * and an environment variable wins over the files and the database.
     */
    public function testMigratesClientSideSetThroughEnvironmentVariables(): void
    {
        $connection = $this->createConnection([], [['scope' => 'websites', 'scope_id' => '2', 'value' => '0']]);

        $connection->expects($this->once())->method('insertMultiple')->with('core_config_data', [
            ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW, 'value' => '1'],
            ['scope' => 'websites', 'scope_id' => 2, 'path' => self::NEW, 'value' => '1'],
        ]);

        $this->createPatch(
            $connection,
            ['default' => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '0']]]],
            [
                'default'  => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '1']]],
                'websites' => ['base' => ['payment' => ['buckaroo_magento2_mrcash' => ['client_side' => '1']]]],
            ]
        )->apply();
    }

    public function testKeepsAQrCodeSettingSetThroughAnEnvironmentVariable(): void
    {
        $connection = $this->createConnection([], [['scope' => 'default', 'scope_id' => '0', 'value' => '1']]);
        $connection->expects($this->never())->method('insertMultiple');

        $this->createPatch($connection, [], [
            'default' => ['payment' => ['buckaroo_magento2_mrcash' => ['qr_code' => '0']]],
        ])->apply();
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
     * @param array            $system      the "system" section of app/etc/config.php and env.php
     * @param array            $environment config set through CONFIG__... environment variables
     *
     * @return MigrateBancontactClientSideToQrCode
     */
    private function createPatch(
        AdapterInterface $connection,
        array $system = [],
        array $environment = []
    ): MigrateBancontactClientSideToQrCode {
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);
        $setup->expects($this->any())->method('startSetup');
        $setup->expects($this->any())->method('endSetup');

        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(static function ($key) use ($system) {
            $value = ['system' => $system];
            foreach (explode('/', (string)$key) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return null;
                }
                $value = $value[$part];
            }

            return $value;
        });

        $websites = $this->createMock(WebsiteRepositoryInterface::class);
        $websites->method('get')->willReturnCallback(function ($code) {
            if ($code !== 'base') {
                throw new NoSuchEntityException(__('No such website'));
            }
            $website = $this->createMock(WebsiteInterface::class);
            $website->method('getId')->willReturn(2);
            return $website;
        });

        $stores = $this->createMock(StoreRepositoryInterface::class);
        $stores->method('get')->willReturnCallback(function ($code) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getId')->willReturn(['be_fr' => 5][$code] ?? 0);
            return $store;
        });

        $environmentConfig = $this->createMock(EnvironmentConfigSource::class);
        $environmentConfig->method('get')->willReturn($environment);

        return new MigrateBancontactClientSideToQrCode($setup, $deploymentConfig, $environmentConfig, $websites, $stores);
    }
}
