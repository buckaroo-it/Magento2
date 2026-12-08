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

use Buckaroo\Magento2\Setup\Patch\Data\MigrateTransferPaymentInstructionEmail;
use Magento\Config\App\Config\Source\EnvironmentConfigSource;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MigrateTransferPaymentInstructionEmailTest extends TestCase
{
    /**
     * @var AdapterInterface|MockObject
     */
    private $connection;

    /**
     * @var MigrateTransferPaymentInstructionEmail
     */
    private $patch;

    private const OLD_PATH = 'payment/buckaroo_magento2_transfer/order_email';
    private const NEW_PATH = 'payment/buckaroo_magento2_transfer/payment_instruction_email';

    /**
     * Rows stored in core_config_data, keyed by config path.
     *
     * @var array
     */
    private $rowsByPath = [];

    /**
     * The from() and where() calls of every select, keyed by select object id.
     *
     * @var array
     */
    private $selects = [];

    /**
     * The selects passed to fetchAll(), in execution order.
     *
     * @var array
     */
    private $executed = [];

    /**
     * The "system" section of app/etc/env.php and app/etc/config.php.
     *
     * @var array|null
     */
    private $appEtcSystem = null;

    /**
     * The config set by CONFIG__ environment variables, as EnvironmentConfigSource returns it.
     *
     * @var array
     */
    private $environmentConfig = [];

    /**
     * Code => id of the websites and store views, keyed by table.
     *
     * @var array
     */
    private $idsByCode = [
        'store_website' => ['base' => '1', 'second' => '3'],
        'store'         => ['default' => '1', 'fr' => '2'],
    ];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(function () {
            return $this->createRecordingSelect();
        });
        $this->connection->method('fetchAll')->willReturnCallback(function ($select) {
            $query = $this->selects[spl_object_id($select)];
            $this->executed[] = $query;
            $this->assertCount(1, $query['where'], 'Each lookup filters on the path only.');
            [$condition, $path] = $query['where'][0];
            $this->assertSame('path = ?', $condition);
            $this->assertArrayHasKey($path, $this->rowsByPath, 'Unexpected config path queried: ' . $path);

            return $this->rowsByPath[$path];
        });

        $this->connection->method('fetchPairs')->willReturnCallback(function ($select) {
            [$table, $cols] = $this->selects[spl_object_id($select)]['from'];
            $this->assertSame(['code', $table === 'store' ? 'store_id' : 'website_id'], $cols);

            return $this->idsByCode[$table];
        });

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($this->connection);
        $setup->method('getTable')->willReturnArgument(0);

        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(function ($key) {
            $this->assertSame('system', $key);

            return $this->appEtcSystem;
        });

        $environmentConfigSource = $this->createMock(EnvironmentConfigSource::class);
        $environmentConfigSource->method('get')->willReturnCallback(function () {
            return $this->environmentConfig;
        });

        $this->patch = new MigrateTransferPaymentInstructionEmail($setup, $deploymentConfig, $environmentConfigSource);
    }

    /**
     * @return Select|MockObject
     */
    private function createRecordingSelect()
    {
        $select = $this->createMock(Select::class);
        $id = spl_object_id($select);
        $this->selects[$id] = ['from' => null, 'where' => []];
        $select->method('from')->willReturnCallback(function ($table, $cols) use ($select, $id) {
            $this->selects[$id]['from'] = [$table, $cols];
            return $select;
        });
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select, $id) {
            $this->selects[$id]['where'][] = [$cond, $value];
            return $select;
        });

        return $select;
    }

    public function testCopiesTheStoredValueOfEveryScope(): void
    {
        $this->rowsByPath = [
            self::OLD_PATH => [
                ['scope' => 'default', 'scope_id' => '0', 'value' => '0'],
                ['scope' => 'websites', 'scope_id' => '1', 'value' => '1'],
                ['scope' => 'stores', 'scope_id' => '2', 'value' => '0'],
            ],
            self::NEW_PATH => [],
        ];

        $this->connection->expects($this->once())
            ->method('insertMultiple')
            ->with('core_config_data', [
                ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW_PATH, 'value' => '0'],
                ['scope' => 'websites', 'scope_id' => 1, 'path' => self::NEW_PATH, 'value' => '1'],
                ['scope' => 'stores', 'scope_id' => 2, 'path' => self::NEW_PATH, 'value' => '0'],
            ]);

        $this->patch->apply();
    }

    public function testKeepsAValueAlreadySetOnTheNewPath(): void
    {
        $this->rowsByPath = [
            self::OLD_PATH => [
                ['scope' => 'default', 'scope_id' => '0', 'value' => '0'],
                ['scope' => 'stores', 'scope_id' => '2', 'value' => '0'],
            ],
            self::NEW_PATH => [
                ['scope' => 'default', 'scope_id' => '0'],
            ],
        ];

        $this->connection->expects($this->once())
            ->method('insertMultiple')
            ->with('core_config_data', [
                ['scope' => 'stores', 'scope_id' => 2, 'path' => self::NEW_PATH, 'value' => '0'],
            ]);

        $this->patch->apply();
    }

    public function testDoesNothingWhenOrderEmailWasNeverSaved(): void
    {
        $this->rowsByPath = [self::OLD_PATH => [], self::NEW_PATH => []];

        $this->connection->expects($this->never())->method('insertMultiple');

        $this->patch->apply();
    }

    public function testReadsTheOrderEmailPathThenTheNewPath(): void
    {
        $this->rowsByPath = [self::OLD_PATH => [], self::NEW_PATH => []];

        $this->patch->apply();

        $this->assertSame(
            [
                [
                    'from' => ['core_config_data', ['scope', 'scope_id', 'value']],
                    'where' => [['path = ?', self::OLD_PATH]],
                ],
                [
                    'from' => ['core_config_data', ['scope', 'scope_id']],
                    'where' => [['path = ?', self::NEW_PATH]],
                ],
            ],
            $this->executed
        );
    }

    /**
     * @param mixed $value
     *
     * @return array
     */
    private function orderEmailConfig($value): array
    {
        return ['payment' => ['buckaroo_magento2_transfer' => ['order_email' => $value]]];
    }

    public function testCopiesTheValueLockedInAppEtcOverTheStoredOne(): void
    {
        $this->rowsByPath = [
            self::OLD_PATH => [
                ['scope' => 'default', 'scope_id' => '0', 'value' => '1'],
                ['scope' => 'stores', 'scope_id' => '1', 'value' => '1'],
            ],
            self::NEW_PATH => [],
        ];
        $this->appEtcSystem = [
            'default'  => $this->orderEmailConfig('0'),
            'websites' => ['second' => $this->orderEmailConfig(false)],
            'stores'   => ['fr' => $this->orderEmailConfig(0), 'default' => ['general' => []]],
        ];

        $this->connection->expects($this->once())
            ->method('insertMultiple')
            ->with('core_config_data', [
                ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW_PATH, 'value' => '0'],
                ['scope' => 'stores', 'scope_id' => 1, 'path' => self::NEW_PATH, 'value' => '1'],
                ['scope' => 'websites', 'scope_id' => 3, 'path' => self::NEW_PATH, 'value' => '0'],
                ['scope' => 'stores', 'scope_id' => 2, 'path' => self::NEW_PATH, 'value' => '0'],
            ]);

        $this->patch->apply();
    }

    public function testCopiesAValueOnlySetInAppEtc(): void
    {
        $this->rowsByPath = [self::OLD_PATH => [], self::NEW_PATH => []];
        $this->appEtcSystem = ['websites' => ['base' => $this->orderEmailConfig(true)]];

        $this->connection->expects($this->once())
            ->method('insertMultiple')
            ->with('core_config_data', [
                ['scope' => 'websites', 'scope_id' => 1, 'path' => self::NEW_PATH, 'value' => '1'],
            ]);

        $this->patch->apply();
    }

    public function testSkipsAppEtcValuesOfUnknownScopesOrAlreadyMigrated(): void
    {
        $this->rowsByPath = [
            self::OLD_PATH => [],
            self::NEW_PATH => [['scope' => 'default', 'scope_id' => '0']],
        ];
        $this->appEtcSystem = [
            'default'  => $this->orderEmailConfig('0'),
            'websites' => ['removed' => $this->orderEmailConfig('0')],
            'stores'   => ['fr' => $this->orderEmailConfig(['not' => 'a value'])],
        ];

        $this->connection->expects($this->never())->method('insertMultiple');

        $this->patch->apply();
    }

    public function testIgnoresAppEtcWithoutScopeConfig(): void
    {
        $this->rowsByPath = [self::OLD_PATH => [], self::NEW_PATH => []];
        $this->appEtcSystem = ['default' => ['payment' => []], 'websites' => 'invalid'];

        $this->connection->expects($this->never())->method('fetchPairs');
        $this->connection->expects($this->never())->method('insertMultiple');

        $this->patch->apply();
    }

    public function testCopiesTheValueLockedByAnEnvironmentVariable(): void
    {
        $this->rowsByPath = [
            self::OLD_PATH => [['scope' => 'default', 'scope_id' => '0', 'value' => '1']],
            self::NEW_PATH => [],
        ];
        $this->environmentConfig = [
            'default' => $this->orderEmailConfig('0'),
            'stores'  => ['fr' => $this->orderEmailConfig('1')],
        ];

        $this->connection->expects($this->once())
            ->method('insertMultiple')
            ->with('core_config_data', [
                ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW_PATH, 'value' => '0'],
                ['scope' => 'stores', 'scope_id' => 2, 'path' => self::NEW_PATH, 'value' => '1'],
            ]);

        $this->patch->apply();
    }

    public function testEnvironmentVariableWinsOverAppEtc(): void
    {
        $this->rowsByPath = [self::OLD_PATH => [], self::NEW_PATH => []];
        $this->appEtcSystem = [
            'default'  => $this->orderEmailConfig('1'),
            'websites' => ['base' => $this->orderEmailConfig('1')],
        ];
        $this->environmentConfig = ['websites' => ['base' => $this->orderEmailConfig('0')]];

        $this->connection->expects($this->once())
            ->method('insertMultiple')
            ->with('core_config_data', [
                ['scope' => 'default', 'scope_id' => 0, 'path' => self::NEW_PATH, 'value' => '1'],
                ['scope' => 'websites', 'scope_id' => 1, 'path' => self::NEW_PATH, 'value' => '0'],
            ]);

        $this->patch->apply();
    }
}
