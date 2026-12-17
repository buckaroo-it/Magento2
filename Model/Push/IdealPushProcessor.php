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

namespace Buckaroo\Magento2\Model\Push;

use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\BuckarooStatusCode;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\Ideal\FastCheckoutOrderUpdate;
use Buckaroo\Magento2\Model\OrderStatusFactory;
use Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection as GiftcardCollection;
use Buckaroo\Magento2\Model\ResourceModel\GroupTransaction;
use Buckaroo\Magento2\Model\Service\GiftCardRefundService;
use Buckaroo\Magento2\Service\Order\Uncancel;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Escaper;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Buckaroo\Magento2\Model\Service\UninvoicedCaptures;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class IdealPushProcessor extends DefaultProcessor implements PushProcessorInterface
{
    public const BUCK_PUSH_IDEAL_PAY = 'C021';
    protected const LOCK_PREFIX = 'bk_push_ideal_';

    /**
     * @var FastCheckoutOrderUpdate
     */
    private $fastCheckoutOrderUpdate;

    /**
     * @param OrderRequestService $orderRequestService
     * @param PushTransactionType $pushTransactionType
     * @param BuckarooLoggerInterface $logger
     * @param Data $helper
     * @param TransactionInterface $transaction
     * @param PaymentGroupTransaction $groupTransaction
     * @param BuckarooStatusCode $buckarooStatusCode
     * @param OrderStatusFactory $orderStatusFactory
     * @param Account $configAccount
     * @param GiftCardRefundService $giftCardRefundService
     * @param Uncancel $uncancelService
     * @param ResourceConnection $resourceConnection
     * @param GiftcardCollection $giftcardCollection
     * @param CurrencyFactory $currencyFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderPaymentRepositoryInterface $paymentRepository
     * @param InvoiceRepositoryInterface $invoiceRepository
     * @param GroupTransaction $groupTransactionResource
     * @param TransactionRepositoryInterface $transactionRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrderManagementInterface $orderManagement
     * @param Escaper $escaper
     * @param UninvoicedCaptures $uninvoicedCaptures
     * @param FastCheckoutOrderUpdate $fastCheckoutOrderUpdate
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        OrderRequestService $orderRequestService,
        PushTransactionType $pushTransactionType,
        BuckarooLoggerInterface $logger,
        Data $helper,
        TransactionInterface                                     $transaction,
        PaymentGroupTransaction                                  $groupTransaction,
        BuckarooStatusCode                                       $buckarooStatusCode,
        OrderStatusFactory                                       $orderStatusFactory,
        Account                          $configAccount,
        GiftCardRefundService            $giftCardRefundService,
        Uncancel                         $uncancelService,
        ResourceConnection               $resourceConnection,
        GiftcardCollection               $giftcardCollection,
        CurrencyFactory $currencyFactory,
        OrderRepositoryInterface        $orderRepository,
        OrderPaymentRepositoryInterface $paymentRepository,
        InvoiceRepositoryInterface      $invoiceRepository,
        GroupTransaction                $groupTransactionResource,
        TransactionRepositoryInterface  $transactionRepository,
        SearchCriteriaBuilder           $searchCriteriaBuilder,
        OrderManagementInterface        $orderManagement,
        Escaper                         $escaper,
        UninvoicedCaptures $uninvoicedCaptures,
        FastCheckoutOrderUpdate $fastCheckoutOrderUpdate
    ) {
        parent::__construct(
            $orderRequestService,
            $pushTransactionType,
            $logger,
            $helper,
            $transaction,
            $groupTransaction,
            $buckarooStatusCode,
            $orderStatusFactory,
            $configAccount,
            $giftCardRefundService,
            $uncancelService,
            $resourceConnection,
            $giftcardCollection,
            $currencyFactory,
            $orderRepository,
            $paymentRepository,
            $invoiceRepository,
            $groupTransactionResource,
            $transactionRepository,
            $searchCriteriaBuilder,
            $orderManagement,
            $escaper,
            $uninvoicedCaptures
        );
        $this->fastCheckoutOrderUpdate = $fastCheckoutOrderUpdate;
    }

    /**
     * Apply a successful push, starting with the iDEAL Fast Checkout details of the shopper
     *
     * The details are written to the order before the payment, so the invoice and order e-mails go to the
     * shopper's real address.
     *
     * @param string $newStatus
     * @param string $message
     *
     * @return bool
     */
    public function processSucceededPush(string $newStatus, string $message): bool
    {
        $this->fastCheckoutOrderUpdate->apply($this->order, $this->pushRequest);

        return parent::processSucceededPush($newStatus, $message);
    }

    /**
     * @inheritdoc
     */
    protected function getSpecificPaymentDetails(): array
    {
        return [];
    }
}
