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

namespace Buckaroo\Magento2\Test\Unit\Model\Push;

use Buckaroo\Magento2\Model\BuckarooStatusCode;
use Buckaroo\Magento2\Model\GroupTransaction;
use Buckaroo\Magento2\Model\Method\BuckarooAdapter;
use Buckaroo\Magento2\Test\Unit\Stubs\PushRequestInterfaceStub;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A shopper types a wrong voucher code, then pays the whole order with two valid vouchers. The
 * refused attempt is a transaction for the cart amount with the reserved order number. Buckaroo
 * retries its failed push once the order exists; that push used to cancel the paid order.
 */
class RejectedPartialPaymentAttemptTest extends \Buckaroo\Magento2\Test\BaseTest
{
    protected $instanceClass = 'Buckaroo\Magento2\Model\Push\DefaultProcessor';

    private const ATTEMPT = '7E3CE71F0F5B48DCBEC89EBA7A2F47DE';
    private const ORDER_KEY = '2F405BABBA024543BB510996EBBE8D31';

    private const FAILED = 'BUCKAROO_MAGENTO2_STATUSCODE_FAILED';

    public function testTheRetriedPushOfARefusedVoucherLeavesThePaidOrderAlone(): void
    {
        $payment = $this->makePayment(self::ORDER_KEY);
        $payment->expects($this->never())->method('setAdditionalInformation');

        $order = $this->getFakeMock(Order::class)->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn('000003413');
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $order->method('canCancel')->willReturn(true);
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $orderRequestService = $this->getFakeMock('Buckaroo\Magento2\Service\Push\OrderRequestService')->getMock();
        $orderRequestService->method('getOrderByRequest')->willReturn($order);
        $orderRequestService->expects($this->never())->method('updateOrderStatus');
        $orderRequestService->expects($this->never())->method('setOrderNotificationNote');

        $orderManagement = $this->getFakeMock('Magento\Sales\Api\OrderManagementInterface')->getMock();
        $orderManagement->expects($this->never())->method('cancel');

        $orderRepository = $this->getFakeMock('Magento\Sales\Api\OrderRepositoryInterface')->getMock();
        $orderRepository->expects($this->never())->method('save');

        $paymentRepository = $this->getFakeMock('Magento\Sales\Api\OrderPaymentRepositoryInterface')->getMock();
        $paymentRepository->expects($this->never())->method('save');

        $orderStatusFactory = $this->getFakeMock('Buckaroo\Magento2\Model\OrderStatusFactory')->getMock();
        $orderStatusFactory->method('get')->willReturn(Order::STATE_CANCELED);

        $configAccount = $this->getFakeMock('Buckaroo\Magento2\Model\ConfigProvider\Account')->getMock();
        $configAccount->method('getCancelOnFailed')->willReturn(true);

        $logger = $this->getFakeMock('Buckaroo\Magento2\Logging\BuckarooLoggerInterface')->getMock();
        $logger->expects($this->once())->method('addDebug')->with($this->logicalAnd(
            $this->stringContains('refused partial payment attempt acknowledged without changing the order'),
            $this->stringContains('| Order: 000003413 | Transaction: ' . self::ATTEMPT . ' | Status: 490')
        ));

        $instance = $this->makeProcessor($this->makeAttempt(), [
            'logger' => $logger,
            'orderStatusFactory' => $orderStatusFactory,
            'configAccount' => $configAccount,
            'orderRequestService' => $orderRequestService,
            'orderManagement' => $orderManagement,
            'orderRepository' => $orderRepository,
            'paymentRepository' => $paymentRepository,
        ]);

        $this->assertTrue($instance->processPush($this->makePush('490')));
    }

    public function testARefusedVoucherAttemptIsRecognised(): void
    {
        $instance = $this->prepare($this->makeAttempt(), $this->makePush('490'), self::ORDER_KEY);

        $this->assertTrue($this->invoke('isRejectedPartialPaymentAttempt', $instance));
    }

    public function testARefusedGiftcardAttemptIsRecognised(): void
    {
        $instance = $this->prepare(
            $this->makeAttempt(['servicecode' => 'boekenbon']),
            $this->makePush('490'),
            self::ORDER_KEY
        );

        $this->assertTrue($this->invoke('isRejectedPartialPaymentAttempt', $instance));
    }

    public function testARefusedAttemptIsRecognisedBeforeTheOrderHasATransactionKey(): void
    {
        $instance = $this->prepare($this->makeAttempt(), $this->makePush('490'), null);

        $this->assertTrue($this->invoke('isRejectedPartialPaymentAttempt', $instance));
    }

