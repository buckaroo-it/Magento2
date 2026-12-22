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
use Buckaroo\Magento2\Observer\PreventMergeQuoteObserver;
use Buckaroo\Magento2\Plugin\CouponManagement;
use Buckaroo\Magento2\Plugin\QuoteCheck;
use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CouponManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A cart is locked by its own part-payments, not by those of another cart that has the same number.
 *
 * The cart under test has id 7 and number 300000001.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class PartPaymentCartGuardsTest extends TestCase
{
    #[DataProvider('cartProvider')]
    public function testCouponIsBlocked(int $paidBy, bool $locked): void
    {
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('getActive')->with(7)->willReturn($this->createQuote());
        $plugin = new CouponManagement($this->createGroupTransaction($paidBy), $repository);
        $coupons = $this->createMock(CouponManagementInterface::class);

        if ($locked) {
            $this->expectException(LocalizedException::class);
        }

        $this->assertSame([7, 'CODE'], $plugin->beforeSet($coupons, 7, 'CODE'));
    }

    #[DataProvider('cartProvider')]
    public function testCartChangeIsBlocked(int $paidBy, bool $locked): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('buckaroo_magento2_ideal');
        $quote = $this->createQuote();
        $quote->method('getPayment')->willReturn($payment);
        $cart = $this->createMock(Cart::class);
        $cart->method('getQuote')->willReturn($quote);
        $plugin = new QuoteCheck(
            $this->createMock(Session::class),
            $this->createGroupTransaction($paidBy),
            $this->createMock(ManagerInterface::class)
        );

        if ($locked) {
            $this->expectException(LocalizedException::class);
        }

        $this->assertSame([[1, 2]], $plugin->beforeAddProductsByIds($cart, [1, 2]));
    }

    #[DataProvider('cartProvider')]
    public function testItemsAreNotMergedIntoAPartlyPaidCart(int $paidBy, bool $locked): void
    {
        $item = $this->createMock(Item::class);
        $item->method('getId')->willReturn(3);
        $source = $this->createMock(Quote::class);
        $source->method('getItemsCollection')->willReturn([$item]);
        $source->expects($locked ? $this->once() : $this->never())->method('removeItem')->with(3);

        (new PreventMergeQuoteObserver($this->createGroupTransaction($paidBy)))->execute(
            new Observer(['event' => new Event(['quote' => $this->createQuote(), 'source' => $source])])
        );
    }

    public static function cartProvider(): array
    {
        return [
            'own part-payment'             => [7, true],
            'part-payment of another cart' => [8, false],
        ];
    }

    private function createGroupTransaction(int $paidBy): PaymentGroupTransaction
    {
        $paid = static fn($orderId, ?int $quoteId = null): bool => $orderId === '300000001'
            && ($quoteId === null || $quoteId === $paidBy);
        $groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $groupTransaction->method('isGroupTransaction')->willReturnCallback($paid);
        $groupTransaction->method('getAlreadyPaid')->willReturnCallback(
            static fn($orderId, ?int $quoteId = null): float => $paid($orderId, $quoteId) ? 10.0 : 0.0
        );

        return $groupTransaction;
    }

    /**
     * @return Quote&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createQuote()
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getPayment'])
            ->getMock();
        $quote->method('getId')->willReturn('7');
        $quote->setReservedOrderId('300000001');

        return $quote;
    }
}
