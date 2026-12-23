<?php
declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Model\Push;


use PHPUnit\Framework\Attributes\DataProvider;
use Buckaroo\Magento2\Model\Config\Source\InvoiceHandlingOptions;
use Magento\Sales\Model\Order;

class DefaultProcessorTest extends \Buckaroo\Magento2\Test\BaseTest
{
    protected $instanceClass = 'Buckaroo\Magento2\Model\Push\DefaultProcessor';

    private $orderRequestServiceMock;
    private $pushTransactionTypeMock;
    private $loggerMock;
    private $helperMock;
    private $transactionMock;
    private $groupTransactionMock;
    private $buckarooStatusCodeMock;
    private $orderStatusFactoryMock;
    private $configAccountMock;
    private $giftCardRefundServiceMock;
    private $uncancelServiceMock;
    private $resourceConnectionMock;
    private $giftcardCollectionMock;
    private $currencyFactoryMock;

    public function setUp(): void
    {
        parent::setUp();

        $this->orderRequestServiceMock = $this->getFakeMock('Buckaroo\Magento2\Service\Push\OrderRequestService')->getMock();
        $this->pushTransactionTypeMock = $this->getFakeMock('Buckaroo\Magento2\Model\Push\PushTransactionType')->getMock();
        $this->loggerMock = $this->getFakeMock('Buckaroo\Magento2\Logging\BuckarooLoggerInterface')->getMock();
        $this->helperMock = $this->getFakeMock('Buckaroo\Magento2\Helper\Data')->getMock();
        $this->transactionMock = $this->getFakeMock('Magento\Sales\Api\Data\TransactionInterface')->getMock();
        $this->groupTransactionMock = $this->getFakeMock('Buckaroo\Magento2\Helper\PaymentGroupTransaction')->getMock();
        $this->buckarooStatusCodeMock = $this->getFakeMock('Buckaroo\Magento2\Model\BuckarooStatusCode')->getMock();
        $this->orderStatusFactoryMock = $this->getFakeMock('Buckaroo\Magento2\Model\OrderStatusFactory')->getMock();
        $this->configAccountMock = $this->getFakeMock('Buckaroo\Magento2\Model\ConfigProvider\Account')->getMock();
        $this->giftCardRefundServiceMock = $this->getFakeMock('Buckaroo\Magento2\Model\Service\GiftCardRefundService')->getMock();
        $this->uncancelServiceMock = $this->getFakeMock('Buckaroo\Magento2\Service\Order\Uncancel')->getMock();
        $this->resourceConnectionMock = $this->getFakeMock('Magento\Framework\App\ResourceConnection')->getMock();
        $this->giftcardCollectionMock = $this->getFakeMock('Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection')->getMock();
        $this->currencyFactoryMock = $this->getFakeMock('Magento\Directory\Model\CurrencyFactory')->getMock();
    }

    public function getInstance(array $args = [])
    {
        return parent::getInstance([
            'orderRequestService' => $this->orderRequestServiceMock,
            'pushTransactionType' => $this->pushTransactionTypeMock,
            'logger' => $this->loggerMock,
            'helper' => $this->helperMock,
            'transaction' => $this->transactionMock,
            'groupTransaction' => $this->groupTransactionMock,
            'buckarooStatusCode' => $this->buckarooStatusCodeMock,
            'orderStatusFactory' => $this->orderStatusFactoryMock,
            'configAccount' => $this->configAccountMock,
            'giftCardRefundService' => $this->giftCardRefundServiceMock,
            'uncancelService' => $this->uncancelServiceMock,
            'resourceConnection' => $this->resourceConnectionMock,
            'giftcardCollection' => $this->giftcardCollectionMock,
            'currencyFactory' => $this->currencyFactoryMock,
        ] + $args);
    }

