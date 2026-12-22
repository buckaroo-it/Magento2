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

namespace Buckaroo\Magento2\Test\Unit\Model\Giftcard\Response;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\Giftcard\Response\Giftcard;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

class GiftcardCartTest extends TestCase
{
    public function testPartPaymentIsStoredAndReadForTheCartThatMadeIt(): void
    {
        $data = ['Key' => 'KEY1', 'Invoice' => '300000001'];
        $response = $this->createMock(TransactionResponse::class);
        $response->method('isSuccess')->willReturn(true);
        $response->method('data')->willReturn($data);

        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods(['getId'])->getMock();
        $quote->method('getId')->willReturn('7');
        $quote->setReservedOrderId('300000001');

        $groupTransaction = $this->createMock(PaymentGroupTransaction::class);
        $groupTransaction->expects($this->once())->method('saveGroupTransaction')->with($data, 7);
        $groupTransaction->method('getGroupTransactionAmount')->with('300000001', 7)->willReturn(10.0);

        $giftcard = (new ObjectManager($this))->getObject(Giftcard::class, ['groupTransaction' => $groupTransaction]);
        $giftcard->set($response, $quote);

        $this->assertSame(10.0, $giftcard->getAlreadyPaid());
    }
}
