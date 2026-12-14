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

namespace Buckaroo\Magento2\Test\Unit\Model\Validator;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;

class TransactionModeTest extends \Buckaroo\Magento2\Test\BaseTest
{
    protected $instanceClass = TransactionMode::class;

    /**
     * @param string|null $storedMode
     * @param bool        $requestIsTest
     * @param bool        $expected
     */
    #[DataProvider('modeProvider')]
    public function testMatchesOrder(?string $storedMode, bool $requestIsTest, bool $expected): void
    {
        $payment = $this->getFakeMock(Payment::class)->onlyMethods(['getAdditionalInformation'])->getMock();
        $payment->method('getAdditionalInformation')
            ->with(TransactionMode::ORDER_TRANSACTION_MODE)
            ->willReturn($storedMode);

        $order = $this->getFakeMock(Order::class)->onlyMethods(['getPayment'])->getMock();
        $order->method('getPayment')->willReturn($payment);

        $request = $this->getFakeMock(PushRequestInterface::class)->getMock();
        $request->method('isTest')->willReturn($requestIsTest);

        $this->assertSame($expected, $this->getInstance()->matchesOrder($order, $request));
    }

    public static function modeProvider(): array
    {
        return [
            'test request, live order'      => [TransactionMode::MODE_LIVE, true, false],
            'live request, live order'      => [TransactionMode::MODE_LIVE, false, true],
            'test request, test order'      => [TransactionMode::MODE_TEST, true, true],
            'live request, test order'      => [TransactionMode::MODE_TEST, false, true],
            'test request, mode not stored' => [null, true, true],
            'live request, mode not stored' => [null, false, true],
        ];
    }

    public function testOrderWithoutPaymentIsNotRefused(): void
    {
        $order = $this->getFakeMock(Order::class)->onlyMethods(['getPayment'])->getMock();
        $order->method('getPayment')->willReturn(null);

        $request = $this->getFakeMock(PushRequestInterface::class)->getMock();
        $request->method('isTest')->willReturn(true);

        $this->assertTrue($this->getInstance()->matchesOrder($order, $request));
    }
}
