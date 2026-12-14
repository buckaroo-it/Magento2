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

namespace Buckaroo\Magento2\Test\Unit\Model\Push;

use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Push\CreditManagmentProcessor;
use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Model\Validator\Push as ValidatorPush;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;

class CreditManagmentProcessorTest extends \Buckaroo\Magento2\Test\BaseTest
{
    protected $instanceClass = CreditManagmentProcessor::class;

    /**
     * A paid Credit Management invoice that does not settle the order is held for review; one that does
     * keeps the order state the invoice left it in.
     *
     * @param bool   $fraudDetected
     * @param string $expectedState
     */
    #[DataProvider('paidInvoiceProvider')]
    public function testAPaidInvoiceThatDoesNotSettleTheOrderIsHeldForReview(
        bool $fraudDetected,
        string $expectedState
    ): void {
        $payment = $this->getFakeMock(Payment::class)
            ->onlyMethods(['getIsFraudDetected', 'getAdditionalInformation'])
            ->getMock();
        $payment->method('getIsFraudDetected')->willReturn($fraudDetected);
        $payment->method('getAdditionalInformation')->willReturn('ORIGINAL_KEY');

        $order = $this->getFakeMock(Order::class)
            ->onlyMethods(['canInvoice', 'hasInvoices', 'getPayment', 'getState', 'getStatus', 'getIncrementId'])
            ->getMock();
        $order->method('canInvoice')->willReturn(true);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getIncrementId')->willReturn('300000001');

        $pushRequest = new HttppostPushRequest(
            ['brq_ispaid' => 'true', 'brq_amountdebit' => '10.00'],
            $this->getFakeMock(ValidatorPush::class)->getMock()
        );

        $orderRequestService = $this->getFakeMock(OrderRequestService::class)->getMock();
        $orderRequestService->expects($this->once())
            ->method('updateOrderStatus')
            ->with($expectedState, $this->anything(), $this->anything());

        $instance = $this->getFakeMock($this->instanceClass)
            ->onlyMethods(['saveInvoice', 'formatCommentAmount'])
            ->getMock();
        $instance->method('saveInvoice')->willReturn(true);
        $instance->method('formatCommentAmount')->willReturn('€10.00');

        $this->setProperty('logger', $this->getFakeMock(BuckarooLoggerInterface::class)->getMock(), $instance);
        $this->setProperty('order', $order, $instance);
        $this->setProperty('payment', $payment, $instance);
        $this->setProperty('pushRequest', $pushRequest, $instance);
        $this->setProperty('orderRequestService', $orderRequestService, $instance);

        $this->assertTrue($this->invoke('updateCm3InvoiceStatus', $instance));
    }

    public static function paidInvoiceProvider(): array
    {
        return [
            'does not settle the order' => [true, Order::STATE_PAYMENT_REVIEW],
            'settles the order'         => [false, Order::STATE_PROCESSING],
        ];
    }
}
