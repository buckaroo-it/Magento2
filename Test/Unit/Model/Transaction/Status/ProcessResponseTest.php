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

namespace Buckaroo\Magento2\Test\Unit\Model\Transaction\Status;

use Buckaroo\Magento2\Model\ConfigProvider\Factory as ConfigFactory;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Ideal;
use Buckaroo\Magento2\Model\OrderStatusFactory;
use Buckaroo\Magento2\Model\Transaction\Status\ProcessResponse;
use Buckaroo\Magento2\Model\Transaction\Status\Response;
use Magento\Checkout\Model\Session;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProcessResponseTest extends TestCase
{
    /**
     * @var Order&MockObject
     */
    private $order;

    /**
     * @var Session&MockObject
     */
    private $session;

    /**
     * @var ProcessResponse
     */
    private $processResponse;

    protected function setUp(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('buckaroo_magento2_ideal');

        $this->order = $this->createMock(Order::class);
        $this->order->method('getPayment')->willReturn($payment);
        $this->order->method('getIncrementId')->willReturn('100000001');

        $this->session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['restoreQuote', '__call'])
            ->getMock();

        $configFactory = $this->createMock(ConfigFactory::class);
        $configFactory->method('get')->willReturn($this->createMock(Ideal::class));

        $this->processResponse = new ProcessResponse(
            $this->createMock(OrderStatusFactory::class),
            $configFactory,
            $this->session
        );
    }

    /**
     * @dataProvider failedStatusCodes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedStatusCodes')]
    public function testAFailedStatusRestoresTheCartAndLeavesTheOrderToTheOrderService(int $statusCode): void
    {
        $this->order->expects($this->never())->method('cancel');
        $this->order->expects($this->never())->method('registerCancellation');
        $this->session->expects($this->once())
            ->method('__call')
            ->with('setLastRealOrderId', ['100000001'])
            ->willReturnSelf();
        $this->session->expects($this->once())->method('restoreQuote')->willReturn(true);

        $this->assertSame(
            ['payment_status' => 'failed', 'status_code' => $statusCode],
            $this->process($statusCode)
        );
    }

    public static function failedStatusCodes(): array
    {
        return [
            'failed'                => [Response::STATUSCODE_FAILED],
            'validation failure'    => [Response::STATUSCODE_VALIDATION_FAILURE],
            'technical error'       => [Response::STATUSCODE_TECHNICAL_ERROR],
            'rejected'              => [Response::STATUSCODE_REJECTED],
            'cancelled by user'     => [Response::STATUSCODE_CANCELLED_BY_USER],
            'cancelled by merchant' => [Response::STATUSCODE_CANCELLED_BY_MERCHANT],
        ];
    }

    public function testAPendingStatusChangesNothing(): void
    {
        $this->order->expects($this->never())->method('cancel');
        $this->session->expects($this->never())->method('restoreQuote');

        $this->assertSame(
            ['payment_status' => 'processing', 'status_code' => Response::STATUSCODE_PENDING_PROCESSING],
            $this->process(Response::STATUSCODE_PENDING_PROCESSING)
        );
    }

    private function process(int $statusCode)
    {
        return $this->processResponse->process(
            new Response(['Status' => ['Code' => ['Code' => $statusCode]]]),
            $this->order
        );
    }
}