    public static function pendingPaymentEmailProvider(): array
    {
        return [
            'sends when not sent, not canceled, global config on' => [
                'emailSent' => false,
                'orderIsCanceled' => false,
                'globalConfigEnabled' => true,
                'methodOrderEmail' => null,
                'expected' => true,
            ],
            'sends via method-level order_email when global config off' => [
                'emailSent' => false,
                'orderIsCanceled' => false,
                'globalConfigEnabled' => false,
                'methodOrderEmail' => '1',
                'expected' => true,
            ],
            'skips when email already sent' => [
                'emailSent' => true,
                'orderIsCanceled' => false,
                'globalConfigEnabled' => true,
                'methodOrderEmail' => null,
                'expected' => false,
            ],
            'skips when order is canceled' => [
                'emailSent' => false,
                'orderIsCanceled' => true,
                'globalConfigEnabled' => true,
                'methodOrderEmail' => null,
                'expected' => false,
            ],
            'skips when all email configs are off' => [
                'emailSent' => false,
                'orderIsCanceled' => false,
                'globalConfigEnabled' => false,
                'methodOrderEmail' => 0,
                'expected' => false,
            ],
        ];
    }

    public static function transactionKeyProvider(): array
    {
        return [
            'same key' => ['ABC', 'ABC', false],
            'other key' => ['ABC', 'DEF', true],
            'no key in the push' => ['ABC', null, true],
            'empty key in the push' => ['ABC', '', true],
            'no stored key' => [null, 'DEF', false],
            'nothing stored, nothing sent' => [null, null, false],
        ];
    }

    #[DataProvider('transactionKeyProvider')]
    public function testHasDifferentTransactionId(?string $stored, ?string $current, bool $expected): void
    {
        $instance = $this->getInstance();
        $payment = $this->getFakeMock(Order\Payment::class)->getMock();
        $payment->method('getAdditionalInformation')
            ->with(\Buckaroo\Magento2\Model\Method\BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY)
            ->willReturn($stored);
        $this->setProperty('payment', $payment, $instance);

        $this->assertSame($expected, $this->invokeArgs('hasDifferentTransactionId', [$current], $instance));
    }

    #[DataProvider('pendingPaymentEmailProvider')]
    public function testShouldSendPendingPaymentEmail(
        bool $emailSent,
        bool $orderIsCanceled,
        bool $globalConfigEnabled,
        $methodOrderEmail,
        bool $expected
    ): void {
        $instance = $this->getInstance();

        $orderMock = $this->getFakeMock('Magento\Sales\Model\Order')->getMock();
        $orderMock->method('getEmailSent')->willReturn($emailSent);

        $storeMock = $this->getFakeMock('Magento\Store\Model\Store')->getMock();

        $methodInstanceMock = $this->getFakeMock('Magento\Payment\Model\MethodInterface')->getMock();
        $methodInstanceMock->method('getConfigData')->willReturn($methodOrderEmail);

        $this->configAccountMock->method('getOrderConfirmationEmail')->willReturn($globalConfigEnabled);

        $this->setProperty('order', $orderMock, $instance);

        $result = $this->invokeArgs(
            'shouldSendPendingPaymentEmail',
            [$orderIsCanceled, $storeMock, $methodInstanceMock],
            $instance
        );

        $this->assertSame($expected, $result);
    }

    public function testProcessPendingPaymentEmailSendsEmailForWaitingOnConsumerPush(): void
    {
        $instance = $this->getInstance();

        $storeMock = $this->getFakeMock('Magento\Store\Model\Store')->getMock();

        $orderMock = $this->getFakeMock('Magento\Sales\Model\Order')->getMock();
        $orderMock->method('getStore')->willReturn($storeMock);
        $orderMock->method('getEmailSent')->willReturn(false);
        $orderMock->method('isCanceled')->willReturn(false);
        $orderMock->method('getState')->willReturn(Order::STATE_NEW);

        $methodInstanceMock = $this->getFakeMock('Magento\Payment\Model\MethodInterface')->getMock();

        $paymentMock = $this->getFakeMock('Magento\Sales\Model\Order\Payment')->getMock();
        $paymentMock->method('getMethodInstance')->willReturn($methodInstanceMock);

        $pushRequestMock = $this->getFakeMock('Buckaroo\Magento2\Api\Data\PushRequestInterface')->getMock();
        $pushRequestMock->method('getStatusCode')->willReturn('792');

        $this->configAccountMock->method('getOrderConfirmationEmail')->willReturn(true);

        $this->orderRequestServiceMock->expects($this->once())
            ->method('sendOrderEmail')
            ->with($orderMock);

        $this->setProperty('order', $orderMock, $instance);
        $this->setProperty('payment', $paymentMock, $instance);
        $this->setProperty('pushRequest', $pushRequestMock, $instance);

        $this->invokeArgs('processPendingPaymentEmail', [], $instance);
    }

