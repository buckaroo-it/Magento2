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

use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Observer\GroupTransactionRegister;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;

class GroupTransactionRegisterTest extends TestCase
{
    public function testThePartPaymentsOfTheCartOfTheOrderAreAddedToTheTotalPaid(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('buckaroo_magento2_ideal');
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods(['getPayment'])->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->setData([
            'increment_id' => '300000001', 'quote_id' => '7', 'grand_total' => 100.0, 'base_grand_total' => 100.0,
            'total_paid' => 40.0, 'base_total_paid' => 40.0, 'base_currency_code' => 'EUR',
        ]);
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getOrder')->willReturn($order);

        $groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $groupTransaction->expects($this->once())->method('getItemsOfOrder')->with('300000001', 7)
            ->willReturn([['amount' => '30.00', 'currency' => 'EUR']]);

        (new ObjectManager($this))->getObject(GroupTransactionRegister::class, [
            'groupTransaction' => $groupTransaction,
            'helper'           => $this->createMock(Data::class),
        ])->execute(new Observer(['event' => new DataObject(['invoice' => $invoice])]));

        $this->assertSame(70.0, $order->getTotalPaid());
        $this->assertSame(70.0, $order->getBaseTotalPaid());
    }
}
