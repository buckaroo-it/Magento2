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

namespace Buckaroo\Magento2\Test\Unit\Cron;

use Buckaroo\Magento2\Cron\LogCleaner;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Config\Source\LogHandler;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ResourceModel\Log as LogResourceModel;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Filesystem\Io\File as IoFile;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LogCleanerTest extends TestCase
{
    /**
     * @var Account|MockObject
     */
    private $accountConfig;

    /**
     * @var AdapterInterface|MockObject
     */
    private $connection;

    /**
     * @var LogCleaner
     */
    private $logCleaner;

    protected function setUp(): void
    {
        $resource = $this->createMock(LogResourceModel::class);
        $resource->method('getMainTable')->willReturn('buckaroo_magento2_log');

        $this->connection = $this->createMock(AdapterInterface::class);
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);

        $this->accountConfig = $this->createMock(Account::class);

        $this->logCleaner = new LogCleaner(
            $resource,
            $this->accountConfig,
            $resourceConnection,
            $this->createMock(BuckarooLoggerInterface::class),
            $this->createMock(DirectoryList::class),
            $this->createMock(File::class),
            $this->createMock(IoFile::class)
        );
    }

    public function testDeletesDbLogsWithIndexFriendlyCondition(): void
    {
        $this->accountConfig->method('getLogRetention')->willReturn(604800);
        $this->accountConfig->method('getLogHandler')->willReturn(LogHandler::TYPE_DB);

        $this->connection->expects($this->once())
            ->method('delete')
            ->with(
                'buckaroo_magento2_log',
                ['`time` <= NOW() - INTERVAL ? SECOND' => 604800]
            );

        $this->logCleaner->execute();
    }

    public function testSkipsCleanupWhenRetentionIsNotSet(): void
    {
        $this->accountConfig->method('getLogRetention')->willReturn(0);
        $this->accountConfig->method('getLogHandler')->willReturn(LogHandler::TYPE_DB);

        $this->connection->expects($this->never())->method('delete');

        $this->logCleaner->execute();
    }
}
