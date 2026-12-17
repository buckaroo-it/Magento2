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

namespace Buckaroo\Magento2\Test\Unit\Model\Service;

use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter as SdkAdapter;
use Buckaroo\Magento2\Model\Service\CancelOrder;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Service\Order\OrderCommentHistoryService;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CancelOrderTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool|null}>
     */
    public static function storedEnvironmentProvider(): array
    {
        return [
            'stored live'        => [[TransactionMode::ORDER_TRANSACTION_MODE => 'live'], false],
            'stored test'        => [[TransactionMode::ORDER_TRANSACTION_MODE => 'test'], true],
            'only the test flag' => [['buckaroo_payment_in_test_mode' => true], true],
            'nothing stored'     => [[], null],
        ];
    }

    /**
     * The previous order's status is looked up in the environment it was paid in
     *
     * @param array     $information
     * @param bool|null $expectedWasTest
     */
    #[DataProvider('storedEnvironmentProvider')]
    public function testPreviousOrderIsLookedUpInItsStoredEnvironment(array $information, ?bool $expectedWasTest): void
    {
        $information += ['buckaroo_original_transaction_key' => 'C4A0B4E2B1E54A6B9F3D2B1A0C9D8E7F'];
        $previousPayment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation', 'getMethod', 'getLastTransId'])
            ->getMock();
        $previousPayment->method('getAdditionalInformation')->willReturnCallback(
            static fn ($key = null) => $key === null ? $information : ($information[$key] ?? null)
        );
        $previousPayment->method('getMethod')->willReturn('buckaroo_magento2_ideal');

        $previousOrder = $this->createMock(Order::class);
        $previousOrder->method('getState')->willReturn(Order::STATE_NEW);
        $previousOrder->method('getId')->willReturn('12');
        $previousOrder->method('getStoreId')->willReturn('1');
        $previousOrder->method('getPayment')->willReturn($previousPayment);

        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->with(12)->willReturn($previousOrder);

        // Paid: the order is left for its push, nothing is cancelled
        $status = $this->createMock(TransactionResponse::class);
        $status->method('getStatusCode')->willReturn(190);
        $adapter = $this->createMock(SdkAdapter::class);
        $adapter->expects($this->once())
            ->method('getTransactionStatus')
            ->with('ideal', 1, 'C4A0B4E2B1E54A6B9F3D2B1A0C9D8E7F', $this->identicalTo($expectedWasTest))
            ->willReturn($status);

        $logger = $this->createMock(BuckarooLoggerInterface::class);
        $logger->expects($this->never())->method('addError');
        $comments = $this->createMock(OrderCommentHistoryService::class);
        $comments->expects($this->never())->method('add');

        $service = new CancelOrder($repository, $this->createMock(OrderManagementInterface::class), $logger, $comments);
        (new \ReflectionProperty(CancelOrder::class, 'sdkAdapter'))->setValue($service, $adapter);

        $currentPayment = $this->createMock(Payment::class);
        $currentPayment->method('getAdditionalInformation')->with('buckaroo_cancel_order_id')->willReturn('12');
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($currentPayment);

        $service->cancelPreviousPendingOrder($paymentDO);
    }
}