    /**
     * @param string      $statusKey
     * @param array       $push
     * @param array|null  $attempt
     * @param string|null $orderKey
     */
    #[DataProvider('otherPushProvider')]
    public function testOtherPushesKeepTheirNormalHandling(
        string $statusKey,
        array $push,
        ?array $attempt,
        ?string $orderKey
    ): void {
        $instance = $this->prepare(
            $attempt === null ? $this->makeAttempt(['entity_id' => null]) : $this->makeAttempt($attempt),
            $this->makePush($push['status'] ?? '490', $push['key'] ?? self::ATTEMPT, $push['related'] ?? null),
            $orderKey,
            $statusKey
        );

        $this->assertFalse($this->invoke('isRejectedPartialPaymentAttempt', $instance));
    }

    public static function otherPushProvider(): array
    {
        $order = self::ORDER_KEY;

        return [
            'successful push' => ['BUCKAROO_MAGENTO2_STATUSCODE_SUCCESS', ['status' => '190'], [], $order],
            'pending push' => ['BUCKAROO_MAGENTO2_STATUSCODE_PENDING_PROCESSING', ['status' => '791'], [], $order],
            'push without transaction key' => [self::FAILED, ['key' => ''], [], $order],
            'part of a group transaction' => [self::FAILED, ['related' => $order], [], $order],
            'the order\'s own transaction' => [self::FAILED, [], [], self::ATTEMPT],
            'transaction unknown to the shop' => [self::FAILED, [], null, $order],
            'recorded group transaction part' => [self::FAILED, [], ['type' => 'partialpayment'], $order],
            'giftcard that was accepted when applied' => [self::FAILED, [], ['status' => '190'], $order],
            'not a voucher or giftcard' => [self::FAILED, [], ['servicecode' => 'ideal'], $order],
        ];
    }

    /**
     * @param GroupTransaction $attempt
     * @param object           $push
     * @param string|null      $orderKey
     * @param string           $statusKey
     *
     * @return object
     */
    private function prepare(GroupTransaction $attempt, $push, ?string $orderKey, string $statusKey = self::FAILED)
    {
        $instance = $this->makeProcessor($attempt, [], $statusKey);
        $this->setProperty('pushRequest', $push, $instance);
        $this->setProperty('payment', $this->makePayment($orderKey), $instance);

        return $instance;
    }

    /**
     * @param GroupTransaction $attempt
     * @param array            $args
     * @param string           $statusKey
     *
     * @return object
     */
    private function makeProcessor(GroupTransaction $attempt, array $args = [], string $statusKey = self::FAILED)
    {
        $pushTransactionType = $this->getFakeMock('Buckaroo\Magento2\Model\Push\PushTransactionType')->getMock();
        $pushTransactionType->method('getStatusKey')->willReturn($statusKey);

        $groupTransaction = $this->getFakeMock('Buckaroo\Magento2\Helper\PaymentGroupTransaction')->getMock();
        $groupTransaction->method('getGroupTransactionByTrxId')
            ->willReturnCallback(fn($key) => $key === self::ATTEMPT ? $attempt : $this->makeAttempt(['entity_id' => null]));

        $giftcards = $this->getFakeMock('Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection')->getMock();
        $giftcards->method('getItemByColumnValue')->willReturnCallback(
            static fn($column, $value) => $value === 'boekenbon' ? new DataObject(['label' => 'Boekenbon']) : null
        );

        return $this->getInstance($args + [
            'pushTransactionType' => $pushTransactionType,
            'buckarooStatusCode' => new BuckarooStatusCode(),
            'groupTransaction' => $groupTransaction,
            'giftcardCollection' => $giftcards,
            'logger' => $this->getFakeMock('Buckaroo\Magento2\Logging\BuckarooLoggerInterface')->getMock(),
        ]);
    }

    /**
     * The group transaction the shop stored when the gateway refused the voucher
     *
     * @param array $data
     *
     * @return GroupTransaction
     */
    private function makeAttempt(array $data = []): GroupTransaction
    {
        $attempt = $this->getMockBuilder(GroupTransaction::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $attempt->setData($data + [
            'entity_id' => 12,
            'order_id' => '000003413',
            'transaction_id' => self::ATTEMPT,
            'servicecode' => 'buckaroovoucher',
            'type' => null,
            'status' => '490',
            'amount' => '34.00',
        ]);

        return $attempt;
    }

    /**
     * @param string|null $orderKey
     *
     * @return object
     */
    private function makePayment(?string $orderKey)
    {
        $payment = $this->getFakeMock(\Magento\Sales\Model\Order\Payment::class)->getMock();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY ? $orderKey : null
        );

        return $payment;
    }

    /**
     * @param string      $status
     * @param string      $key
     * @param string|null $related
     *
     * @return object
     */
    private function makePush(string $status, string $key = self::ATTEMPT, ?string $related = null)
    {
        $push = $this->getFakeMock(PushRequestInterfaceStub::class)->getMock();
        $push->method('getStatusCode')->willReturn($status);
        $push->method('getTransactions')->willReturn($key);
        $push->method('getRelatedtransactionPartialpayment')->willReturn($related);
        $push->method('getInvoiceNumber')->willReturn('000003413');
        $push->method('getTransactionMethod')->willReturn('buckaroovoucher');

        return $push;
    }
}