    public function testProcessPendingPaymentEmailSkipsEmailForCanceledOrder(): void
    {
        $instance = $this->getInstance();

        $storeMock = $this->getFakeMock('Magento\Store\Model\Store')->getMock();

        $orderMock = $this->getFakeMock('Magento\Sales\Model\Order')->getMock();
        $orderMock->method('getStore')->willReturn($storeMock);
        $orderMock->method('getEmailSent')->willReturn(false);
        $orderMock->method('isCanceled')->willReturn(true);
        $orderMock->method('getState')->willReturn(Order::STATE_CANCELED);

        $methodInstanceMock = $this->getFakeMock('Magento\Payment\Model\MethodInterface')->getMock();

        $paymentMock = $this->getFakeMock('Magento\Sales\Model\Order\Payment')->getMock();
        $paymentMock->method('getMethodInstance')->willReturn($methodInstanceMock);

        $pushRequestMock = $this->getFakeMock('Buckaroo\Magento2\Api\Data\PushRequestInterface')->getMock();
        $pushRequestMock->method('getStatusCode')->willReturn('792');

        $this->configAccountMock->method('getOrderConfirmationEmail')->willReturn(true);

        $this->orderRequestServiceMock->expects($this->never())
            ->method('sendOrderEmail');

        $this->setProperty('order', $orderMock, $instance);
        $this->setProperty('payment', $paymentMock, $instance);
        $this->setProperty('pushRequest', $pushRequestMock, $instance);

        $this->invokeArgs('processPendingPaymentEmail', [], $instance);
    }

    /**
     * The capture must be registered for the amount the gateway actually took. Registering the
     * order total for a smaller capture overstates total_paid and produces an order comment that
     * contradicts the amount sent.
     *
     * @param mixed $pushedAmount
     * @param bool  $isSameCurrency
     * @param bool  $isCaptureFinal
     * @param float $expected
     */
    #[DataProvider('captureNotificationAmountProvider')]
    public function testCaptureNotificationUsesTheAmountTheGatewayCaptured(
        $pushedAmount,
        bool $isSameCurrency,
        bool $isCaptureFinal,
        float $expected
    ): void {
        $instance = $this->getInstance();

        $pushRequestMock = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\PushRequestInterfaceStub::class)
            ->getMock();
        $pushRequestMock->method('getAmount')->willReturn($pushedAmount);

        $paymentMock = $this->getFakeMock('Magento\Sales\Model\Order\Payment')->getMock();
        $paymentMock->method('isSameCurrency')->willReturn($isSameCurrency);
        $paymentMock->method('isCaptureFinal')->willReturn($isCaptureFinal);

        $orderMock = $this->getFakeMock('Magento\Sales\Model\Order')->getMock();
        $orderMock->method('getGrandTotal')->willReturn(209.09);
        $orderMock->method('getBaseTotalDue')->willReturn(190.00);

        $this->setProperty('order', $orderMock, $instance);
        $this->setProperty('payment', $paymentMock, $instance);
        $this->setProperty('pushRequest', $pushRequestMock, $instance);

