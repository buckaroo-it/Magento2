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


use PHPUnit\Framework\Attributes\DataProvider;
use Buckaroo\Magento2\Gateway\Request\BasicParameter\PaymentMethodDataBuilder;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Test\Unit\Gateway\Request\AbstractDataBuilderTest;

class PaymentMethodDataBuilderTest extends AbstractDataBuilderTest
{
    /**
     * @var PaymentMethodDataBuilder
     */
    private $paymentMethodDataBuilder;

    /**
     * @var PaymentGroupTransaction|\PHPUnit\Framework\MockObject\MockObject
     */
    private $paymentGroupTransaction;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->paymentGroupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $this->paymentMethodDataBuilder = new PaymentMethodDataBuilder($this->paymentGroupTransaction);
    }

    /**
     *
     * @param string $payment_method
     * @param string $expectedResult
     */
    #[DataProvider('buildDataProvider')]
    public function testBuild(string $payment_method, string $expectedResult): void
    {
        $this->paymentMethodInstanceMock->method('getCode')->willReturn($payment_method);

        $result = $this->paymentMethodDataBuilder->build(['payment' => $this->getPaymentDOMock()]);
        $this->assertEquals(['payment_method' => $expectedResult], $result);
    }

    /**
     * A giftcards order that its cart paid with one other method is refunded on that method
     */
    #[DataProvider('partPaymentsProvider')]
    public function testAGiftcardsOrderWithoutPartPaymentsUsesTheMethodItWasPaidWith(array $items, string $expected): void
    {
        $this->paymentMethodInstanceMock->method('getCode')->willReturn('buckaroo_magento2_giftcards');
        $payment = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $payment->method('getMethodInstance')->willReturn($this->paymentMethodInstanceMock);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key) => $key === 'raw_details_info' ? [['brq_transaction_method' => 'iDEAL']] : null
        );
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getQuoteId')->willReturn('7');
        $adapter = $this->createMock(\Buckaroo\Magento2\Gateway\Data\Order\OrderAdapter::class);
        $adapter->method('getOrder')->willReturn($order);
        $adapter->method('getOrderIncrementId')->willReturn('300000001');
        $paymentDO = $this->createMock(\Magento\Payment\Gateway\Data\PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);
        $paymentDO->method('getOrder')->willReturn($adapter);
        $this->paymentGroupTransaction->expects($this->once())->method('getItemsOfOrder')
            ->with('300000001', 7)->willReturn($items);

        $this->assertSame(['payment_method' => $expected], $this->paymentMethodDataBuilder->build(['payment' => $paymentDO]));
    }

    public static function partPaymentsProvider(): array
    {
        return ['none' => [[], 'ideal'], 'a giftcard' => [[['amount' => 10.0]], 'giftcards']];
    }

    /**
     * @return array
     */
    public static function buildDataProvider(): array
    {
        return [
            [
                'payment_method' => 'buckaroo_magento2_ideal',
                'expectedResult' => 'ideal'
            ],
            [
                'payment_method' => 'buckaroo_magento2_creditcard',
                'expectedResult' => 'creditcard'
            ],
            [
                'payment_method' => 'paypal',
                'expectedResult' => 'paypal'
            ],
        ];
    }
}
