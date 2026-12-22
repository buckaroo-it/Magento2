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

use Buckaroo\Magento2\Helper\StoreId;
use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Exception as BuckarooException;
use Buckaroo\Magento2\Service\Order\CancelGuard;
use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Logging\LogSanitizer;
use Buckaroo\Magento2\Model\BuckarooStatusCode;
use Buckaroo\Magento2\Model\Config\Source\InvoiceHandlingOptions;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Afterpay;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Afterpay2;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Afterpay20;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Creditcard;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Giftcards;
use Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection as GiftcardCollection;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Klarnakp;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Transfer;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Wero;
use Buckaroo\Magento2\Model\GroupTransaction;
use Buckaroo\Magento2\Model\Method\BuckarooAdapter;
use Buckaroo\Magento2\Model\OrderStatusFactory;
use Buckaroo\Magento2\Model\Service\GiftCardRefundService;
use Buckaroo\Magento2\Model\Service\UninvoicedCaptures;
use Buckaroo\Magento2\Service\Order\Uncancel;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Exception;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Escaper;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment as OrderPayment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Buckaroo\Magento2\Model\PartialPayment\PartialPaymentMethods;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyFields)
 */
class DefaultProcessor implements PushProcessorInterface
{
    public const BUCKAROO_RECEIVED_TRANSACTIONS = 'buckaroo_received_transactions';
    public const BUCKAROO_RECEIVED_TRANSACTIONS_STATUSES = 'buckaroo_received_transactions_statuses';

    /**
     * @var Account
     */
    public $configAccount;

    /**
     * @var CurrencyFactory
     */
    private $currencyFactory;

    /**
     * @var PushRequestInterface
     */
    protected $pushRequest;

    /**
     * @var PushTransactionType
     */
    protected $pushTransactionType;

    /**
     * @var OrderRequestService
     */
    protected $orderRequestService;

    /**
     * @var Order|OrderPayment $order
     */
    protected $order;

    /**
     * @var OrderPayment|null
     */
    protected $payment;

    /**
     * @var BuckarooLoggerInterface $logger
     */
    protected $logger;

    /**
     * @var Data
     */
    protected $helper;

    /**
     * @var Transaction
     */
    protected $transaction;

    /**
     * @var PaymentGroupTransaction
     */
    protected $groupTransaction;

    /**
     * @var bool
     */
    protected $forceInvoice = false;

    /**
     * @var bool
     */
    protected $dontSaveOrderUponSuccessPush = false;

    /**
     * @var BuckarooStatusCode
     */
    protected $buckarooStatusCode;

    /**
     * @var OrderStatusFactory
     */
    protected $orderStatusFactory;

    /**
     * @var GiftCardRefundService
     */
    private $giftCardRefundService;

    /**
     * @var Uncancel
     */
    private $uncancelService;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var GiftcardCollection
     */
    private $giftcardCollection;

    /**
     * @var PartialPaymentMethods|null
     */
    private $partialPaymentMethods;

    /**
     * Temporary storage for single giftcard payment info to apply before final save
     * @var array|null
     */
    private $pendingSingleGiftcardInfo = null;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var OrderPaymentRepositoryInterface
     */
    protected $paymentRepository;

    /**
     * @var InvoiceRepositoryInterface
     */
    protected $invoiceRepository;

    /**
     * @var \Buckaroo\Magento2\Model\ResourceModel\GroupTransaction
     */
    protected $groupTransactionResource;

    /**
     * @var TransactionRepositoryInterface
     */
    protected $transactionRepository;

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteriaBuilder;

    /**
     * @var OrderManagementInterface
     */
    protected $orderManagement;

    /**
     * @var Escaper
     */
    protected $escaper;

    /**
     * @var UninvoicedCaptures
     */
    protected $uninvoicedCaptures;

    /**
     * Constructor
     *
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
     * @param \Buckaroo\Magento2\Model\ResourceModel\GroupTransaction $groupTransactionResource
     * @param TransactionRepositoryInterface $transactionRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrderManagementInterface $orderManagement
     * @param Escaper $escaper
     * @param UninvoicedCaptures $uninvoicedCaptures
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        OrderRequestService       $orderRequestService,
        PushTransactionType       $pushTransactionType,
        BuckarooLoggerInterface   $logger,
        Data                      $helper,
        TransactionInterface                                     $transaction,
        PaymentGroupTransaction                                  $groupTransaction,
        BuckarooStatusCode                                       $buckarooStatusCode,
        OrderStatusFactory                                       $orderStatusFactory,
        Account                                                  $configAccount,
        GiftCardRefundService                                    $giftCardRefundService,
        Uncancel                                                 $uncancelService,
        ResourceConnection                                       $resourceConnection,
        GiftcardCollection                                       $giftcardCollection,
        CurrencyFactory                                          $currencyFactory,
        OrderRepositoryInterface                                 $orderRepository,
        OrderPaymentRepositoryInterface                          $paymentRepository,
        InvoiceRepositoryInterface                               $invoiceRepository,
        \Buckaroo\Magento2\Model\ResourceModel\GroupTransaction  $groupTransactionResource,
        TransactionRepositoryInterface                           $transactionRepository,
        SearchCriteriaBuilder                                    $searchCriteriaBuilder,
        OrderManagementInterface                                 $orderManagement,
        Escaper                                                  $escaper,
        UninvoicedCaptures                                       $uninvoicedCaptures
    ) {
        $this->pushTransactionType = $pushTransactionType;
        $this->orderRequestService = $orderRequestService;
        $this->logger = $logger;
        $this->logger->setAction('[PUSH] | [Webapi] | ');
        $this->helper = $helper;
        $this->transaction = $transaction;
        $this->groupTransaction = $groupTransaction;
        $this->buckarooStatusCode = $buckarooStatusCode;
        $this->orderStatusFactory = $orderStatusFactory;
        $this->configAccount = $configAccount;
        $this->giftCardRefundService = $giftCardRefundService;
        $this->uncancelService = $uncancelService;
        $this->resourceConnection = $resourceConnection;
        $this->giftcardCollection = $giftcardCollection;
        $this->currencyFactory = $currencyFactory;
        $this->orderRepository = $orderRepository;
        $this->paymentRepository = $paymentRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->groupTransactionResource = $groupTransactionResource;
        $this->transactionRepository = $transactionRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->orderManagement = $orderManagement;
        $this->escaper = $escaper;
        $this->uninvoicedCaptures = $uninvoicedCaptures;
    }

    /**
     * Received status entry stored by the current push (see rememberRecordedTransactionStatus())
     *
     * @var array|null
     */
    private $recordedTransactionStatus = null;

    /**
     * Process push notification from payment provider
     *
     * @param PushRequestInterface $pushRequest
     * @return bool
     * @throws BuckarooException
     * @throws LocalizedException
     */
    public function processPush(PushRequestInterface $pushRequest): bool
    {
        $this->initializeFields($pushRequest);

        // Skip Push
        if ($this->skipPush()) {
            return true;
        }

        // Check Push Duplicates
        if ($this->receivePushCheckDuplicates()) {
            return $this->acknowledgeDuplicatePush();
        }

        // Check if the order can be updated
        if (!$this->canUpdateOrderStatus()) {
            return $this->handleOrderNotUpdatable();
        }

        $this->setTransactionKey();

        $this->setOrderStatusMessage();

        if ($this->isPartialPaymentPush()) {
            return $this->handlePartialPaymentPush();
        }

        if ($this->giftcardPartialPayment()) {
            return true;
        }

        if (!$this->canProcessPostData()) {
            return true;
        }

        // Store single giftcard payment metadata for refund support
        $this->storeSingleGiftcardPaymentInfo();

        $this->processPushByStatus();

        // Apply pending single giftcard info right before final save (inline payment path)
        $this->applyAndSavePendingSingleGiftcardInfo('inline');

        if (!$this->dontSaveOrderUponSuccessPush) {
            $this->orderRepository->save($this->order);
        }

        return true;
    }

