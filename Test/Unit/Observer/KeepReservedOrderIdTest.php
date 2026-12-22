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

namespace Buckaroo\Magento2\Test\Unit\Observer;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Observer\KeepReservedOrderId;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class KeepReservedOrderIdTest extends TestCase
{
    /** @var PaymentGroupTransaction&MockObject */
    private $groupTransaction;

    /** @var QuoteResource&MockObject */
    private $quoteResource;

    /** @var BuckarooLoggerInterface&MockObject */
    private $logger;

    protected function setUp(): void
    {
        $this->groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $this->quoteResource = $this->createMock(QuoteResource::class);
        $this->logger = $this->createMock(BuckarooLoggerInterface::class);
    }

    public function testCartWithoutReservedNumberIsNotChecked(): void
    {
        $this->groupTransaction->expects($this->never())->method('getAllGroupTransactionItems');
        $this->quoteResource->expects($this->never())->method('getConnection');
        $quote = $this->quote(5, null, ['reserved_order_id' => '300000001']);
        $quote->expects($this->never())->method('setReservedOrderId');

        $this->observe($quote);
    }

    public function testCartThatKeepsItsNumberIsNotChecked(): void
    {
        $this->groupTransaction->expects($this->never())->method('getAllGroupTransactionItems');
        $this->quoteResource->expects($this->never())->method('getConnection');
        $quote = $this->quote(5, '300000001', ['reserved_order_id' => '300000001']);
        $quote->expects($this->never())->method('setReservedOrderId');

        $this->observe($quote);
    }

    public function testNewNumberWithoutPartPaymentsIsAccepted(): void
    {
        $this->groupTransaction->expects($this->once())
            ->method('getAllGroupTransactionItems')
            ->with('300000002')
            ->willReturn([]);
        $this->logger->expects($this->never())->method('addWarning');
        $quote = $this->quote(5, '300000002', ['reserved_order_id' => null]);
        $quote->expects($this->never())->method('setReservedOrderId');

        $this->observe($quote);
    }

    public function testLoadedCartKeepsItsNumberWhenTheNewOneHasPartPayments(): void
    {
        $this->groupTransaction->method('getAllGroupTransactionItems')->with('300000002')->willReturn([['amount' => 25]]);
        $this->quoteResource->expects($this->never())->method('getConnection');
        $this->logger->expects($this->once())
            ->method('addWarning')
            ->with($this->stringEndsWith('Reserved order number kept | quote: 5 | requested: 300000002 | kept: 300000001'));
        $quote = $this->quote(5, '300000002', ['reserved_order_id' => '300000001']);
        $quote->expects($this->once())->method('setReservedOrderId')->with('300000001');

        $this->observe($quote);
    }

    public function testLoadedCartWithoutNumberGetsNoneWhenTheNewOneHasPartPayments(): void
    {
        $this->groupTransaction->method('getAllGroupTransactionItems')->willReturn([['amount' => 25]]);
        $quote = $this->quote(5, '300000002', ['reserved_order_id' => null]);
        $quote->expects($this->once())->method('setReservedOrderId')->with(null);

        $this->observe($quote);
    }

    public function testCartThatWasNotLoadedIsComparedWithItsStoredNumber(): void
    {
        $this->groupTransaction->method('getAllGroupTransactionItems')->with('300000002')->willReturn([['amount' => 25]]);
        $this->storedNumber(5, '300000001');
        $quote = $this->quote(5, '300000002', null);
        $quote->expects($this->once())->method('setReservedOrderId')->with('300000001');

        $this->observe($quote);
    }

    public function testCartThatWasNotLoadedKeepsItsOwnStoredNumber(): void
    {
        $this->groupTransaction->expects($this->never())->method('getAllGroupTransactionItems');
        $this->storedNumber(5, '300000002');
        $quote = $this->quote(5, '300000002', null);
        $quote->expects($this->never())->method('setReservedOrderId');

        $this->observe($quote);
    }

    public function testNewCartCannotStartWithANumberThatHasPartPayments(): void
    {
        $this->groupTransaction->method('getAllGroupTransactionItems')->willReturn([['amount' => 25]]);
        $this->quoteResource->expects($this->never())->method('getConnection');
        $quote = $this->quote(null, '300000002', null);
        $quote->expects($this->once())->method('setReservedOrderId')->with(null);

        $this->observe($quote);
    }

    public function testOtherEventObjectsAreIgnored(): void
    {
        $this->groupTransaction->expects($this->never())->method('getAllGroupTransactionItems');

        (new KeepReservedOrderId($this->groupTransaction, $this->quoteResource, $this->logger))
            ->execute($this->observer(new DataObject()));
    }

    private function observe(Quote $quote): void
    {
        (new KeepReservedOrderId($this->groupTransaction, $this->quoteResource, $this->logger))
            ->execute($this->observer($quote));
    }

    private function observer($quote): Observer
    {
        $observer = new Observer();
        $observer->setEvent(new Event(['quote' => $quote]));

        return $observer;
    }

    /**
     * @return Quote&MockObject
     */
    private function quote(?int $quoteId, ?string $reservedOrderId, ?array $original)
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getReservedOrderId', 'setReservedOrderId', 'getOrigData'])
            ->getMock();
        $quote->method('getId')->willReturn($quoteId);
        $quote->method('getReservedOrderId')->willReturn($reservedOrderId);
        $quote->method('getOrigData')->willReturn($original);

        return $quote;
    }

    private function storedNumber(int $quoteId, string $reservedOrderId): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())->method('from')->with('quote', ['reserved_order_id'])->willReturnSelf();
        $select->expects($this->once())->method('where')->with('entity_id = ?', $quoteId)->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects($this->once())->method('fetchOne')->with($select)->willReturn($reservedOrderId);
        $this->quoteResource->method('getConnection')->willReturn($connection);
        $this->quoteResource->method('getMainTable')->willReturn('quote');
    }
}
