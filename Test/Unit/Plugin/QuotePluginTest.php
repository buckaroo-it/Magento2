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

namespace Buckaroo\Magento2\Test\Unit\Plugin;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Plugin\QuotePlugin;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

/**
 * The cart under test has id 7. Part-payments are given as [reserved order number => carts that made them].
 */
class QuotePluginTest extends TestCase
{
    /** @var int */
    private $reservations = 0;

    public function testCartWithItsOwnPartPaymentsKeepsItsNumber(): void
    {
        $quote = $this->reserve('300000001', ['300000001' => 7], ['300000002']);

        $this->assertSame('300000001', $quote->getReservedOrderId());
        $this->assertSame(0, $this->reservations);
    }

    public function testCartKeepsTheNumberItPaidUnderWhenAnotherCartPaidUnderItToo(): void
    {
        $quote = $this->reserve('300000001', ['300000001' => [8, 7]], ['300000002']);

        $this->assertSame('300000001', $quote->getReservedOrderId());
        $this->assertSame(0, $this->reservations);
    }

    public function testNumberWithPartPaymentsOfAnotherCartIsReplaced(): void
    {
        $quote = $this->reserve('300000001', ['300000001' => 8], ['300000002']);

        $this->assertSame('300000002', $quote->getReservedOrderId());
        $this->assertSame(3, $this->reservations);
    }

    public function testNewNumberWithPartPaymentsOfAnotherCartIsReplaced(): void
    {
        $quote = $this->reserve(null, ['300000001' => 8, '300000002' => 9], ['300000001', '300000002', '300000003']);

        $this->assertSame('300000003', $quote->getReservedOrderId());
        $this->assertSame(4, $this->reservations);
    }

    /**
     * Magento does not check a new number against the orders, only one the cart already has
     */
    public function testNewNumberOfAnExistingOrderIsReplaced(): void
    {
        $quote = $this->reserve(null, [], ['300000001', '300000002', '300000003'], ['300000001', '300000002']);

        $this->assertSame('300000003', $quote->getReservedOrderId());
    }

    public function testNumberWithoutPartPaymentsIsLeftToMagento(): void
    {
        $quote = $this->reserve('300000001', [], ['300000001']);

        $this->assertSame('300000001', $quote->getReservedOrderId());
        $this->assertSame(1, $this->reservations);
    }

    public function testSecondChanceNumberIsKept(): void
    {
        $quote = $this->reserve('300000001-1', [], ['300000002']);

        $this->assertSame('300000001-1', $quote->getReservedOrderId());
        $this->assertSame(0, $this->reservations);
    }

    public function testSecondChanceNumberWithPartPaymentsOfAnotherCartIsReplaced(): void
    {
        $quote = $this->reserve('300000001-1', ['300000001-1' => 8], ['300000002']);

        $this->assertSame('300000002', $quote->getReservedOrderId());
    }

    public function testNoNumberIsReservedWhenEveryNewOneIsTaken(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The order number could not be reserved. Please try again.');

        try {
            $this->reserve('300000001', ['300000001' => 8], array_fill(0, 50, '300000001'));
        } finally {
            $this->assertSame(10, $this->reservations);
        }
    }

    /**
     * @param string|null $reservedOrderId The number the cart has
     * @param array       $carts           The cart per number that has part-payments
     * @param string[]    $newNumbers      The numbers Magento reserves, in order
     * @param string[]    $orders          The numbers that orders have
     */
    private function reserve(?string $reservedOrderId, array $carts, array $newNumbers, array $orders = []): Quote
    {
        $groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $groupTransaction->method('isGroupTransaction')->willReturnCallback(
            static fn($orderId, ?int $quoteId = null): bool => in_array($quoteId, (array)($carts[$orderId] ?? []), true)
        );
        $groupTransaction->method('hasPartPaymentsOfAnotherCart')->willReturnCallback(
            static fn(string $orderId, int $quoteId): bool => array_diff((array)($carts[$orderId] ?? []), [$quoteId]) !== []
        );

        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods(['getId'])->getMock();
        $quote->method('getId')->willReturn('7');
        $quote->setReservedOrderId($reservedOrderId);

        $result = (new QuotePlugin($groupTransaction))->aroundReserveOrderId(
            $quote,
            function () use ($quote, &$newNumbers, $orders) {
                $this->reservations++;
                // Like Magento: a cart that has a number keeps it, unless an order has that number
                $current = $quote->getReservedOrderId();
                if (!$current || in_array($current, $orders, true)) {
                    $quote->setReservedOrderId(array_shift($newNumbers));
                }

                return $quote;
            }
        );
        $this->assertSame($quote, $result);

        return $quote;
    }
}
