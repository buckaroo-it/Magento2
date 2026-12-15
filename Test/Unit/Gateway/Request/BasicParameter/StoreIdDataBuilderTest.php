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

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request\BasicParameter;

use Buckaroo\Magento2\Gateway\Data\Order\OrderAdapter;
use Buckaroo\Magento2\Gateway\Request\BasicParameter\StoreIdDataBuilder;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A refund, capture or cancel goes to the environment the order was paid in, also when the payment
 * method has been switched to another mode since.
 */
class StoreIdDataBuilderTest extends TestCase
{
    /**
     * @param array     $additionalInformation
     * @param bool|null $expected
     */
    #[DataProvider('modeProvider')]
    public function testBuildPassesTheEnvironmentOfTheOriginalTransaction(
        array $additionalInformation,
        ?bool $expected
    ): void {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')
            ->willReturnCallback(fn ($key) => $additionalInformation[$key] ?? null);

        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn('3');

        $orderAdapter = $this->createMock(OrderAdapter::class);
        $orderAdapter->method('getOrder')->willReturn($order);

        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);
        $paymentDO->method('getOrder')->willReturn($orderAdapter);

        $this->assertSame(
            ['orderStoreId' => 3, AddInTestModeMessage::PAYMENT_IN_TEST_MODE => $expected],
            (new StoreIdDataBuilder())->build(['payment' => $paymentDO])
        );
    }

    public function testBuildUsesTheGivenTransactionMode(): void
    {
        $payment = $this->createMock(Payment::class);
        $transactionMode = $this->createMock(TransactionMode::class);
        $transactionMode->expects($this->once())->method('wasTest')->with($payment)->willReturn(false);

        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn('1');
        $orderAdapter = $this->createMock(OrderAdapter::class);
        $orderAdapter->method('getOrder')->willReturn($order);
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);
        $paymentDO->method('getOrder')->willReturn($orderAdapter);

        $result = (new StoreIdDataBuilder($transactionMode))->build(['payment' => $paymentDO]);

        $this->assertFalse($result[AddInTestModeMessage::PAYMENT_IN_TEST_MODE]);
    }

    public static function modeProvider(): array
    {
        $mode = TransactionMode::ORDER_TRANSACTION_MODE;
        $flag = AddInTestModeMessage::PAYMENT_IN_TEST_MODE;

        return [
            'live order'                         => [[$mode => TransactionMode::MODE_LIVE], false],
            'test order'                         => [[$mode => TransactionMode::MODE_TEST, $flag => true], true],
            'test order without the flag'        => [[$mode => TransactionMode::MODE_TEST], true],
            'live order with an old test flag'   => [[$mode => TransactionMode::MODE_LIVE, $flag => true], false],
            'older test order, flag only'        => [[$flag => true], true],
            'older live order, nothing recorded' => [[], null],
            'unknown stored mode, flag only'     => [[$mode => 'other', $flag => true], true],
            'flag stored as false'               => [[$flag => false], null],
        ];
    }
}
