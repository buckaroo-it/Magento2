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

use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AddInTestModeMessageTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function storedModeProvider(): array
    {
        return [
            'stored test'                    => [[TransactionMode::ORDER_TRANSACTION_MODE => 'test'], true],
            'stored live wins over the flag' => [[
                TransactionMode::ORDER_TRANSACTION_MODE      => 'live',
                AddInTestModeMessage::PAYMENT_IN_TEST_MODE => true,
            ], false],
            'only the test flag'             => [[AddInTestModeMessage::PAYMENT_IN_TEST_MODE => true], true],
            'nothing stored'                 => [[], false],
        ];
    }

    #[DataProvider('storedModeProvider')]
    public function testWarningFollowsTheStoredEnvironment(array $information, bool $expectWarning): void
    {
        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation'])
            ->getMock();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn($key = null) => $key === null ? $information : ($information[$key] ?? null)
        );
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);

        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($expectWarning ? $this->once() : $this->never())
            ->method('addWarningMessage')
            ->with(__('The payment for this order was made in test mode'));

        $this->createObserver($messageManager, $order)->execute(new Observer());
    }

    public function testOrderWithoutPaymentGetsNoWarning(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn(null);
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($this->never())->method('addWarningMessage');

        $this->createObserver($messageManager, $order)->execute(new Observer());
    }

    public function testMissingOrderIdThrows(): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('order_id')->willReturn(null);

        $observer = new AddInTestModeMessage(
            $this->createMock(ManagerInterface::class),
            $request,
            $this->createMock(OrderRepositoryInterface::class)
        );

        $this->expectException(NotFoundException::class);
        $observer->execute(new Observer());
    }

    private function createObserver(ManagerInterface $messageManager, OrderInterface $order): AddInTestModeMessage
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('order_id')->willReturn('42');
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->with(42)->willReturn($order);

        return new AddInTestModeMessage($messageManager, $request, $repository);
    }
}