    /**
     * Handle the case where the order cannot receive push updates.
     * For orders in a final state (canceled, complete, closed, holded) the push is acknowledged
     * with a 200 OK (return true) so Buckaroo stops retrying. For all other non-updatable states
     * a BuckarooException is thrown, resulting in a 400 that signals an unexpected condition.
     *
     * @throws BuckarooException
     */
    private function handleOrderNotUpdatable(): bool
    {
        $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Order can not receive updates');
        $this->orderRequestService->setOrderNotificationNote(__('The order has already been processed.'));

        $finalStates = [
            Order::STATE_CANCELED,
            Order::STATE_COMPLETE,
            Order::STATE_CLOSED,
            Order::STATE_HOLDED,
        ];

        if (in_array($this->order->getState(), $finalStates)) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Push acknowledged without action: order %s is in final state "%s"',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $this->order->getState()
            ));
            return true;
        }

        throw new BuckarooException(
            __('Signature from push is correct but the order can not receive updates')
        );
    }

    /**
     * Initialize fields from push request
     *
     * @param PushRequestInterface $pushRequest
     * @throws Exception
     * @return void
     */
    protected function initializeFields(PushRequestInterface $pushRequest): void
    {
        $this->recordedTransactionStatus = null;
        $this->pushRequest = $pushRequest;
        $this->order = $this->orderRequestService->getOrderByRequest();
        $this->payment = $this->order->getPayment();

        if ($this->payment && $this->payment->getAdditionalInformation(CancelGuard::OUTCOME_UNKNOWN)) {
            // Buckaroo reports on the transaction: its outcome is no longer unknown
            $this->payment->unsAdditionalInformation(CancelGuard::OUTCOME_UNKNOWN);
        }
    }

    /**
     * Skip the push if the conditions are met.
     *
     * @throws Exception
     *
     * @return bool
     */
    protected function skipPush(): bool
    {
        if ($this->isRejectedPartialPaymentAttempt()) {
            return $this->acknowledgeRejectedPartialPaymentAttempt();
        }

        // Skip Push based on specific condition
        if ($this->skipSpecificTypesOfRequsts()) {
            return true;
        }

        if ($this->skipFirstPush()) {
            throw new BuckarooException(
                __('Skipped handling this push, first handle response, action will be taken on the next push.')
            );
        }

        return false;
    }

    /**
     * Check if Klarna capture should be skipped
     *
     * @return bool
     */
    protected function skipKlarnaCapture(): bool
    {
        if ($this->pushRequest->hasAdditionalInformation('initiated_by_magento', 1)
            && $this->pushRequest->hasPostData('transaction_method', ['klarnakp', 'KlarnaKp'])
            && $this->pushRequest->hasAdditionalInformation('service_action_from_magento', 'pay')
            && !empty($this->pushRequest->getServiceKlarnakpCaptureid())
        ) {
            return true;
        }

        return false;
    }

    /**
     * Check whether this push reports a capture.
     *
     * A capture is one Magento itself initiated, a Klarna capture confirmation, or a capture
     * started in Buckaroo Plaza. Plaza does not send service_action_from_magento=capture: it
     * collects a new transaction on an order that is already authorized.
     *
     * transaction_type is per card brand, and mutationtype=Collecting is also sent for ordinary
     * pay pushes, so the Plaza check also requires payment action "authorize" and a different
     * transaction key than the stored authorization.
     *
     * @return bool
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    protected function isCaptureTransaction(): bool
    {
        if ($this->pushRequest->hasAdditionalInformation('initiated_by_magento', 1)
            && $this->pushRequest->hasAdditionalInformation('service_action_from_magento', 'capture')
        ) {
            return true;
        }

        if ($this->pushRequest->hasPostData('transaction_method', ['klarnakp', 'KlarnaKp'])
            && !empty($this->pushRequest->getServiceKlarnakpCaptureid())
            && ((int)$this->pushRequest->getStatusCode() === $this->buckarooStatusCode::SUCCESS)
        ) {
            return true;
        }

        if ($this->order === null || $this->payment === null) {
            return false;
        }

        $captureKey = (string)$this->pushRequest->getTransactions();
        $authorizationKey = (string)$this->payment->getAdditionalInformation(
            BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
        );

        return $captureKey !== ''
            && $authorizationKey !== ''
            && $captureKey !== $authorizationKey
            && $this->order->getState() === Order::STATE_PROCESSING
            && (float)$this->order->getTotalDue() > 0
            && (int)$this->pushRequest->getStatusCode() === BuckarooStatusCode::SUCCESS
            && $this->pushRequest->hasPostData('mutationtype', ['Collecting', 'collecting'])
            && $this->payment->getMethodInstance()->getConfigData('payment_action') === 'authorize';
    }

    /**
     * Check if it is needed to handle the push message based on postdata
     *
     * @throws Exception
     * @return bool
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    protected function skipSpecificTypesOfRequsts(): bool
    {
        $types = ['capture', 'cancelauthorize', 'cancelreservation', 'extendreservation', 'updatereservation'];
        if ($this->pushRequest->hasAdditionalInformation('initiated_by_magento', 1)
            && $this->pushRequest->hasAdditionalInformation('service_action_from_magento', $types)
            && empty($this->pushRequest->getRelatedtransactionRefund())
        ) {
            if ($this->pushRequest->hasAdditionalInformation('service_action_from_magento', 'capture')
                && !$this->order->hasInvoices()
                && !$this->order->getPayment()->getAdditionalInformation('buckaroo_already_captured')
            ) {
                $this->logger->addDebug(sprintf(
                    '[%s:%s] - Not skipping Magento-initiated capture push for order %s: '
                    . 'no invoice exists (synchronous capture may have failed)',
                    __METHOD__,
                    __LINE__,
                    $this->order->getIncrementId()
                ));
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Buckaroo Push is send before Response, for correct flow we skip the first push for some payment methods
     *
     * @throws LocalizedException
     * @return bool
     */
    protected function skipFirstPush(): bool
    {
        $skipFirstPush = $this->payment->getAdditionalInformation('skip_push');
        $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Skip First Push: ' . $skipFirstPush);

        if ($skipFirstPush > 0) {
            $this->payment->setAdditionalInformation('skip_push', (int)$skipFirstPush - 1);
            $this->paymentRepository->save($this->payment);
            return true;
        }

        return false;
    }

    /**
     * Acknowledge a push that was already processed.
     *
     * Answering with an error makes Buckaroo retry the push (up to 10 times), so a duplicate is confirmed with
     * a success response instead. The push can still carry data that was not known at the first delivery
     * (e.g. the account holder name after a bank reconciliation), so the stored details are refreshed.
     *
     * @return bool
     */
    protected function acknowledgeDuplicatePush(): bool
    {
        $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Duplicate push acknowledged');

        try {
            $this->refreshStoredTransactionDetails();
        } catch (\Throwable $exception) {
            $this->logger->addError(sprintf(
                '[%s:%s] - Could not refresh the transaction details of a duplicate push: %s',
                __METHOD__,
                __LINE__,
                $exception->getMessage()
            ));
        }

        return true;
    }

    /**
     * Store the details of a duplicate push when they differ from what is already saved for the transaction.
     *
     * @throws LocalizedException
     * @return void
     */
    private function refreshStoredTransactionDetails(): void
    {
        $transactionKey = (string)$this->pushRequest->getTransactions();
        if ($transactionKey === '' || !$this->payment) {
            return;
        }

        $rawInfo = $this->helper->getTransactionAdditionalInfo($this->pushRequest->getData());
        $rawDetails = $this->payment->getAdditionalInformation(Transaction::RAW_DETAILS) ?: [];
        if (($rawDetails[$transactionKey] ?? null) === $rawInfo) {
            return;
        }

        $rawDetails[$transactionKey] = $rawInfo;
        $this->payment->setAdditionalInformation(Transaction::RAW_DETAILS, $rawDetails);
        $this->paymentRepository->save($this->payment);
    }

    /**
     * Check for duplicate transaction pushes from Buckaroo and update the payment transaction statuses accordingly.
     *
     * @param int|null    $receivedStatusCode
     * @param string|null $trxId
     *
     * @throws Exception
     *
     * @return bool
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    protected function receivePushCheckDuplicates(?int $receivedStatusCode = null, ?string $trxId = null): bool
    {
        $save = false;
        if (!$receivedStatusCode) {
            $save = true;
            if (empty($this->pushRequest->getStatusCode())) {
                return false;
            }
            $receivedStatusCode = (int)$this->pushRequest->getStatusCode();
        }

        if (!$trxId) {
            if (empty($this->pushRequest->getTransactions())) {
                return false;
            }
            $trxId = $this->pushRequest->getTransactions();
        }

        $isRefund = $this->pushRequest->hasAdditionalInformation('service_action_from_magento', 'refund');

        $ignoredPaymentMethods = [
            Giftcards::CODE,
            Transfer::CODE
        ];

        if ($receivedStatusCode
            && $this->payment && $this->payment->getMethod()
            && ($this->pushTransactionType->getPushType() == PushTransactionType::BUCK_PUSH_TYPE_TRANSACTION)
            && (!in_array($this->payment->getMethod(), $ignoredPaymentMethods) || $isRefund)
        ) {
            if ($this->isDuplicateTransaction($receivedStatusCode, $trxId)
            ) {
                if ($this->isNewOrderAndReceivedSuccess($receivedStatusCode)) {
                    return false;
                }

                $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Skip Push the request is duplicate');
                return true;
            }
            if ($save) {
                $this->rememberRecordedTransactionStatus();
                $this->setReceivedTransactionStatuses();
                $this->paymentRepository->save($this->payment);
            }
        }

        return false;
    }

    /**
     * Check if the transaction was already processed based on transaction statuses from payment additional information
     *
     * @param int $receivedStatusCode
     * @param string $trxId
     * @return bool
     */
    private function isDuplicateTransaction($receivedStatusCode, string $trxId): bool
    {
        $receivedTrxStatuses = $this->payment->getAdditionalInformation(
            self::BUCKAROO_RECEIVED_TRANSACTIONS_STATUSES
        );

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Check for duplicate transaction pushes | order: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export([
                'receivedTrxStatuses' => $receivedTrxStatuses,
                'receivedStatusCode' => $receivedStatusCode
            ])
        ));

        if (!$receivedTrxStatuses || !is_array($receivedTrxStatuses) || !isset($receivedTrxStatuses[$trxId])) {
            return false;
        }

        return $receivedTrxStatuses[$trxId] == $receivedStatusCode;
    }

    /**
     * If the order has status new/pending and received status success then we skip from duplication transaction check
     *
     * @param int $receivedStatusCode
     *
     * @return bool
     */
    private function isNewOrderAndReceivedSuccess($receivedStatusCode): bool
    {
        $orderStatus = $this->helper->getOrderStatusByState($this->order, Order::STATE_NEW);
        if (($this->order->getState() == Order::STATE_NEW)
            && ($this->order->getStatus() == $orderStatus)
            && ($receivedStatusCode == BuckarooStatusCode::SUCCESS)
        ) {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - allow duplicated pushes '
                . 'for 190 statuses in case if order stills to be new/pending');
            return true;
        }

        return false;
    }

    /**
     * Remember the received status entry this push is about to store, and the value it replaces
     *
     * Model\Push puts the entry back when applying the push fails, so Buckaroo's retry is not taken for a duplicate.
     *
     * @return void
     */
    private function rememberRecordedTransactionStatus(): void
    {
        $transactionKey = (string)$this->pushRequest->getTransactions();
        if ($transactionKey === '' || empty($this->pushRequest->getStatusCode())) {
            return;
        }

        $statuses = $this->payment->getAdditionalInformation(self::BUCKAROO_RECEIVED_TRANSACTIONS_STATUSES);
        $statuses = is_array($statuses) ? $statuses : [];

        $this->recordedTransactionStatus = [
            'payment_id'      => (int)$this->payment->getId(),
            'transaction_key' => $transactionKey,
            'had_previous'    => array_key_exists($transactionKey, $statuses),
            'previous'        => $statuses[$transactionKey] ?? null,
        ];
    }

    /**
     * The received status entry stored by the current push, if any
     *
     * @return array|null payment_id, transaction_key, had_previous, previous
     */
    public function getRecordedTransactionStatus(): ?array
    {
        return $this->recordedTransactionStatus;
    }

    /**
     * Update received transaction statuses
     *
     * @throws LocalizedException
     * @return void
     */
    protected function setReceivedTransactionStatuses(): void
    {
        $txId = $this->pushRequest->getTransactions();
        $statusCode = $this->pushRequest->getStatusCode();

        if (empty($txId) || empty($statusCode)) {
            return;
        }

        $receivedTxStatuses = $this->payment->getAdditionalInformation(
            self::BUCKAROO_RECEIVED_TRANSACTIONS_STATUSES
        ) ?? [];
        $receivedTxStatuses[$txId] = $statusCode;

        $this->payment->setAdditionalInformation(self::BUCKAROO_RECEIVED_TRANSACTIONS_STATUSES, $receivedTxStatuses);
    }

    /**
     * Checks if the order can be updated by checking its state
     *
     * @return bool
     * @throws LocalizedException
     */
    protected function canUpdateOrderStatus(): bool
    {
        $currentState = $this->order->getState();

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Checks if the order can be updated | State: %s | Status: %s',
            __METHOD__,
            __LINE__,
            $currentState,
            $this->order->getStatus()
        ));

        // Check if order is in a final state that cannot be updated
        // Following Magento core pattern: check state only, not status
        if ($currentState === Order::STATE_COMPLETE ||
            $currentState === Order::STATE_CLOSED ||
            $currentState === Order::STATE_HOLDED
        ) {
            return false;
        }

        // Check if canceled order should be reactivated
        if ($currentState === Order::STATE_CANCELED) {
            if ($this->shouldReactivateCanceledOrder()) {
                return $this->reactivateCanceledOrder();
            }

            $this->logger->addDebug(sprintf(
                '[%s:%s] - Order is canceled and will NOT be reactivated | Order: %s | StatusCode: %s | Transaction: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $this->pushRequest->getStatusCode(),
                $this->pushRequest->getTransactions()
            ));

            return false;
        }

        // Order is in a normal updatable state (new, pending_payment, processing)
        return true;
    }

    /**
     * Check if a canceled order should be reactivated
     *
     * @return bool
     */
    private function shouldReactivateCanceledOrder(): bool
    {
        // Any status of the cancelled state: shops use their own cancelled or "payment failed" statuses
        if (($this->order->getState() !== Order::STATE_CANCELED)
            || ($this->pushTransactionType->getStatusKey() !== 'BUCKAROO_MAGENTO2_STATUSCODE_SUCCESS')
            || $this->pushRequest->getRelatedtransactionPartialpayment() != null
            || $this->payment->getAdditionalInformation('buckaroo_order_reactivated')
        ) {
            return false;
        }

        if ($this->payment->getAdditionalInformation('buckaroo_manually_canceled')) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Skipping order reactivation: Order was manually canceled by merchant. Order: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
            return false;
        }

        if ($this->isCancellationPush()) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Skipping order reactivation: This is a cancellation push. Order: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
            return false;
        }

        return true;
    }

    /**
     * Check if the current push is for a cancellation action
     *
     * @return bool
     */
    private function isCancellationPush(): bool
    {
        if ($this->isCancellationServiceAction()) {
            return true;
        }

        if ($this->isCancellationTransactionType()) {
            return true;
        }

        if ($this->hasAmountCreditWithoutRefund()) {
            return true;
        }

        if ($this->isCanceledOrderWithExternalPush()) {
            return true;
        }

        return false;
    }

    /**
     * Check if service action indicates cancellation
     *
     * @return bool
     */
    private function isCancellationServiceAction(): bool
    {
        $serviceAction = $this->pushTransactionType->getServiceAction();

        if (in_array($serviceAction, ['cancel_authorize', 'cancelauthorize', 'cancelreservation'])) {
            return true;
        }

        if ($this->pushRequest->hasAdditionalInformation('service_action_from_magento', ['cancelauthorize', 'cancelreservation'])) {
            return true;
        }

        return false;
    }

    /**
     * Check if transaction type indicates cancellation
     *
     * @return bool
     */
    private function isCancellationTransactionType(): bool
    {
        $transactionType = $this->pushRequest->getTransactionType();
        return $transactionType === PushTransactionType::BUCK_PUSH_CANCEL_AUTHORIZE_TYPE;
    }

    /**
     * Check if there's an amount credit without it being a refund
     *
     * @return bool
     */
    private function hasAmountCreditWithoutRefund(): bool
    {
        $amountCredit = $this->pushRequest->getAmountCredit();
        $serviceAction = $this->pushTransactionType->getServiceAction();

        return !empty($amountCredit) && $serviceAction !== 'refund';
    }

    /**
     * Check if canceled order has an external push or different transaction ID
     *
     * @return bool
     */
    private function isCanceledOrderWithExternalPush(): bool
    {
        if ($this->order->getState() !== Order::STATE_CANCELED) {
            return false;
        }

        $currentTransactionId = $this->getCurrentTransactionId();

        if ($this->isExternalPushOnCanceledOrder()) {
            $this->logExternalPushDetection($currentTransactionId);
            return true;
        }

        if ($this->hasDifferentTransactionId($currentTransactionId)) {
            $this->logDifferentTransactionId($currentTransactionId);
            return true;
        }

        return false;
    }

    /**
     * Get current transaction ID from push request
     *
     * @return string|null
     */
    private function getCurrentTransactionId(): ?string
    {
        $currentTransactionId = $this->pushRequest->getTransactions();
        if (!$currentTransactionId) {
            $currentTransactionId = $this->pushRequest->getDatarequest();
        }
        return $currentTransactionId;
    }

    /**
     * Check if push is external (not initiated by Magento)
     *
     * @return bool
     */
    private function isExternalPushOnCanceledOrder(): bool
    {
        $initiatedByMagento = $this->pushRequest->getAdditionalInformation('initiated_by_magento');
        return !$initiatedByMagento || $initiatedByMagento != '1';
    }

    /**
     * Check if the push does not belong to the order's original transaction
     *
     * When the order has a transaction key, a push without one cannot show it belongs to that
     * payment either, so it is treated as a different transaction.
     *
     * @param string|null $currentTransactionId
     * @return bool
     */
    private function hasDifferentTransactionId(?string $currentTransactionId): bool
    {
        $originalTransactionKey = (string)$this->payment->getAdditionalInformation(
            BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
        );

        return $originalTransactionKey !== ''
            && $originalTransactionKey !== (string)$currentTransactionId;
    }

    /**
     * Log external push detection
     *
     * @param string|null $currentTransactionId
     * @return void
     */
    private function logExternalPushDetection(?string $currentTransactionId): void
    {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - Detected external push on canceled order (not initiated by Magento) - ' .
            'likely a Plaza cancellation. Order: %s | TransactionID: %s',
            __METHOD__,
            __LINE__,
            $this->order->getIncrementId(),
            $currentTransactionId ?? 'null'
        ));
    }

    /**
     * Log different transaction ID detection
     *
     * @param string|null $currentTransactionId
     * @return void
     */
    private function logDifferentTransactionId(?string $currentTransactionId): void
    {
        $originalTransactionKey = $this->payment->getAdditionalInformation(
            BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
        );

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Detected cancellation: Different transaction ID on canceled order. ' .
            'Order: %s | Original: %s | Current: %s',
            __METHOD__,
            __LINE__,
            $this->order->getIncrementId(),
            $originalTransactionKey,
            $currentTransactionId
        ));
    }

    /**
     * Reactivate a canceled order when receiving success push
     *
     * @return bool
     * @throws LocalizedException
     */
    private function reactivateCanceledOrder(): bool
    {
        $orderNumber = $this->order->getIncrementId();

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Reactivating canceled order: %s',
            __METHOD__,
            __LINE__,
            $orderNumber
        ));

        // 1. Get the transaction key for authorization (used in comment)
        $transactionKey = $this->pushRequest->getTransactions();
        if (!$transactionKey || strlen($transactionKey) === 0) {
            $transactionKey = $this->pushRequest->getDatarequest();
        }

        // 2. Uncancel the order (resets all amounts, inventory, etc)
        $comment = __(
            'Order reactivated: Payment completed after cancellation (Push notification received). ' .
            'Transaction ID: "%1"',
            $transactionKey
        );
        $this->uncancelService->execute($this->order, (string)$comment);

        // 3. Mark as reactivated to prevent duplicates
        $this->payment->setAdditionalInformation('buckaroo_order_reactivated', true);

        // 4. Setup invoice handling flags (for Klarna/Afterpay with SHIPMENT mode)
        $this->setupInvoiceHandlingForReactivation();

        // 5. Preserve Klarna reservation number in payment additional information
        $reservationNumber = $this->order->getBuckarooReservationNumber();
        if ($reservationNumber) {
            $this->payment->setAdditionalInformation('buckaroo_reservation_number', $reservationNumber);
        }

        // 6. Delete ALL existing transactions to start fresh
        // This prevents circular references and stale transaction states
        try {
            $searchCriteria = $this->searchCriteriaBuilder
                ->addFilter('order_id', $this->order->getId())
                ->create();
            $transactions = $this->transactionRepository->getList($searchCriteria)->getItems();

            foreach ($transactions as $orderTransaction) {
                $this->transactionRepository->delete($orderTransaction);
            }

            if (count($transactions) > 0) {
                $this->logger->addDebug(sprintf(
                    '[%s:%s] - Order %s: Deleted %d transaction(s) to prevent circular references',
                    __METHOD__,
                    __LINE__,
                    $orderNumber,
                    count($transactions)
                ));
            }

            // Clear payment transaction references
            $this->payment->setLastTransId(null);
            $this->payment->setData('_transactionsLookup', null);
            $this->payment->setData('transaction', null);

        } catch (\Exception $e) {
            $this->logger->addError(sprintf(
                '[%s:%s] - Order %s: Failed to delete transactions - %s',
                __METHOD__,
                __LINE__,
                $orderNumber,
                $e->getMessage()
            ));
        }

        // 7. Save order changes (payment is persisted by the order save cascade)
        $this->orderRepository->save($this->order);

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Order %s: Successfully reactivated and set to %s state',
            __METHOD__,
            __LINE__,
            $orderNumber,
            $this->order->getState()
        ));

        // 8. Force invoice flag for immediate processing
        $this->forceInvoice = true;

        return true;
    }

    /**
     * Setup invoice handling flags for reactivated orders
     *
     * @return void
     * @throws LocalizedException
     */
    private function setupInvoiceHandlingForReactivation(): void
    {
        $invoiceHandlingMode = $this->payment->getAdditionalInformation(
            InvoiceHandlingOptions::INVOICE_HANDLING
        );

        // If flag not set (e.g., failed authorization), check configs directly
        if ($invoiceHandlingMode === null || $invoiceHandlingMode === '') {
            $invoiceHandlingMode = $this->detectInvoiceHandlingMode();

            // Set the flag now for future use if it's SHIPMENT mode
            if ($invoiceHandlingMode == InvoiceHandlingOptions::SHIPMENT) {
                $this->payment->setAdditionalInformation(
                    InvoiceHandlingOptions::INVOICE_HANDLING,
                    InvoiceHandlingOptions::SHIPMENT
                );
            }
        }

        // For SHIPMENT mode, mark payment as already captured
        // This ensures the shipment observer will use offline capture
        if ($invoiceHandlingMode == InvoiceHandlingOptions::SHIPMENT) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Order %s: Set SHIPMENT invoice handling mode',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
        }
    }

    /**
     * Detect invoice handling mode from configuration
     *
     * @return int|string|null
     * @throws LocalizedException
     */
    protected function detectInvoiceHandlingMode()
    {
        // Check method-specific config first (e.g., Klarna's "create_invoice_after_shipment")
        $methodSpecificConfig = $this->payment->getMethodInstance()->getConfigData('create_invoice_after_shipment');

        if ($methodSpecificConfig !== null && $methodSpecificConfig !== '') {
            // If explicitly set to Yes (1): use SHIPMENT mode
            // If explicitly set to No (0): use PAYMENT mode (create invoice immediately)
            return ($methodSpecificConfig == 1)
                ? InvoiceHandlingOptions::SHIPMENT
                : InvoiceHandlingOptions::PAYMENT;
        }

        // Fall back to general account config if method-specific setting not configured
        return $this->configAccount->getInvoiceHandling($this->getOrderStoreId());
    }

    /**
     * Get the store of the order being pushed, for scoping configuration reads.
     *
     * A push runs on the REST route without a store code, so the ambient store is the default
     * store view. Every configuration read in a processor has to be given this instead.
     *
     * @return int|null
     */
    protected function getOrderStoreId(): ?int
    {
        return $this->order !== null ? StoreId::normalize($this->order->getStoreId()) : null;
    }

    /**
     * Handle capture with deferred invoicing (SHIPMENT mode)
     *
     * @param float $amount
     * @param string $message
     * @param string $newStatus
     * @param string|null $amountCurrency
     * @return bool
     * @throws LocalizedException
     */
    private function handleCaptureWithDeferredInvoicing(
        float $amount,
        string $message,
        string $newStatus,
        ?string $amountCurrency = null
    ): bool {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - CAPTURE detected but invoice handling is SHIPMENT mode - skipping invoice creation',
            __METHOD__,
            __LINE__
        ));

        $payment = $this->order->getPayment();

        $captureAmount = $amount;
        if (!empty($this->pushRequest->getAmount())) {
            $captureAmount = (float)$this->pushRequest->getAmount();
            $amountCurrency = $amountCurrency ?: $this->getPaymentCurrencyCode();
        }

        $this->recordCaptureWithoutInvoice($payment, $captureAmount);

        $description = __('Capture status: %1', '<strong>' . __($message) . '</strong>') . '<br/>'
            . __(
                'Total amount of %1 has been captured. Invoice will be created on shipment.',
                $this->formatCommentAmount($amount, $amountCurrency)
            );

        $this->orderRequestService->updateOrderStatus(
            Order::STATE_PROCESSING,
            $newStatus,
            $description
        );
        // updateOrderStatus persisted the order; skip the final save in processPush
        $this->dontSaveOrderUponSuccessPush = true;

        return true;
    }

    /**
     * Record capture transaction without creating invoice
     *
     * @param OrderPayment $payment
     * @param float $captureAmount
     * @return void
     * @throws LocalizedException
     */
    private function recordCaptureWithoutInvoice(OrderPayment $payment, float $captureAmount): void
    {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - Recording capture amount without creating invoice (SHIPMENT mode): %s',
            __METHOD__,
            __LINE__,
            $captureAmount
        ));

        // Set transaction ID for the capture
        $transactionKey = $this->getTransactionKey();
        if ($transactionKey) {
            $payment->setTransactionId($transactionKey);
            $payment->setAdditionalInformation('buckaroo_capture_transaction_key', $transactionKey);
        }

        // Invoices created later draw on this instead of capturing the same money again.
        $this->uninvoicedCaptures->record($payment, (string)$transactionKey, $captureAmount);

        // These fields are required for Magento to allow invoice creation later
        $payment->setBaseAmountPaidOnline((float)$payment->getBaseAmountPaidOnline() + $captureAmount);

        // Calculate amounts - handle null values from first payment
        $baseAmountPaid = (float)$payment->getBaseAmountPaid() ?: 0;
        $amountPaid = (float)$payment->getAmountPaid() ?: 0;

        // Convert base amount to order currency
        $orderAmount = $this->order->getBaseToOrderRate()
            ? $captureAmount * $this->order->getBaseToOrderRate()
            : $captureAmount;

        $payment->setBaseAmountPaid($baseAmountPaid + $captureAmount);
        $payment->setAmountPaid($amountPaid + $orderAmount);

        // Add capture transaction without invoice (null = no invoice will be created)
        // This is the recommended approach for deferred invoice creation
        $payment->addTransaction(
            Transaction::TYPE_CAPTURE,
            null,
            true
        );

        // Set transaction flags following Magento payment processing pattern
        // For authorize/capture methods (Klarna), keeping transaction open is critical
        $payment->setIsTransactionClosed(0); // Keep open for invoice creation on shipment
        $payment->setShouldCloseParentTransaction(false); // Don't close parent auth transaction yet

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Capture transaction created without invoice: %s | BaseAmountPaid: %s',
            __METHOD__,
            __LINE__,
            $transactionKey,
            $payment->getBaseAmountPaid()
        ));

        // Mark that capture has been registered so shipment observer uses offline capture
        $payment->setAdditionalInformation('buckaroo_already_captured', true);

        // Ensure the invoice handling mode is persisted so the shipment observer can detect it
        $payment->setAdditionalInformation(
            InvoiceHandlingOptions::INVOICE_HANDLING,
            InvoiceHandlingOptions::SHIPMENT
        );

        $this->paymentRepository->save($payment);
    }

    /**
     * Sets the transaction key in the payment's additional information if it's not already set.
     */
    protected function setTransactionKey()
    {
        $payment = $this->order->getPayment();
        $originalKey = BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY;
        $transactionKey = $this->getTransactionKey();

        if (!$payment->getAdditionalInformation($originalKey) && strlen($transactionKey) > 0) {
            $payment->setAdditionalInformation($originalKey, $transactionKey);
        }
    }

    /**
     * Retrieves the transaction key from the push request.
     *
     * @return string
     */
    protected function getTransactionKey(): string
    {
        $trxId = '';

        if (!empty($this->pushRequest->getTransactions())) {
            $trxId = $this->pushRequest->getTransactions();
        }

        if (!empty($this->pushRequest->getDatarequest())) {
            $trxId = $this->pushRequest->getDatarequest();
        }

        if (!empty($this->pushRequest->getRelatedtransactionRefund())) {
            $trxId = $this->pushRequest->getRelatedtransactionRefund();
        }

        return $trxId;
    }

    /**
     * Add the status message from the push request to the order status history.
     *
     * This is informational only. The authoritative state and status transition is applied once, at
     * the end of the push, by OrderRequestService::updateOrderStatus(). Setting a state here instead
     * would be committed by any intermediate save that follows and briefly expose a status the push
     * has not decided on yet to downstream systems such as a warehouse integration.
     *
     * @return void
     * @throws LocalizedException|Exception
     */
    protected function setOrderStatusMessage(): void
    {
        if (empty($this->pushRequest->getStatusMessage())) {
            return;
        }

        // Refresh the shared order instance in place
        $this->orderRequestService->loadOrder();

        if (!$this->shouldAddStatusMessageToHistory()) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Skip adding the push status message | statusCode: %s | state: %s',
                __METHOD__,
                __LINE__,
                $this->pushRequest->getStatusCode(),
                $this->order->getState()
            ));

            return;
        }

        $this->order->addCommentToStatusHistory($this->pushRequest->getStatusMessage());
    }

    /**
     * Check whether the push status message still describes the order.
     *
     * A "pending processing" message arriving after the order already moved past its opening
     * states describes an earlier attempt, so recording it only confuses whoever reads the
     * history later.
     *
     * @return bool
     */
    private function shouldAddStatusMessageToHistory(): bool
    {
        if ((int)$this->pushRequest->getStatusCode() !== BuckarooStatusCode::PENDING_PROCESSING) {
            return true;
        }

        return in_array(
            $this->order->getState(),
            [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT],
            true
        );
    }

    /**
     * Whether this push settles one part of a payment that was split across several transactions.
     *
     * Both conditions are needed. A push carries brq_relatedtransaction_partialpayment from the
     * start, whereas isGroupTransactionPart() recognises a part by looking up a group transaction
     * row, so it cannot see the first part of a split before anything has been recorded.
     *
     * Kept here rather than in each processor: the two used to test this differently, and a PayLink
     * settled in parts went unrecorded because of it.
     *
     * @return bool
     */
    protected function isPartialPaymentPush(): bool
    {
        return $this->isGroupTransactionPart()
            || (bool)$this->pushRequest->getRelatedtransactionPartialpayment();
    }

    /**
     * Whether this push reports a voucher or giftcard that the gateway refused when it was applied
     *
     * Applying a voucher or giftcard in the checkout creates a transaction for the cart amount with
     * the reserved order number as invoice number, also when the gateway refuses it straight away
     * (unknown code, no balance). The shop stores that refused attempt as a group transaction without
     * a partial payment relation and with the failed status. Its failed push can arrive, or be retried,
     * after the order was placed and paid with other vouchers or methods; it says nothing about that
     * order's payment.
     *
     * @return bool
     */
    protected function isRejectedPartialPaymentAttempt(): bool
    {
        if (!in_array(
            $this->pushTransactionType->getStatusKey(),
            $this->buckarooStatusCode->getFailedStatuses(),
            true
        )) {
            return false;
        }

        $transactionKey = $this->pushRequest->getTransactions();
        if (empty($transactionKey) || !empty($this->pushRequest->getRelatedtransactionPartialpayment())) {
            return false;
        }

        if ($this->payment !== null
            && $transactionKey === $this->payment->getAdditionalInformation(
                BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
            )
        ) {
            return false;
        }

        return $this->isRefusedPartialPaymentRecord(
            $this->groupTransaction->getGroupTransactionByTrxId($transactionKey)
        );
    }

    /**
     * Whether the stored group transaction is a voucher or giftcard the gateway refused when applied
     *
     * A part of a split payment is stored with the partialpayment relation, and a voucher or giftcard
     * that paid the whole cart is stored with the success status; neither is a refused attempt.
     *
     * @param mixed $record
     *
     * @return bool
     */
    private function isRefusedPartialPaymentRecord($record): bool
    {
        return $record instanceof GroupTransaction
            && $record->getEntityId()
            && $record->getType() !== 'partialpayment'
            && (int)$record->getData('status') !== BuckarooStatusCode::SUCCESS
            && $this->getPartialPaymentMethods()->isPartialPayment((string)$record->getData('servicecode'));
    }

    /**
     * Confirm the push of a refused voucher or giftcard attempt without changing the order
     *
     * Answering with an error makes Buckaroo retry the push, so it is confirmed instead.
     *
     * @return bool
     */
    protected function acknowledgeRejectedPartialPaymentAttempt(): bool
    {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - Push of a refused partial payment attempt acknowledged without changing the order'
            . ' | Order: %s | Transaction: %s | Status: %s',
            __METHOD__,
            __LINE__,
            $this->order->getIncrementId(),
            $this->pushRequest->getTransactions(),
            $this->pushRequest->getStatusCode()
        ));

        return true;
    }

    /**
     * Checks if the push request is a group transaction
     *
     * @return bool
     */
    protected function isGroupTransactionPart()
    {
        if ($this->pushRequest->getTransactions() !== null) {
            $groupTransaction = $this->groupTransaction->getGroupTransactionByTrxId(
                $this->pushRequest->getTransactions()
            );
            if ($groupTransaction->getType() == 'partialpayment') {
                return true;
            }
        }
        return false;
    }

    /**
     * Update the status of an existing group transaction.
     *
     * @throws Exception
     */
    protected function savePartGroupTransaction(): void
    {
        $groupTransaction = $this->groupTransaction->getGroupTransactionByTrxId($this->pushRequest->getTransactions());

        // Only update if transaction exists and has an entity_id (not empty)
        if ($groupTransaction instanceof GroupTransaction && $groupTransaction->getEntityId()) {
            $groupTransaction->setData('status', $this->pushRequest->getStatusCode());
            $this->groupTransactionResource->save($groupTransaction);

            $this->logger->addDebug(sprintf(
                '[GROUP_TRANSACTION] | [Push] | [%s:%s] - Updated group transaction status | Key: %s | Status: %s',
                __METHOD__,
                __LINE__,
                $this->pushRequest->getTransactions(),
                $this->pushRequest->getStatusCode()
            ));
        }
    }

    /**
     * Save a new group transaction if needed
     *
     * For mixed payments, this ensures all payment methods (not just giftcards)
     * are saved to the group_transaction table for proper refund handling.
     *
     * @return void
     */
    protected function saveNewGroupTransactionIfNeeded(): void
    {
        // Validate required data
        if (!$this->hasRequiredGroupTransactionData()) {
            return;
        }

        // Check if this transaction is already saved to prevent duplicates
        if ($this->isGroupTransactionAlreadySaved()) {
            return;
        }

        // Create and save the transaction using typed method (Magento best practice)
        try {
            $amount = $this->pushRequest->getAmount() ?? $this->pushRequest->getAmountDebit();

            $this->groupTransaction->createGroupTransaction(
                $this->pushRequest->getInvoiceNumber(),
                $this->pushRequest->getTransactions(),
                $this->pushRequest->getTransactionMethod(),
                $this->pushRequest->getCurrency(),
                (float)$amount,
                (int)$this->pushRequest->getStatusCode(),
                $this->pushRequest->getRelatedtransactionPartialpayment(),
                'partialpayment',
                (int)$this->order->getQuoteId() ?: null
            );
        } catch (Exception $e) {
            $this->logger->addError(sprintf(
                '[GROUP_TRANSACTION] | [Push] | [%s:%s] - ERROR saving group transaction: %s',
                __METHOD__,
                __LINE__,
                $e->getMessage()
            ));
        }
    }

    /**
     * Check if required data is present for group transaction
     *
     * @return bool
     */
    private function hasRequiredGroupTransactionData(): bool
    {
        // Basic requirements
        if (!$this->pushRequest->getTransactions() || !$this->pushRequest->getInvoiceNumber()) {
            return false;
        }

        // Only for mixed/partial payments with relatedtransaction
        return (bool)$this->pushRequest->getRelatedtransactionPartialpayment();
    }

    /**
     * Check if group transaction is already saved
     *
     * @return bool
     */
    private function isGroupTransactionAlreadySaved(): bool
    {
        $existingTransaction = $this->groupTransaction->getGroupTransactionByTrxId(
            $this->pushRequest->getTransactions()
        );

        return $existingTransaction && $existingTransaction->getEntityId();
    }

    /**
     * Check if this is a group transaction part
     *
     * @return true
     */
    protected function canProcessPostData()
    {
        return true;
    }

    /**
     * Checks if the payment is a partial payment using a gift card.
     *
     * @throws LocalizedException
     *
     * @return bool
     */
    protected function giftcardPartialPayment(): bool
    {
        if ($this->payment->getMethod() != Giftcards::CODE
            || (!empty($this->pushRequest->getAmount())
                && $this->pushRequest->getAmount() >= $this->order->getGrandTotal())
            || empty($this->pushRequest->getRelatedtransactionPartialpayment())
        ) {
            return false;
        }

        if ($this->groupTransaction->isGroupTransaction($this->pushRequest->getInvoiceNumber())) {
            return false;
        }

        if ($this->pushTransactionType->getTransactionType() != PushTransactionType::BUCK_PUSH_GROUPTRANSACTION_TYPE) {
            $this->payment->setAdditionalInformation(
                BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY,
                $this->pushRequest->getRelatedtransactionPartialpayment()
            );

            $this->addGiftcardPartialPaymentToPaymentInformation();
        }

        return true;
    }

    /**
     * Adds the gift card partial payment information to the payment's additional information.
     */
    protected function addGiftcardPartialPaymentToPaymentInformation()
    {
        $payment = $this->order->getPayment();

        $transactionAmount = $this->pushRequest->getAmount();
        $transactionStatus = $this->pushRequest->getStatusCode();
        $transactionKey = $this->pushRequest->getTransactions();
        $transactionMethod = $this->pushRequest->getTransactionMethod();

        $transactionData = $payment->getAdditionalInformation(BuckarooAdapter::BUCKAROO_ALL_TRANSACTIONS);

        $transactionArray = [];
        if (is_array($transactionData) && count($transactionData) > 0) {
            $transactionArray = $transactionData;
        }

        if (!empty($transactionKey) && $transactionAmount > 0) {
            $transactionArray[$transactionKey] = [$transactionMethod, $transactionAmount, $transactionStatus];

            $payment->setAdditionalInformation(
                BuckarooAdapter::BUCKAROO_ALL_TRANSACTIONS,
                $transactionArray
            );
        }
    }

    /**
     * Process the push according the response status
     *
     * @throws LocalizedException
     *
     * @return bool
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    protected function processPushByStatus(): bool
    {
        $newStatus = $this->getNewStatus();
        $statusKey = $this->pushTransactionType->getStatusKey();
        $statusMessage = $this->pushTransactionType->getStatusMessage();

        if ($statusKey == 'BUCKAROO_MAGENTO2_STATUSCODE_SUCCESS') {
            return $this->processSucceededPush($newStatus, $statusMessage);
        }

        if (in_array($statusKey, $this->buckarooStatusCode->getFailedStatuses())) {
            return $this->processFailedPush($newStatus, $statusMessage);
        }

        if (in_array($statusKey, $this->buckarooStatusCode->getPendingStatuses())) {
            return $this->processPendingPaymentPush($newStatus, $statusMessage);
        }

        if ((int)$this->pushTransactionType->getStatusCode() !== 0) {
            $this->orderRequestService->setOrderNotificationNote($statusMessage);
        }

        return true;
    }

    /**
     * Get the new order status based on the push request status code
     *
     * @return string
     * @throws LocalizedException
     */
    protected function getNewStatus()
    {
        return $this->orderStatusFactory->get($this->pushRequest->getStatusCode(), $this->order);
    }

    /**
     * Process the successful push response from Buckaroo and update the order accordingly.
     *
     * @param string $newStatus
     * @param string $message
     *
     * @throws LocalizedException
     *
     * @return bool
     */
    public function processSucceededPush(string $newStatus, string $message): bool
    {
        $succeeded = $this->applySucceededPush($newStatus, $message);

        if (!$succeeded && !$this->order->hasInvoices() && (float)$this->order->getTotalPaid() < 0.01) {
            // Nothing was recorded for a payment Buckaroo reports as successful (for example the order was
            // cancelled meanwhile). Refuse the push so Buckaroo sends it again instead of it being lost.
            throw new BuckarooException(__(
                'The successful payment for order %1 could not be applied yet, send the push again later',
                $this->order->getIncrementId()
            ));
        }

        if ($succeeded) {
            // Sent last on purpose: the order email is gated on the order's state, so it has to see
            // the state this push settled on rather than an in-progress one.
            $this->sendOrderEmail();
        }

        return $succeeded;
    }

    /**
     * Apply the successful push to the order: reservation number, invoice, state and status.
     *
     * @param string $newStatus
     * @param string $message
     *
     * @throws Exception
     *
     * @return bool
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    protected function applySucceededPush(string $newStatus, string $message): bool
    {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - Process the successful push response from Buckaroo | newStatus: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export($newStatus)
        ));

        $this->setBuckarooReservationNumber();

        $paymentDetails = $this->getPaymentDetails($message);
        $paymentDetails['state'] = Order::STATE_PROCESSING;
        $paymentDetails['newStatus'] = $newStatus;

        $this->setSpecificPaymentDetails();

        $this->dontSaveOrderUponSuccessPush = false;

        // Handle capture transactions sent by Buckaroo
        if ($this->isCaptureTransaction()) {
            // Build capture description using current amount context
            $amount = $this->order->getBaseTotalDue();
            $amountCurrency = $this->order->getBaseCurrencyCode();
            if (!empty($this->pushRequest->getAmount())) {
                $amount = (float)$this->pushRequest->getAmount();
                $amountCurrency = $this->getPaymentCurrencyCode();
            }

            // Check if invoice should be created on shipment instead
            // First, try to read from payment's additional_information (set during order placement)
            $invoiceHandlingMode = $this->order->getPayment()->getAdditionalInformation(
                InvoiceHandlingOptions::INVOICE_HANDLING
            );

            if ($invoiceHandlingMode === null || $invoiceHandlingMode === '') {
                $invoiceHandlingMode = $this->detectInvoiceHandlingMode();
            }

            if ($invoiceHandlingMode == InvoiceHandlingOptions::SHIPMENT) {
                return $this->handleCaptureWithDeferredInvoicing($amount, $message, $newStatus, $amountCurrency);
            }

            $description = __('Capture status: %1', '<strong>' . __($message) . '</strong>') . '<br/>'
                . __('Total amount of %1 has been captured.', $this->formatCommentAmount($amount, $amountCurrency));

            if (!$this->saveInvoice()) {
                $this->logger->addDebug(sprintf('[%s:%s] - CAPTURE_INVOICE_FAILED', __METHOD__, __LINE__));
                return false;
            }

            // A partial capture makes Magento flag the payment as fraudulent and move the order to
            // payment review. Forcing STATE_PROCESSING here would hide that: the order would read as
            // paid while no invoice exists and the full amount is still due.
            if ($this->payment->getIsFraudDetected()) {
                return $this->keepOrderInPaymentReview($description);
            }

            $this->orderRequestService->updateOrderStatus(
                Order::STATE_PROCESSING,
                $newStatus,
                $description
            );
            // updateOrderStatus persisted the order; skip the final save in processPush
            $this->dontSaveOrderUponSuccessPush = true;
            $this->logger->addDebug(sprintf('[%s:%s] - CAPTURE_COMPLETE', __METHOD__, __LINE__));
            return true;
        }

        if ($this->canPushInvoice()) {
            $saveInvoice = $this->invoiceShouldBeSaved($paymentDetails);
            if ($saveInvoice && !$this->saveInvoice()) {
                return false;
            }
        }

        $this->processSucceededPushAuthorization();

        // Apply and save single giftcard metadata before order status update (redirect payment path)
        $this->applyAndSavePendingSingleGiftcardInfo('redirect');

        // Same as for a capture: a payment that does not settle the order leaves no invoice and the
        // payment flagged, so the order must not move to processing.
        if ($this->payment->getIsFraudDetected()) {
            return $this->keepOrderInPaymentReview(
                __('Payment Push Status: %1', '<strong>' . __($message) . '</strong>') . '<br/>'
                . __(
                    'The received amount of %1 does not settle the order. The order is held for review.',
                    $this->formatCommentAmount((float)$this->pushRequest->getAmount(), $this->getPaymentCurrencyCode())
                )
            );
        }

        $this->orderRequestService->updateOrderStatus(
            $paymentDetails['state'],
            $paymentDetails['newStatus'],
            $paymentDetails['description']
        );
        // updateOrderStatus persisted the order; skip the final save in processPush
        $this->dontSaveOrderUponSuccessPush = true;

        return true;
    }

    /**
     * Keep the order in payment review after Magento flagged the payment as suspected fraud.
     *
     * @param string $description
     *
     * @throws Exception
     *
     * @return bool
     */
    protected function keepOrderInPaymentReview(string $description): bool
    {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - FRAUD_DETECTED - keeping order in payment review | order: %s',
            __METHOD__,
            __LINE__,
            $this->order->getIncrementId()
        ));

        $this->orderRequestService->updateOrderStatus(
            Order::STATE_PAYMENT_REVIEW,
            Order::STATUS_FRAUD,
            $description
        );
        $this->dontSaveOrderUponSuccessPush = true;

        return true;
    }

    /**
     * Process succeeded in push authorization.
     *
     * @throws Exception
     */
    protected function processSucceededPushAuthorization(): void
    {
        $authPpaymentMethods = [
            Afterpay::CODE,
            Afterpay2::CODE,
            Afterpay20::CODE,
            Creditcard::CODE,
            Klarnakp::CODE,
            Wero::CODE
        ];

        if (in_array($this->payment->getMethod(), $authPpaymentMethods)
            && (($this->payment->getMethod() == Klarnakp::CODE
                    || (
                        !empty($this->pushRequest->getTransactionType())
                        && in_array($this->pushRequest->getTransactionType(), ['I038', 'I880'])
                    )
                ) && ((int)$this->pushRequest->getStatusCode() === BuckarooStatusCode::SUCCESS))
        ) {
            // Check if order is in a valid state to be updated to processing
            $validStatesForProcessing = [
                Order::STATE_NEW,
                Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW
            ];

            if (!in_array($this->order->getState(), $validStatesForProcessing)) {
                $this->logger->addDebug(sprintf(
                    '[%s:%s] - Skip setting order to processing, current state: %s is not valid for processing transition',
                    __METHOD__,
                    __LINE__,
                    $this->order->getState()
                ));
                return;
            }

            $this->logger->addDebug(sprintf(
                '[%s:%s] - Process succeeded push authorization | paymentMethod: %s',
                __METHOD__,
                __LINE__,
                LogSanitizer::export($this->payment->getMethod())
            ));

            // Persisted by the updateOrderStatus save that follows in processSucceededPush
            $this->order->setState(Order::STATE_PROCESSING);
        }
    }

    /**
     * Set Buckaroo reservation number for Klarna payments
     *
     * @return bool
     */
    protected function setBuckarooReservationNumber(): bool
    {
        return false;
    }

    /**
     * Send Order email if was not sent
     *
     * @throws LocalizedException
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    protected function sendOrderEmail(): void
    {
        $store = $this->order->getStore();
        $paymentMethod = $this->payment->getMethodInstance();

        // Check if order is or will be in a canceled/failed state
        if ($this->order->isCanceled() || $this->order->getState() === Order::STATE_CANCELED) {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Skip sending order email: Order is canceled');
            return;
        }

        // For Riverty/Afterpay payments, check if this is an authorization-only transaction
        // These payments may be canceled by risk assessment after initial success
        $afterpayMethods = [
            Afterpay::CODE,   // buckaroo_magento2_afterpay
            Afterpay2::CODE,  // buckaroo_magento2_afterpay2
            Afterpay20::CODE  // buckaroo_magento2_afterpay20 (Riverty)
        ];

        if (in_array($paymentMethod->getCode(), $afterpayMethods)) {
            // Check if this is a capture transaction (these are safe to send emails for)
            $isCapture = $this->isCaptureTransaction();

            if (!$isCapture) {
                // Check if this is an authorization (not capture) transaction
                $transactionType = $this->pushRequest->getTransactionType();
                $isAuthorizationOnly = !empty($transactionType) && in_array($transactionType, ['I038', 'I880']);

                if ($isAuthorizationOnly) {
                    $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Skip sending order email for Riverty/Afterpay authorization-only transaction (wait for capture to avoid sending email for orders that may be canceled by risk assessment)');
                    return;
                }
            } else {
                $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Capture transaction detected for Riverty/Afterpay - will send order email if not already sent');
            }
        }

        if (!$this->order->getEmailSent()
            && ($this->configAccount->getOrderConfirmationEmail($store)
                || $paymentMethod->getConfigData('order_email', $store)
            )
        ) {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Send order email');
            $syncMode = (bool)$this->configAccount->getOrderConfirmationEmailSync($store);
            $this->orderRequestService->sendOrderEmail($this->order, $syncMode);
        } else {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Skip sending order email (EmailSent: ' . ($this->order->getEmailSent() ? 'Yes' : 'No') . ')');
        }
    }

    /**
     * Determines if the invoice can be pushed based on the payment action and invoice handling mode.
     *
     * @return bool
     * @throws LocalizedException
     */
    protected function canPushInvoice(): bool
    {
        if ($this->payment->getMethodInstance()->getConfigData('payment_action') == 'authorize') {
            // For authorize payments with shipment-based invoicing, allow processing to set the flag.
            // Fall back to config when the payment additional_information flag is not set yet
            // (otherwise saveInvoice() never runs and the flag is never persisted).
            $invoiceHandlingMode = $this->order->getPayment()->getAdditionalInformation(
                InvoiceHandlingOptions::INVOICE_HANDLING
            );

            if ($invoiceHandlingMode === null || $invoiceHandlingMode === '') {
                $invoiceHandlingMode = $this->detectInvoiceHandlingMode();
            }

            return ($invoiceHandlingMode == InvoiceHandlingOptions::SHIPMENT);
        }

        return true;
    }

    /**
     * Amount to register against the payment for this capture.
     *
     * @return float
     */
    protected function resolveCaptureNotificationAmount(): float
    {
        $capturedAmount = $this->pushRequest->getAmount();

        // A push without a positive amount does not settle anything
        if (!is_numeric($capturedAmount) || $capturedAmount <= 0) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Push carries no positive amount | order: %s | amount: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                LogSanitizer::export($capturedAmount)
            ));

            return 0.0;
        }

        if ($this->payment->isSameCurrency()) {
            return $this->toBaseCurrencyAmount((float)$capturedAmount);
        }

        return (float)$this->order->getBaseTotalDue();
    }

    /**
     * Flag the payment for review when a collected payment does not settle the order
     *
     * With the invoice created on shipment no capture is registered yet, so the amount check Magento does on
     * registerCaptureNotification() does not run. The same check is applied here.
     *
     * @return void
     */
    protected function flagPaymentThatDoesNotSettleTheOrder(): void
    {
        if (!$this->checksSettlementOnShipment()) {
            return;
        }

        $amount = $this->resolveCaptureNotificationAmount();
        if ($this->payment->isCaptureFinal($amount)) {
            return;
        }

        $this->logger->addDebug(sprintf(
            '[%s:%s] - Payment does not settle the order, invoice on shipment | order: %s | amount: %s',
            __METHOD__,
            __LINE__,
            $this->order->getIncrementId(),
            $amount
        ));
        $this->payment->setIsFraudDetected(true);
    }

    /**
     * Whether a payment is checked against the order total when the invoice is created on shipment
     *
     * An authorization is not: it is captured, for the invoiced amount, when the order is shipped.
     *
     * @return bool
     */
    protected function checksSettlementOnShipment(): bool
    {
        return $this->payment->getMethodInstance()->getConfigData('payment_action') !== 'authorize';
    }

    /**
     * Express a pushed amount in the base currency, in which Magento registers captures.
     *
     * Buckaroo charges and reports the order currency. A payment covering the amount due in that
     * currency settles the base amount due; a smaller one is converted at the order's rate. An
     * amount in a currency that is neither the order's nor the base currency counts for nothing.
     *
     * @param float $amount
     *
     * @return float
     */
    protected function toBaseCurrencyAmount(float $amount): float
    {
        $currency = strtoupper((string)$this->pushRequest->getCurrency());
        $baseCurrency = strtoupper((string)$this->order->getBaseCurrencyCode());

        if ($currency === '' || $currency === $baseCurrency) {
            return $amount;
        }

        if ($currency !== strtoupper((string)$this->order->getOrderCurrencyCode())) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Push currency %s matches neither the order nor the base currency | order: %s',
                __METHOD__,
                __LINE__,
                $currency,
                $this->order->getIncrementId()
            ));

            return 0.0;
        }

        if ($this->helper->areEqualAmounts($amount, (float)$this->order->getTotalDue())) {
            return (float)$this->order->getBaseTotalDue();
        }

        $rate = (float)$this->order->getBaseToOrderRate();

        return $rate > 0 ? round($amount / $rate, 2) : 0.0;
    }

    /**
     * Saves the invoice for the order if applicable.
     *
     * @throws LocalizedException
     *
     * @return bool True if the invoice was saved, false otherwise.
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    protected function saveInvoice(): bool
    {
        $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Save Invoice');

        if (!$this->forceInvoice
            && (!$this->order->canInvoice() || $this->order->hasInvoices())) {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Order can not be invoiced');

            return false;
        }

        $this->addTransactionData();

        $invoiceHandlingMode = $this->detectInvoiceHandlingMode();
        $useShipmentMode = ($invoiceHandlingMode == InvoiceHandlingOptions::SHIPMENT);

        if ($useShipmentMode) {
            // In shipment mode, record the payment as authorized but don't capture yet
            // Store the invoice handling setting for later use
            $this->payment->setAdditionalInformation(
                InvoiceHandlingOptions::INVOICE_HANDLING,
                InvoiceHandlingOptions::SHIPMENT
            );
            $this->flagPaymentThatDoesNotSettleTheOrder();
            $this->paymentRepository->save($this->payment);
            return true;
        }

        $this->payment->registerCaptureNotification($this->resolveCaptureNotificationAmount());
        $this->paymentRepository->save($this->payment);

        $transactionKey = $this->getTransactionKey();

        if (strlen($transactionKey) <= 0) {
            return true;
        }

        $klarnaPaymentMethods = ['buckaroo_magento2_klarnakp', 'buckaroo_magento2_klarna'];
        if (in_array($this->payment->getMethod(), $klarnaPaymentMethods)) {
            $this->payment->setAdditionalInformation('buckaroo_capture_transaction_key', $transactionKey);
            $this->payment->setAdditionalInformation('buckaroo_already_captured', true);
            $this->paymentRepository->save($this->payment);
        }

        /** @var Invoice $invoice */
        foreach ($this->order->getInvoiceCollection() as $invoice) {
            if (empty($invoice->getTransactionId())) {
                $invoice->setTransactionId($transactionKey);
                $this->invoiceRepository->save($invoice);
            }

            if (!empty($this->pushRequest->getInvoiceNumber())
                && $this->groupTransaction->isGroupTransaction($this->pushRequest->getInvoiceNumber())) {
                $this->logger->addDebug(
                    '[' . __METHOD__ . ':' . __LINE__ . '] - Set invoice state PAID group transaction'
                );
                $invoice->setState(Invoice::STATE_PAID);
            }

            if (!$invoice->getEmailSent() && $this->configAccount->getInvoiceEmail($this->order->getStore())) {
                $this->persistNewInvoice($invoice);
                $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Send Invoice Email ');
                $this->orderRequestService->sendInvoiceEmail($invoice, true);
            }
        }

        $this->order->setIsInProcess(true);
        $this->orderRepository->save($this->order);

        $this->dontSaveOrderUponSuccessPush = true;

        return true;
    }

    /**
     * Save the invoice this push created, so its email shows the invoice number.
     *
     * Magento leaves the new invoice to the order save, which comes after the email, and only the
     * save assigns the number. As in Observer\SendInvoiceMail, the invoice then records that it
     * exists: the order save writes it again, and core observers that recognise a new invoice by its
     * empty original data (stock deduction for virtual items, invoiced store credit, gift card and
     * reward amounts) would otherwise process it twice.
     *
     * @param Invoice $invoice
     *
     * @return void
     */
    private function persistNewInvoice(Invoice $invoice): void
    {
        if ($invoice->getId()) {
            return;
        }

        $this->invoiceRepository->save($invoice);
        $invoice->setOrigData();
    }

    /**
     * Adds transaction data to the order payment with the given transaction key and data.
     *
     * @param string $transactionKey
     * @param array  $data
     *
     * @throws LocalizedException
     * @throws Exception
     *
     * @return Payment
     */
    public function addTransactionData(string $transactionKey = '', array $data = []): Payment
    {
        $this->payment = $this->order->getPayment();
        $transactionKey = $transactionKey ?: $this->getTransactionKey();

        if (strlen($transactionKey) <= 0) {
            throw new BuckarooException(__('There was no transaction ID found'));
        }

        /**
         * Save the transaction's response as additional info for the transaction.
         */
        $postData = $data ?: $this->pushRequest->getData();
        $rawInfo = $this->helper->getTransactionAdditionalInfo($postData);

        $this->payment->setTransactionAdditionalInfo(Transaction::RAW_DETAILS, $rawInfo);

        $rawDetails = $this->payment->getAdditionalInformation(Transaction::RAW_DETAILS) ?: [];
        $rawDetails[$transactionKey] = $rawInfo;
        $this->payment->setAdditionalInformation(Transaction::RAW_DETAILS, $rawDetails);

        /**
         * Save the payment's transaction key.
         */
        $this->payment->setTransactionId($transactionKey);
        $this->payment->setParentTransactionId($this->resolveParentTransactionId($transactionKey));
        $this->preserveOriginalTransactionKey($transactionKey);

        return $this->payment;
    }

    /**
     * Determines the parent transaction ID for the payment.
     *
     * @param string $transactionKey
     *
     * @return string
     */
    private function resolveParentTransactionId(string $transactionKey): string
    {
        $reauthTransactionId = $this->payment->getAdditionalInformation('buckaroo_reauth_transaction_id');
        $originalTransactionKey = $this->payment->getAdditionalInformation(
            BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
        );

        $parentTransactionId = $reauthTransactionId ?: $originalTransactionKey ?: $transactionKey;

        if ($reauthTransactionId) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Using reauth transaction ID as parent for capture: %s (original: %s)',
                __METHOD__,
                __LINE__,
                $reauthTransactionId,
                $transactionKey
            ));
        }

        return $parentTransactionId;
    }

    /**
     * Preserves the original (authorization) transaction key on the payment.
     *
     * Only sets the key if it has not been recorded yet, so a capture push cannot overwrite it.
     *
     * @param string $transactionKey
     *
     * @return void
     * @throws LocalizedException
     */
    private function preserveOriginalTransactionKey(string $transactionKey): void
    {
        $originalKey = BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY;
        if (!$this->payment->getAdditionalInformation($originalKey) && strlen($transactionKey) > 0) {
            $this->payment->setAdditionalInformation($originalKey, $transactionKey);
        }
    }

    /**
     * Process the failed push response from Buckaroo and update the order accordingly.
     *
     * @param string $newStatus
     * @param string $message
     *
     * @throws LocalizedException
     *
     * @return bool
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    public function processFailedPush(string $newStatus, string $message): bool
    {
        $this->logger->addDebug(sprintf(
            '[%s:%s] - Process the failed push response from Buckaroo | newStatus: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export($newStatus)
        ));

        if ($this->order->getState() === Order::STATE_PROCESSING) {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Do not update to failed if we had a success');
            return false;
        }

        if ($this->order->hasInvoices()) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Skipping failed push: order %s already has an invoice',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
            return false;
        }

        $description = (string)__('Payment Push Status: %1', __($message));

        if (!empty($this->pushRequest->getServiceAntifraudAction())) {
            $description .= ' ' . $this->pushRequest->getServiceAntifraudAction() .
                ' ' . $this->pushRequest->getServiceAntifraudCheck() .
                ' ' . $this->pushRequest->getServiceAntifraudDetails();
        }

        $store = $this->order->getStore();

        $buckarooCancelOnFailed = $this->configAccount->getCancelOnFailed($store);

        $payment = $this->order->getPayment();

        if ($buckarooCancelOnFailed && $this->order->canCancel()) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Process the failed push response from Buckaroo. Cancel Order: %s',
                __METHOD__,
                __LINE__,
                $message
            ));

            // setting parameter which will cause to stop the cancel process on
            $methods = [
                'buckaroo_magento2_afterpay',
                'buckaroo_magento2_afterpay2',
                'buckaroo_magento2_klarna',
                'buckaroo_magento2_klarnakp'
            ];
            if (in_array($payment->getMethodInstance()->getCode(), $methods)) {
                $payment->setAdditionalInformation('buckaroo_failed_authorize', 1);
                $this->paymentRepository->save($payment);
            }

            // Check if we should skip void request (no successful transaction to void)
            // This prevents "Gateway rejected the transaction" error when canceling failed payments
            $methodInstance = $payment->getMethodInstance();
            $methodInstanceClass = get_class($methodInstance);
            $shouldSkipVoid = $this->shouldSkipVoidForFailedPush($payment);

            $originalRequestOnVoid = null;
            if ($shouldSkipVoid) {
                $originalRequestOnVoid = $methodInstanceClass::$requestOnVoid;
                $methodInstanceClass::$requestOnVoid = false;
            }

            try {
                try {
                    if (!$this->orderManagement->cancel((int)$this->order->getId())) {
                        $this->logger->addDebug(sprintf(
                            '[%s:%s] - Order %s could not be canceled through OrderManagement',
                            __METHOD__,
                            __LINE__,
                            $this->order->getIncrementId()
                        ));
                    }
                } finally {
                    // Restore the original flag value to avoid side effects
                    if ($originalRequestOnVoid !== null) {
                        $methodInstanceClass::$requestOnVoid = $originalRequestOnVoid;
                    }
                }

                // OrderManagement cancels and saves its own order instance; reload the
                // shared one so the steps below don't persist pre-cancellation state
                $this->orderRequestService->loadOrder();

                // On the refreshed instance so it survives the reload; persisted by the
                // updateOrderStatus save below
                $this->order->addCommentToStatusHistory(
                    'Payment failed. Canceling order due to payment failure: ' . $message
                );

                if (!$this->isMagentoGiftCardRefundActive()) {
                    $this->giftCardRefundService->refund($this->order);
                }

                $this->orderRequestService->updateOrderStatus(Order::STATE_CANCELED, $newStatus, $description);
            } catch (\Throwable $th) {
                $this->logger->addError(sprintf(
                    '[%s:%s] - Process failed push from Buckaroo. Cancel Order| [ERROR]: %s',
                    __METHOD__,
                    __LINE__,
                    $th->getMessage()
                ));

                // Answer with an error so Buckaroo retries, unless the order did get canceled and only a later
                // step (history comment, giftcard refund, status) failed: a retry would find it canceled anyway
                if (!$this->isOrderCanceledAfterError()) {
                    throw $th;
                }
            }

            return true;
        }

        // Add clear failure message to order history
        $this->order->addCommentToStatusHistory((string)__('Payment failed: %1', __($message)));

        $this->orderRequestService->updateOrderStatus(Order::STATE_CANCELED, $newStatus, $description);

        return true;
    }

    /**
     * Re-read the order after a failed cancel and tell whether it is canceled
     *
     * @return bool
     */
    private function isOrderCanceledAfterError(): bool
    {
        try {
            $this->orderRequestService->loadOrder();
        } catch (\Throwable $th) {
            return false;
        }

        return $this->order->getState() === Order::STATE_CANCELED;
    }

    /**
     * Transfer payment methods receive status pending for success order
     *
     * @param string|false|null $newStatus
     * @param string            $statusMessage
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     *
     * @throws Exception
     *
     * @return bool
     */
    protected function processPendingPaymentPush($newStatus, string $statusMessage): bool
    {
        if (!$this->canProcessPendingPush()) {
            return true;
        }

        if ($this->order->hasInvoices() || (float)$this->order->getTotalPaid() >= 0.01) {
            // Pushes can arrive out of order once Buckaroo retries them: a pending status that comes in
            // after the payment was recorded must not move the order back to pending payment.
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Pending push ignored: order %s is already paid',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
            return true;
        }

        $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Process Pending Push');

        $this->processPendingPaymentEmail();
        $description = $this->buildPendingPaymentDescription($statusMessage);
        $this->orderRequestService->updateOrderStatus(Order::STATE_PENDING_PAYMENT, $newStatus, $description);

        return true;
    }

    /**
     * Process email sending for pending payment push
     *
     * @throws LocalizedException
     */
    private function processPendingPaymentEmail(): void
    {
        $store = $this->order->getStore();
        $paymentMethod = $this->payment->getMethodInstance();
        $orderIsCanceledOrWillBeCanceled = $this->order->isCanceled() || $this->order->getState() === Order::STATE_CANCELED;

        $statusCode = $this->pushRequest->getStatusCode();

        if ($this->shouldSendPendingPaymentEmail($orderIsCanceledOrWillBeCanceled, $store, $paymentMethod)) {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Process Pending Push - SEND EMAIL (Pending Status: ' . $statusCode . ')');
            $this->orderRequestService->sendOrderEmail($this->order);
        } else {
            $this->logger->addDebug('[' . __METHOD__ . ':' . __LINE__ . '] - Process Pending Push - SKIP EMAIL (Status: ' . $statusCode . ', EmailSent: ' . ($this->order->getEmailSent() ? 'Yes' : 'No') . ', OrderCanceled: ' . ($orderIsCanceledOrWillBeCanceled ? 'Yes' : 'No') . ')');
        }
    }

    /**
     * Check if a pending payment email should be sent
     *
     * This path is only reachable for methods where canProcessPendingPush() is true
     * (Transfer, SEPA Direct Debit, PayPerEmail); for those a pending status
     * (790/791/792) is the expected "order placed" signal, so the confirmation
     * email must be sent unless the order is canceled.
     *
     * @param bool  $orderIsCanceledOrWillBeCanceled
     * @param mixed $store
     * @param mixed $paymentMethod
     *
     * @return bool
     */
    private function shouldSendPendingPaymentEmail(bool $orderIsCanceledOrWillBeCanceled, $store, $paymentMethod): bool
    {
        return !$this->order->getEmailSent()
            && !$orderIsCanceledOrWillBeCanceled
            && (
                $this->configAccount->getOrderConfirmationEmail($store)
                || $paymentMethod->getConfigData('order_email', $store)
            );
    }

    /**
     * Build description for pending payment
     *
     * @param string $statusMessage
     *
     * @throws LocalizedException
     *
     * @return string
     */
    private function buildPendingPaymentDescription(string $statusMessage): string
    {
        $description = (string)__('Payment Push Status: %1', __($statusMessage));
        $transferDetails = $this->getTransferDetails();

        if (!empty($transferDetails)) {
            $this->payment->setAdditionalInformation('transfer_details', $transferDetails);
            foreach ($transferDetails as $key => $transferDetail) {
                // Consumer-entered values relayed by the push; the comment is rendered as HTML in admin
                $description .= '<br/><strong>' . $this->getLabel($key) . '</strong>: '
                    . $this->escaper->escapeHtml((string)$transferDetail);
            }
        }

        return $description;
    }

    /**
     * Get the order increment ID based on the invoice number or order number from push
     *
     * @return string|null
     */
    protected function getOrderIncrementId(): ?string
    {
        $brqOrderId = null;

        if (!empty($this->pushRequest->getInvoiceNumber()) && strlen($this->pushRequest->getInvoiceNumber()) > 0) {
            $brqOrderId = $this->pushRequest->getInvoiceNumber();
        }

        if (!empty($this->pushRequest->getOrderNumber()) && strlen($this->pushRequest->getOrderNumber()) > 0) {
            $brqOrderId = $this->pushRequest->getOrderNumber();
        }

        return $brqOrderId;
    }

    /**
     * Get payment details for successful push
     *
     * @param string $message
     *
     * @return array
     *
     * @throws LocalizedException
     */
    protected function getPaymentDetails($message)
    {
        // Set amount
        $amount = $this->order->getTotalDue();
        $amountCurrency = $this->order->getOrderCurrencyCode();
        if (!empty($this->pushRequest->getAmount())) {
            $amount = floatval($this->pushRequest->getAmount());
            $amountCurrency = $this->getPaymentCurrencyCode();
        }

        $this->dontSaveOrderUponSuccessPush = false;

        // Check if this is shipment mode - payment authorized but not captured yet
        $invoiceHandlingMode = $this->order->getPayment()->getAdditionalInformation(
            InvoiceHandlingOptions::INVOICE_HANDLING
        );
        if ($invoiceHandlingMode === null || $invoiceHandlingMode === '') {
            $invoiceHandlingMode = $this->detectInvoiceHandlingMode();
        }
        $isShipmentMode = ($invoiceHandlingMode == InvoiceHandlingOptions::SHIPMENT);

        if ($this->canPushInvoice() && !$isShipmentMode) {
            $description = __('Payment Push Status: %1', '<strong>' . __($message) . '</strong>') . '<br/>';
            $amount = $this->order->getBaseTotalDue();
            $amountCurrency = $this->order->getBaseCurrencyCode();
            $description .= __('Total amount of %1 has been paid', $this->formatCommentAmount($amount, $amountCurrency));
        } else {
            $description = __('Authorization status: %1', '<strong>' . __($message) . '</strong>') . '<br/>';
            if ($isShipmentMode) {
                $description .= __(
                    'Total amount of %1 has been authorized. Payment will be captured when order is shipped.',
                    $this->formatCommentAmount($amount, $amountCurrency)
                );
            } else {
                $description .= __(
                    'Total amount of %1 has been authorized. Please create an invoice to capture the authorized amount.',
                    $this->formatCommentAmount($amount, $amountCurrency)
                );
            }
        }

        return [
            'amount' => $amount,
            'description' => $description
        ];
    }

    /**
     * Determine if the invoice should be saved based on payment details.
     *
     * @param array $paymentDetails
     *
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function invoiceShouldBeSaved(array &$paymentDetails): bool
    {
        return true;
    }

    /**
     * Get transfer details for pending payment
     *
     * @return array
     */
    protected function getTransferDetails(): array
    {
        return [];
    }

    /**
     * Determine if pending push can be processed
     *
     * @return bool
     */
    protected function canProcessPendingPush(): bool
    {
        return false;
    }

    /**
     * Set Specific Payment Details that will appear under the Payment Method Name on Order
     *
     * @throws LocalizedException
     */
    protected function setSpecificPaymentDetails(): void
    {
        $specificPaymentDetails = $this->getSpecificPaymentDetails();
        if (!empty($specificPaymentDetails)) {
            $this->payment->setAdditionalInformation('specific_payment_details', $specificPaymentDetails);
        }
    }

    /**
     * Return Specific details that will appear on order payment details in admin
     *
     * @return array
     */
    protected function getSpecificPaymentDetails(): array
    {
        return [];
    }

    /**
     * Returns label
     *
     * @param string $field
     *
     * @return Phrase
     */
    protected function getLabel(string $field)
    {
        $words = explode('_', $field);
        $transformedWords = array_map('ucfirst', $words);
        return __(implode(' ', $transformedWords));
    }

    /**
     * Check if Magento's native gift card refund observers will be triggered
     *
     * @return bool
     */
    private function isMagentoGiftCardRefundActive(): bool
    {
        try {
            // Use Buckaroo refund if Adobe Commerce gift card classes don't exist
            if (!$this->hasGiftCardAccountClasses()) {
                return false;
            }

            // Check if redirect setting will trigger Magento observers
            $failureRedirectEnabled = $this->isFailureRedirectToCheckoutEnabled();

            if (!$failureRedirectEnabled) {
                // Redirect disabled: Magento observers won't trigger, use Buckaroo refund
                return false;
            }

            // Redirect enabled: Skip Buckaroo refund to prevent duplicates
            return true;

        } catch (\Throwable $e) {
            $this->logger->addError('Gift card observer detection failed: ' . $e->getMessage() . ' - using Buckaroo fallback');
            return false;
        }
    }

    /**
     * Check if Adobe Commerce gift card classes exist
     */
    private function hasGiftCardAccountClasses(): bool
    {
        return interface_exists(\Magento\GiftCardAccount\Api\GiftCardAccountRepositoryInterface::class) &&
               class_exists(\Magento\GiftCardAccount\Observer\RevertGiftCardAccountBalance::class);
    }

    /**
     * Check if failure redirect setting is enabled (triggers Magento observers)
     */
    private function isFailureRedirectToCheckoutEnabled(): bool
    {
        return (bool) $this->configAccount->getFailureRedirectToCheckout($this->order->getStore());
    }

    /**
     * Store single giftcard payment information temporarily
     *
     * @return void
     */
    private function storeSingleGiftcardPaymentInfo(): void
    {
        // Only for giftcard payment method
        if (!$this->payment || $this->payment->getMethod() !== 'buckaroo_magento2_giftcards') {
            return;
        }

        // Only for successful transactions
        if ((int)$this->pushRequest->getStatusCode() !== $this->buckarooStatusCode::SUCCESS) {
            return;
        }

        $transactionMethod = $this->pushRequest->getTransactionMethod();

        // Only if it's an actual giftcard
        if (!$this->isActualGiftcard($transactionMethod)) {
            return;
        }

        // Store giftcard metadata temporarily - will be applied to payment right before final save
        $this->pendingSingleGiftcardInfo = [
            'servicecode' => $transactionMethod,
            'amount' => $this->pushRequest->getAmount() ?? $this->pushRequest->getAmountDebit(),
            'transaction_id' => $this->pushRequest->getTransactions(),
            'currency' => $this->pushRequest->getCurrency()
        ];

        $this->logger->addDebug(sprintf(
            '[SINGLE_GIFTCARD] | [%s:%s] - Stored single giftcard payment info temporarily | Method: %s | Amount: %s | Will be applied before final save',
            __METHOD__,
            __LINE__,
            $transactionMethod,
            $this->pushRequest->getAmount()
        ));
    }

    /**
     * Apply and save pending single giftcard payment information
     *
     * This method is called at multiple points in the push flow depending on payment type
     *
     * @param string $context Context description for logging (e.g., 'inline', 'redirect', 'capture')
     * @return void
     */
    private function applyAndSavePendingSingleGiftcardInfo(string $context = 'default'): void
    {
        if ($this->pendingSingleGiftcardInfo === null) {
            return;
        }

        try {
            // Set all giftcard metadata on payment
            $this->payment->setAdditionalInformation('single_giftcard_payment', true);
            $this->payment->setAdditionalInformation('single_giftcard_servicecode', $this->pendingSingleGiftcardInfo['servicecode']);
            $this->payment->setAdditionalInformation('single_giftcard_amount', $this->pendingSingleGiftcardInfo['amount']);
            $this->payment->setAdditionalInformation('single_giftcard_transaction_id', $this->pendingSingleGiftcardInfo['transaction_id']);
            $this->payment->setAdditionalInformation('single_giftcard_currency', $this->pendingSingleGiftcardInfo['currency']);

            // Save payment directly to ensure additional_information is persisted to database
            $this->paymentRepository->save($this->payment);

            $this->logger->addDebug(sprintf(
                '[SINGLE_GIFTCARD] | [%s:%s] - Applied and saved single giftcard info [%s] | Service: %s | Amount: %s',
                __METHOD__,
                __LINE__,
                $context,
                $this->pendingSingleGiftcardInfo['servicecode'],
                $this->pendingSingleGiftcardInfo['amount']
            ));

            // Clear pending info after successful save to prevent duplicate saves
            $this->pendingSingleGiftcardInfo = null;
        } catch (\Exception $e) {
            $this->logger->addError(sprintf(
                '[SINGLE_GIFTCARD] | [%s:%s] - Failed to save single giftcard info [%s] | Error: %s',
                __METHOD__,
                __LINE__,
                $context,
                $e->getMessage()
            ));
        }
    }

    /**
     * Check if transaction method is an actual giftcard
     *
     * @param string|null $transactionMethod
     * @return bool
     */
    private function isActualGiftcard(?string $transactionMethod): bool
    {
        if (!$transactionMethod) {
            return false;
        }

        return $this->getPartialPaymentMethods()->isPartialPayment($transactionMethod);
    }

    /**
     * Determine if void request should be skipped for failed push processing
     *
     * @param \Magento\Sales\Model\Order\Payment $payment
     * @return bool
     */
    private function shouldSkipVoidForFailedPush($payment): bool
    {
        // Skip void if there's no transaction key
        // Transaction key is only set when a successful transaction is created
        // If it's missing, there's no transaction to void at the gateway
        $transactionKey = $payment->getAdditionalInformation(
            \Buckaroo\Magento2\Gateway\Response\TransactionIdHandler::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
        );

        if (empty($transactionKey)) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Skipping void request for failed push: no transaction key found. '
                . 'Order: %s. This typically means the payment failed or was rejected before a transaction was created.',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
            return true;
        }

        if ($payment->getAdditionalInformation('buckaroo_failed_authorize')) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Skipping void request for failed push: authorization was marked as failed. '
                . 'Order: %s, Method: %s.',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $payment->getMethodInstance()->getCode()
            ));
            return true;
        }

        return false;
    }

    /**
     * Handle partial payment push notifications.
     *
     * A partial payment push represents a single leg of a group transaction (e.g. one
     * giftcard in a mixed payment). Order cancellation must NEVER happen here even when
     * the sub-transaction fails or is cancelled because:
     *
     * 1. The customer may retry the failed partial payment.
     * 2. Buckaroo always sends a separate push on the main group-transaction key when the
     *    overall transaction is definitively failed or cancelled. That push is handled by
     *    GroupTransactionPushProcessor, which is responsible for cancelling the order.
     *
     * @return bool
     * @throws LocalizedException|Exception
     */
    protected function handlePartialPaymentPush(): bool
    {
        $this->savePartGroupTransaction();
        $this->saveNewGroupTransactionIfNeeded();
        $this->addGiftcardPartialPaymentToPaymentInformation();

        $statusKey = $this->pushTransactionType->getStatusKey();

        if (in_array($statusKey, $this->buckarooStatusCode->getFailedStatuses())) {
            $this->logger->addDebug(sprintf(
                '[%s:%s] - Partial payment failed or cancelled - skipping order cancellation, '
                . 'waiting for main group transaction push | Order: %s | Status: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $statusKey
            ));

            $this->order->addCommentToStatusHistory(__(
                'A partial payment was cancelled or failed (%1). '
                . 'Waiting for the final group transaction status.',
                $this->pushTransactionType->getStatusMessage()
            ));
        }

        $this->orderRepository->save($this->order);
        return true;
    }

    /**
     * Format an amount for order comments using the currency that matches the amount.
     *
     * When the amount comes from a Buckaroo push, use the push/payment currency. When the
     * amount is taken from Magento base totals, pass the base currency code explicitly.
     *
     * @param float|string $amount
     * @param string|null $currencyCode
     * @return string
     */
    protected function formatCommentAmount($amount, ?string $currencyCode = null): string
    {
        $currencyCode = $currencyCode ?: $this->getPaymentCurrencyCode();

        if ($currencyCode === $this->order->getOrderCurrencyCode()) {
            return $this->order->getOrderCurrency()->formatTxt($amount);
        }

        if ($currencyCode === $this->order->getBaseCurrencyCode()) {
            return $this->order->getBaseCurrency()->formatTxt($amount);
        }

        return $this->currencyFactory->create()->load($currencyCode)->formatTxt($amount);
    }

    /**
     * Currency used for the Buckaroo payment / push amount.
     *
     * Prefer the currency from the current push; fall back to order currency, then base.
     *
     * @return string
     */
    protected function getPaymentCurrencyCode(): string
    {
        $currency = $this->pushRequest ? $this->pushRequest->getCurrency() : null;

        if (!empty($currency)) {
            return (string)$currency;
        }

        return (string)(
            $this->order->getOrderCurrencyCode()
            ?: $this->order->getBaseCurrencyCode()
        );
    }

    /**
     * Giftcards and the voucher, built from the giftcard collection this class already has
     *
     * @return PartialPaymentMethods
     */
    private function getPartialPaymentMethods(): PartialPaymentMethods
    {
        if ($this->partialPaymentMethods === null) {
            $this->partialPaymentMethods = new PartialPaymentMethods($this->giftcardCollection);
        }

        return $this->partialPaymentMethods;
    }
}
