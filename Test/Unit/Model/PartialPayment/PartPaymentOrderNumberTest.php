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

namespace Buckaroo\Magento2\Test\Unit\Model\PartialPayment;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\Giftcard\Request\Giftcard;
use Buckaroo\Magento2\Model\PartialPayment\RequestBodyBuilder;
use Buckaroo\Magento2\Model\Voucher\ApplyVoucherRequest;
use Magento\Framework\App\Request\Http;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every request for a part-payment checks the reserved order number of the cart first: Magento replaces a
 * number an order already has, and the plugin one that has part-payments of another cart.
 */
class PartPaymentOrderNumberTest extends TestCase
{
    #[DataProvider('numberProvider')]
    public function testOrderNumberIsCheckedBeforeAPartPayment(
        string $requestClass,
        ?string $current,
        array $afterReserve,
        string $expected,
        bool $saved
    ): void {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['reserveOrderId', 'getId'])
            ->getMock();
        $quote->method('getId')->willReturn('7');
        $quote->setReservedOrderId($current);
        $quote->expects($this->exactly(count($afterReserve)))->method('reserveOrderId')->willReturnCallback(
            static function () use ($quote, &$afterReserve) {
                return $quote->setReservedOrderId(array_shift($afterReserve));
            }
        );
        $cartRepository = $this->createMock(CartRepositoryInterface::class);
        $cartRepository->expects($saved ? $this->once() : $this->never())->method('save')->with($quote);

        $this->assertSame($expected, $this->getIncrementId($requestClass, $quote, $cartRepository));
    }

    public static function numberProvider(): array
    {
        $cases = [];
        foreach ([RequestBodyBuilder::class, Giftcard::class, ApplyVoucherRequest::class] as $class) {
            $name = substr($class, strrpos($class, '\\') + 1);
            $cases += [
                "$name: number is kept"          => [$class, '1', ['1'], '1', false],
                "$name: number is replaced"      => [$class, '1', ['2'], '2', true],
                "$name: new number"              => [$class, null, ['1', '1'], '1', true],
                "$name: new number is replaced"  => [$class, null, ['1', '2'], '2', true],
            ];
        }

        return $cases;
    }

    /**
     * The rest is only added to a payment group of this cart
     */
    public function testOriginalTransactionKeyIsThatOfTheCart(): void
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['reserveOrderId', 'getId', 'getCurrency', 'getStoreId'])
            ->getMock();
        $quote->method('getId')->willReturn('7');
        $quote->setReservedOrderId('300000001');
        $groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $groupTransaction->expects($this->once())
            ->method('getGroupTransactionOriginalTransactionKey')
            ->with('300000001', 7)
            ->willReturn('GROUP1');

        $builder = (new ObjectManager($this))->getObject(
            RequestBodyBuilder::class,
            ['groupTransaction' => $groupTransaction, 'httpRequest' => $this->createMock(Http::class)]
        );
        $body = $builder->build($quote, 'vvvgiftcard');

        $this->assertSame('GROUP1', $body['originalTransactionKey']);
        $this->assertSame('300000001', $body['invoice']);
    }

    private function getIncrementId(string $class, Quote $quote, CartRepositoryInterface $cartRepository): string
    {
        $request = (new ObjectManager($this))->getObject($class, ['cartRepository' => $cartRepository]);
        if ($request instanceof RequestBodyBuilder) {
            return (new \ReflectionMethod($request, 'getIncrementId'))->invoke($request, $quote);
        }

        return $request->setQuote($quote)->getIncrementId();
    }
}
