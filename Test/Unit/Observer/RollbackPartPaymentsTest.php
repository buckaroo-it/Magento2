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
use Buckaroo\Magento2\Model\Giftcard\Remove;
use Buckaroo\Magento2\Model\Giftcard\Response\Giftcard;
use Buckaroo\Magento2\Observer\RestoreQuote;
use Magento\Framework\DataObject;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;

/**
 * A rollback only undoes the part-payments of the cart the order was placed from
 */
class RollbackPartPaymentsTest extends TestCase
{
    public function testRestoringTheCart(): void
    {
        $payment = $this->createMock(Payment::class);

        $this->create(RestoreQuote::class, $payment)->rollbackPartialPayment('300000001', $payment, 7);
    }

    public function testAFailedPartPayment(): void
    {
        $payment = $this->createMock(Payment::class);
        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('300000001');
        $order->method('getQuoteId')->willReturn('7');
        $order->method('getPayment')->willReturn($payment);

        $this->create(Giftcard::class, $payment)->rollbackAllPartialPayments($order);
    }

    private function create(string $class, Payment $payment): object
    {
        $groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $groupTransaction->expects($this->once())->method('getItemsOfOrder')->with('300000001', 7)
            ->willReturn([$this->createTransaction('PART_KEY')]);
        $removeService = $this->createMock(Remove::class);
        $removeService->expects($this->once())->method('remove')->with('PART_KEY', '300000001', $payment);

        return (new ObjectManager($this))->getObject($class, [
            'groupTransaction'      => $groupTransaction,
            'giftcardRemoveService' => $removeService,
        ]);
    }

    private function createTransaction(string $key): DataObject
    {
        return new DataObject(['transaction_id' => $key]);
    }
}
