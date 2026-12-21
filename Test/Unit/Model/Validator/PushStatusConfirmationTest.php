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

use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Model\RequestPush\JsonPushRequest;
use Buckaroo\Magento2\Model\Validator\Push as ValidatorPush;
use Buckaroo\Magento2\Model\Validator\PushStatusConfirmation;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PushStatusConfirmationTest extends TestCase
{
    /** @var bool|null Test mode flag stored on the payment */
    private $storedTestMode = true;

    private const KEY = 'E213D80EA4D342EF9F8D9D11023614A0';

    /** @var BuckarooAdapter&MockObject */
    private $adapter;

    protected function setUp(): void
    {
        $this->adapter = $this->createMock(BuckarooAdapter::class);
    }

    public function testConfirmsSuccessPushThatBuckarooReportsAsPaid(): void
    {
        $this->adapter->expects($this->once())
            ->method('getTransactionStatus')
            ->with('giftcards', 1, self::KEY, true)
            ->willReturn($this->buckarooStatus(190, '300001011', '40.05', 'EUR'));

        $this->assertTrue($this->confirms($this->formPush()));
    }

    public function testRejectsSuccessPushWhenBuckarooReportsTheTransactionCancelled(): void
    {
        $this->adapter->method('getTransactionStatus')->willReturn($this->buckarooStatus(890, '300001011', '40.05', 'EUR'));

        $this->assertFalse($this->confirms($this->formPush()));
    }

    #[DataProvider('mismatchProvider')]
    public function testRejectsSuccessPushThatDiffersFromBuckaroo(string $invoice, string $amount, string $currency): void
    {
        $this->adapter->method('getTransactionStatus')->willReturn($this->buckarooStatus(190, $invoice, $amount, $currency));

        $this->assertFalse($this->confirms($this->formPush()));
    }

    public static function mismatchProvider(): array
    {
        return [
            'other invoice'  => ['300001012', '40.05', 'EUR'],
            'other amount'   => ['300001011', '0.01', 'EUR'],
            'other currency' => ['300001011', '40.05', 'USD'],
        ];
    }

    public function testRejectsSuccessPushWhenTheLookupFails(): void
    {
        $this->adapter->method('getTransactionStatus')->willThrowException(new \RuntimeException('timeout'));

        $this->assertFalse($this->confirms($this->formPush()));
    }

    public function testRejectsSuccessPushWithoutTransactionKey(): void
    {
        $this->adapter->expects($this->never())->method('getTransactionStatus');

        $this->assertFalse($this->confirms($this->formPush(['brq_transactions' => ''])));
    }

    public function testRejectsPushWhoseStatusIsNotOnlyDigits(): void
    {
        $this->adapter->expects($this->never())->method('getTransactionStatus');

        $this->assertFalse($this->confirms($this->formPush(['brq_statuscode' => '190brq_test=true'])));
    }

    public function testDoesNotLookUpPushesThatDoNotReportPayment(): void
    {
        $this->adapter->expects($this->never())->method('getTransactionStatus');

        $this->assertTrue($this->confirms($this->formPush(['brq_statuscode' => '890'])));
        $this->assertTrue($this->confirms($this->formPush(['brq_amount_credit' => '40.05'])));
    }

    public function testDoesNotLookUpPushesWithoutStatusCode(): void
    {
        $this->adapter->expects($this->never())->method('getTransactionStatus');

        $push = $this->formPush(['brq_invoicekey' => 'INVOICE-KEY', 'brq_schemekey' => 'SCHEME-KEY']);
        $data = $push->getData();
        unset($data['brq_statuscode']);

        $this->assertTrue($this->confirms(new HttppostPushRequest($data, $this->createMock(ValidatorPush::class))));
    }

    public function testDoesNotLookUpDataRequestPushes(): void
    {
        $this->adapter->expects($this->never())->method('getTransactionStatus');

        $this->assertTrue($this->confirms($this->formPush([
            'brq_transactions' => null,
            'brq_datarequest'  => 'DATAREQUEST-KEY',
        ])));
    }

    public function testLooksUpALivePaymentInLiveMode(): void
    {
        $this->storedTestMode = false;
        $this->adapter->expects($this->once())
            ->method('getTransactionStatus')
            ->with('giftcards', 1, self::KEY, false)
            ->willReturn($this->buckarooStatus(190, '300001011', '40.05', 'EUR'));

        $this->assertTrue($this->confirms($this->formPush()));
    }

    public function testDoesNotLookUpJsonPushes(): void
    {
        $this->adapter->expects($this->never())->method('getTransactionStatus');

        $this->assertTrue($this->confirms($this->createMock(JsonPushRequest::class)));
    }

    private function confirms($request): bool
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('buckaroo_magento2_giftcards');
        $payment->method('getAdditionalInformation')->willReturnMap([
            [AddInTestModeMessage::PAYMENT_IN_TEST_MODE, $this->storedTestMode],
        ]);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('300001011');

        return (new PushStatusConfirmation(
            $this->adapter,
            $this->createMock(BuckarooLoggerInterface::class)
        ))->confirms($order, $request);
    }

    private function formPush(array $override = []): HttppostPushRequest
    {
        return new HttppostPushRequest(
            array_merge([
                'brq_amount'        => '40.05',
                'brq_currency'      => 'EUR',
                'brq_invoicenumber' => '300001011',
                'brq_statuscode'    => '190',
                'brq_transactions'  => self::KEY,
            ], $override),
            $this->createMock(ValidatorPush::class)
        );
    }

    private function buckarooStatus(int $code, string $invoice, string $amount, string $currency): TransactionResponse
    {
        return new TransactionResponse(null, [
            'Key'         => self::KEY,
            'Status'      => ['Code' => ['Code' => $code]],
            'Invoice'     => $invoice,
            'AmountDebit' => $amount,
            'Currency'    => $currency,
        ]);
    }
}
