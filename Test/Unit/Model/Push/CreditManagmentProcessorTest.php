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

    private const PAID = 'Payment Push Status: Credit Management invoice with a total amount of €10.00 has been paid';

    /**
     * A paid Credit Management invoice that does not settle the order is held for review; one that does
     * keeps the order state the invoice left it in. Either way the invoice is created for the original
     * transaction and the amount of the Credit Management invoice.
     *
     * @param bool   $fraudDetected
     * @param string $expectedState
     * @param string $expectedStatus
     * @param string $expectedMessage
     */
    #[DataProvider('paidInvoiceProvider')]
    public function testAPaidInvoiceThatDoesNotSettleTheOrderIsHeldForReview(
        bool $fraudDetected,
        string $expectedState,
        string $expectedStatus,
        string $expectedMessage
    ): void {
        $pushRequest = $this->createPushRequest('true');
        $orderRequestService = $this->getFakeMock(OrderRequestService::class)->getMock();
        $orderRequestService->expects($this->once())
            ->method('updateOrderStatus')
            ->with($expectedState, $expectedStatus, $expectedMessage);

        $instance = $this->createInstance($fraudDetected, $pushRequest, $orderRequestService);
        $instance->expects($this->once())->method('saveInvoice')->willReturn(true);

        $this->assertTrue($this->invoke('updateCm3InvoiceStatus', $instance));
        $this->assertSame('ORIGINAL_KEY', $pushRequest->getTransactions());
        $this->assertSame('10.00', $pushRequest->getAmount());
    }

    public static function paidInvoiceProvider(): array
    {
        return [
            'does not settle the order' => [
                true,
                Order::STATE_PAYMENT_REVIEW,
                Order::STATUS_FRAUD,
                self::PAID . '<br/>The received amount of €10.00 does not settle the order. The order is held for review.',
            ],
            'settles the order' => [false, Order::STATE_PROCESSING, 'processing', self::PAID],
        ];
    }

    public function testAnInvoiceThatIsNotPaidYetOnlyRecordsItsStatus(): void
    {
        $orderRequestService = $this->getFakeMock(OrderRequestService::class)->getMock();
        $orderRequestService->expects($this->once())
            ->method('updateOrderStatus')
            ->with(Order::STATE_PROCESSING, 'processing', 'Payment Push Status: Waiting on consumer action');

        $instance = $this->createInstance(false, $this->createPushRequest('false'), $orderRequestService);
        $instance->expects($this->never())->method('saveInvoice');

        $this->assertTrue($this->invoke('updateCm3InvoiceStatus', $instance));
    }

    public function testAFailedInvoiceStopsTheUpdate(): void
    {
        $orderRequestService = $this->getFakeMock(OrderRequestService::class)->getMock();
        $orderRequestService->expects($this->never())->method('updateOrderStatus');

        $instance = $this->createInstance(true, $this->createPushRequest('true'), $orderRequestService);
        $instance->method('saveInvoice')->willReturn(false);

        $this->assertFalse($this->invoke('updateCm3InvoiceStatus', $instance));
    }

    /**
     * @param string $isPaid
     *
     * @return HttppostPushRequest
     */
    private function createPushRequest(string $isPaid): HttppostPushRequest
    {
        return new HttppostPushRequest(
            ['brq_ispaid' => $isPaid, 'brq_amountdebit' => '10.00'],
            $this->getFakeMock(ValidatorPush::class)->getMock()
        );
    }

    /**
     * @param bool                $fraudDetected
     * @param HttppostPushRequest $pushRequest
     * @param OrderRequestService $orderRequestService
     *
     * @return CreditManagmentProcessor|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createInstance(bool $fraudDetected, HttppostPushRequest $pushRequest, $orderRequestService)
    {
        $payment = $this->getFakeMock(Payment::class)
            ->onlyMethods(['getIsFraudDetected', 'getAdditionalInformation'])
            ->getMock();
        $payment->method('getIsFraudDetected')->willReturn($fraudDetected);
        $payment->method('getAdditionalInformation')->willReturnMap([
            ['buckaroo_original_transaction_key', 'ORIGINAL_KEY'],
        ]);

        $order = $this->getFakeMock(Order::class)
            ->onlyMethods(['canInvoice', 'hasInvoices', 'getPayment', 'getState', 'getStatus', 'getIncrementId'])
            ->getMock();
        $order->method('canInvoice')->willReturn(true);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getIncrementId')->willReturn('300000001');

        $instance = $this->getFakeMock($this->instanceClass)
            ->onlyMethods(['saveInvoice', 'formatCommentAmount'])
            ->getMock();
        $instance->method('formatCommentAmount')->willReturn('€10.00');

        $this->setProperty('logger', $this->getFakeMock(BuckarooLoggerInterface::class)->getMock(), $instance);
        $this->setProperty('order', $order, $instance);
        $this->setProperty('payment', $payment, $instance);
        $this->setProperty('pushRequest', $pushRequest, $instance);
        $this->setProperty('orderRequestService', $orderRequestService, $instance);

        return $instance;
    }
}
