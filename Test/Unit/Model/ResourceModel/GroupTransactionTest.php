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

namespace Buckaroo\Magento2\Test\Unit\Model\ResourceModel;

use Buckaroo\Magento2\Model\ResourceModel\GroupTransaction;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class GroupTransactionTest extends TestCase
{
    public function testOnlyThePartPaymentsOfTheGivenCartsUnderTheNumberMove(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())->method('update')->with(
            'buckaroo_magento2_group_transaction',
            ['quote_id' => 9],
            ['order_id = ?' => '300000001-1', 'quote_id IN (?)' => [7, 8]]
        )->willReturn(2);

        $resource = $this->getMockBuilder(GroupTransaction::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConnection', 'getMainTable'])
            ->getMock();
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('buckaroo_magento2_group_transaction');

        $this->assertSame(2, $resource->updateQuoteId('300000001-1', [7, 8], 9));
    }
}