        $this->assertEquals($expected, $this->invokeArgs('resolveCaptureNotificationAmount', [], $instance));
    }

    public static function captureNotificationAmountProvider(): array
    {
        return [
            // A partial capture must be recorded as such, not as the full order total.
            'partial capture is recorded for what was captured' => [150.00, true, false, 150.00],
            'full capture is recorded for what was captured'    => [209.09, true, true, 209.09],
            'amount as sent in an HTTP post push'               => ['150.00', true, false, 150.00],
            // A push without a positive amount does not settle anything, whatever the order total.
            'no pushed amount settles nothing'                  => [null, true, true, 0.0],
            'empty pushed amount settles nothing'               => ['', true, true, 0.0],
            'zero pushed amount settles nothing'                => ['0', true, true, 0.0],
            'zero float pushed amount settles nothing'          => [0.0, true, false, 0.0],
            'negative pushed amount settles nothing'            => ['-10.00', true, true, 0.0],
            'non numeric pushed amount settles nothing'         => ['abc', true, true, 0.0],
            'no pushed amount, differing currency'              => [null, false, true, 0.0],
            // A differing payment currency keeps using base_total_due to avoid a fraud flag.
            'differing currency falls back to base total due'   => [150.00, false, true, 190.00],
        ];
    }

    /**
     * Only a push without a positive amount is reported as settling nothing; a positive amount is used.
     *
     * @param mixed $pushedAmount
     * @param bool  $expectNotice
     */
    #[DataProvider('noPositiveAmountNoticeProvider')]
    public function testAPushWithoutAPositiveAmountIsLogged($pushedAmount, bool $expectNotice): void
    {
        $this->loggerMock->expects($expectNotice ? $this->once() : $this->never())
            ->method('addDebug')
            ->with($this->stringContains('Push carries no positive amount'));

        $instance = $this->getInstance();

        $pushRequestMock = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\PushRequestInterfaceStub::class)
            ->getMock();
        $pushRequestMock->method('getAmount')->willReturn($pushedAmount);
        $pushRequestMock->method('getCurrency')->willReturn('EUR');

        $paymentMock = $this->getFakeMock('Magento\Sales\Model\Order\Payment')->getMock();
        $paymentMock->method('isSameCurrency')->willReturn(true);

        $orderMock = $this->getFakeMock('Magento\Sales\Model\Order')->getMock();
        $orderMock->method('getBaseCurrencyCode')->willReturn('EUR');

        $this->setProperty('order', $orderMock, $instance);
        $this->setProperty('payment', $paymentMock, $instance);
        $this->setProperty('pushRequest', $pushRequestMock, $instance);

        $this->assertEquals(
            $expectNotice ? 0.0 : (float)$pushedAmount,
            $this->invokeArgs('resolveCaptureNotificationAmount', [], $instance)
        );
    }

    public static function noPositiveAmountNoticeProvider(): array
    {
        return [
            'zero'             => ['0', true],
            'zero with cents'  => ['0.00', true],
            'smallest amount'  => ['0.01', false],
        ];
    }

    /**
     * With the invoice created on shipment no capture is registered, so the amount is checked before the
     * order moves on. An authorization is only captured on shipment and is not checked here.
     *
     * @param string $paymentAction
     * @param mixed  $pushedAmount
     * @param bool   $expectFlag
     */
    #[DataProvider('shipmentSettlementProvider')]
    public function testAPaymentThatDoesNotSettleTheOrderIsFlaggedWithInvoiceOnShipment(
        string $paymentAction,
        $pushedAmount,
        bool $expectFlag
    ): void {
        $this->helperMock->method('areEqualAmounts')
            ->willReturnCallback(fn ($first, $second) => abs((float)$first - (float)$second) < 0.00001);

        $instance = $this->getInstance();

        $pushRequestMock = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\PushRequestInterfaceStub::class)
            ->getMock();
        $pushRequestMock->method('getAmount')->willReturn($pushedAmount);
        $pushRequestMock->method('getCurrency')->willReturn('EUR');

        $methodInstance = $this->createMock(\Magento\Payment\Model\MethodInterface::class);
        $methodInstance->method('getConfigData')->with('payment_action')->willReturn($paymentAction);

        $orderMock = $this->getFakeMock('Magento\Sales\Model\Order')->getMock();
        $orderMock->method('getBaseCurrencyCode')->willReturn('EUR');
        $orderMock->method('getOrderCurrencyCode')->willReturn('EUR');
        $orderMock->method('getBaseTotalDue')->willReturn(40.05);

        $paymentMock = $this->getFakeMock('Magento\Sales\Model\Order\Payment')
            ->onlyMethods(['getMethodInstance', 'isSameCurrency', 'isCaptureFinal', 'setIsFraudDetected'])
            ->getMock();
        $paymentMock->method('getMethodInstance')->willReturn($methodInstance);
        $paymentMock->method('isSameCurrency')->willReturn(true);
        $paymentMock->method('isCaptureFinal')
            ->willReturnCallback(fn ($amount) => abs((float)$amount - 40.05) < 0.00001);
        $paymentMock->expects($expectFlag ? $this->once() : $this->never())
            ->method('setIsFraudDetected')
            ->with(true);

        $this->setProperty('order', $orderMock, $instance);
        $this->setProperty('payment', $paymentMock, $instance);
        $this->setProperty('pushRequest', $pushRequestMock, $instance);

        $this->invoke('flagPaymentThatDoesNotSettleTheOrder', $instance);
    }

    /**
     * The settlement check runs on the shipment branch of saveInvoice(), before the payment is saved, and no
     * capture is registered there.
     *
     * @param float $amount
     * @param bool  $expectFlag
     */
    #[DataProvider('saveInvoiceOnShipmentProvider')]
    public function testSaveInvoiceOnShipmentFlagsAPaymentThatDoesNotSettleTheOrder(float $amount, bool $expectFlag): void
    {
        $calls = [];

        $methodInstance = $this->createMock(\Magento\Payment\Model\MethodInterface::class);
        $methodInstance->method('getConfigData')->willReturnMap([['payment_action', null, 'order']]);

        $paymentMock = $this->getFakeMock('Magento\Sales\Model\Order\Payment')
            ->onlyMethods([
                'getMethodInstance', 'isCaptureFinal', 'setIsFraudDetected',
                'registerCaptureNotification', 'setAdditionalInformation',
            ])
            ->getMock();
        $paymentMock->method('getMethodInstance')->willReturn($methodInstance);
        $paymentMock->method('isCaptureFinal')->willReturnCallback(fn ($value) => abs($value - 40.05) < 0.00001);
        $paymentMock->expects($expectFlag ? $this->once() : $this->never())
            ->method('setIsFraudDetected')
            ->with(true)
            ->willReturnCallback(function () use (&$calls, &$paymentMock) {
                $calls[] = 'flag';
                return $paymentMock;
            });
        $paymentMock->expects($this->never())->method('registerCaptureNotification');

        $paymentRepository = $this->getFakeMock('Magento\Sales\Api\OrderPaymentRepositoryInterface')->getMock();
        $paymentRepository->method('save')->willReturnCallback(function ($payment) use (&$calls) {
            $calls[] = 'save';
            return $payment;
        });

        $orderMock = $this->getFakeMock(Order::class)->getMock();
        $orderMock->method('canInvoice')->willReturn(true);
        $orderMock->method('hasInvoices')->willReturn(false);

        $instance = $this->getFakeMock($this->instanceClass)
            ->onlyMethods(['addTransactionData', 'detectInvoiceHandlingMode', 'resolveCaptureNotificationAmount'])
            ->getMock();
        $instance->method('addTransactionData')->willReturn($paymentMock);
        $instance->method('detectInvoiceHandlingMode')->willReturn(InvoiceHandlingOptions::SHIPMENT);
        $instance->method('resolveCaptureNotificationAmount')->willReturn($amount);

        $this->setProperty('logger', $this->loggerMock, $instance);
        $this->setProperty('order', $orderMock, $instance);
        $this->setProperty('payment', $paymentMock, $instance);
        $this->setProperty('paymentRepository', $paymentRepository, $instance);

        $this->assertTrue($this->invoke('saveInvoice', $instance));
        $this->assertSame($expectFlag ? ['flag', 'save'] : ['save'], $calls);
    }

    public static function saveInvoiceOnShipmentProvider(): array
    {
        return [
            'settling payment' => [40.05, false],
            'partial payment'  => [10.00, true],
        ];
    }

    public static function shipmentSettlementProvider(): array
    {
        return [
            'full payment'                  => ['order', '40.05', false],
            'partial payment'               => ['order', '10.00', true],
            'zero amount'                   => ['order', '0', true],
            'no amount'                     => ['order', null, true],
            'authorization without amount'  => ['authorize', null, false],
            'partial authorization'         => ['authorize', '10.00', false],
        ];
    }
}
