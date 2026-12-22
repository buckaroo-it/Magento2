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

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface as BuckarooLogger;
use Buckaroo\Magento2\Model\BuckarooStatusCode;
use Buckaroo\Magento2\Service\Order\OrderCommentHistoryService;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Buckaroo\Magento2\Model\Idin\VerificationGuard;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\AbstractExtensibleModel;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ResourceModel\Quote as ResourceQuote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class GroupTransactionPushProcessor implements PushProcessorInterface
{
    /**
     * @var \Buckaroo\Magento2\Api\Data\PushRequestInterface
     */
    private $pushRequest;

    /**
     * @var BuckarooLogger
     */
    private $logger;

    /**
     * @var PaymentGroupTransaction
     */
    private $groupTransaction;

    /**
     * @var OrderRequestService
     */
    private $orderRequestService;

    /**
     * @var Order\Payment|Order
     */
    private $order;

    /**
     * @var OrderManagementInterface
     */
    private $orderManagement;

    /**
     * @var QuoteManagement
     */
    private $quoteManagement;

    /**
     * @var QuoteFactory
     */
    private $quoteFactory;

    /**
     * @var ResourceQuote
     */
    private $quoteResource;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @var DefaultProcessor
     */
    private $defaultProcessor;

    /**
     * @var OrderCommentHistoryService
     */
    private $orderCommentHistoryService;

    /**
     * @param PaymentGroupTransaction $groupTransaction
     * @param BuckarooLogger $logger
     * @param OrderRequestService $orderRequestService
     * @param OrderManagementInterface $orderManagement
     * @param QuoteManagement $quoteManagement
     * @param QuoteFactory $quoteFactory
     * @param ResourceQuote $quoteResource
     * @param DefaultProcessor $defaultProcessor
     * @param OrderCommentHistoryService $orderCommentHistoryService
     * @param CartRepositoryInterface $cartRepository
     *
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        PaymentGroupTransaction $groupTransaction,
        BuckarooLogger $logger,
        OrderRequestService $orderRequestService,
        OrderManagementInterface $orderManagement,
        QuoteManagement $quoteManagement,
        QuoteFactory $quoteFactory,
        ResourceQuote $quoteResource,
        DefaultProcessor $defaultProcessor,
        OrderCommentHistoryService $orderCommentHistoryService,
        CartRepositoryInterface $cartRepository
    ) {
        $this->groupTransaction = $groupTransaction;
        $this->logger = $logger;
        $this->orderRequestService = $orderRequestService;
        $this->orderManagement = $orderManagement;
        $this->quoteManagement = $quoteManagement;
        $this->quoteFactory = $quoteFactory;
        $this->quoteResource = $quoteResource;
        $this->defaultProcessor = $defaultProcessor;
        $this->orderCommentHistoryService = $orderCommentHistoryService;
        $this->cartRepository = $cartRepository;
    }

    /**
     * Whether the current push was handed to the default processor
     *
     * @var bool
     */
    private $delegatedToDefaultProcessor = false;

    /**
     * @inheritdoc
     *
     * @throws LocalizedException
     * @throws \Exception
     */
    public function processPush(PushRequestInterface $pushRequest): bool
    {
        $this->delegatedToDefaultProcessor = false;
        $this->pushRequest = $pushRequest;
        $this->order = $this->orderRequestService->getOrderByRequest($pushRequest);

        if ($this->isFailedGroupTransaction()) {
            $this->handleGroupTransactionFailed();
            return true;
        }

        if ($this->isCanceledGroupTransaction()) {
            $this->cancelGroupTransactionOrder();
            return true;
        }

        // Check if is group transaction info
        if ($this->isGroupTransactionInfo()) {
            return true;
        }

        // Skip Handle group transaction
        if ($this->skipHandlingForFailedGroupTransactions()) {
            return true;
        }

        if ($this->shouldSkipSuccessfulPartialPayment()) {
            $this->logger->addDebug(sprintf(
                '[GROUP_TRANSACTION] | [%s:%s] - Skipping successful partial payment push - ' .
                'main transaction failed or order cancelled | Order: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));
            return true;
        }

        $this->delegatedToDefaultProcessor = true;
        return $this->defaultProcessor->processPush($pushRequest);
    }

    /**
     * The received status entry stored while this push was applied, if it was handed to the default processor
     *
     * Model\Push puts it back when applying fails, so Buckaroo's retry is not taken for a duplicate.
     *
     * @return array|null
     */
    public function getRecordedTransactionStatus(): ?array
    {
        return $this->delegatedToDefaultProcessor ? $this->defaultProcessor->getRecordedTransactionStatus() : null;
    }

    /**
     * Check if is a failed transaction
     *
     * @return bool
     */
    protected function isFailedGroupTransaction(): bool
    {
        return (int)$this->pushRequest->getStatusCode() === BuckarooStatusCode::FAILED;
    }

    /**
     * Checks if the group transaction is an info transaction
     *
     * @return bool
     */
    private function isGroupTransactionInfo()
    {
        return (int)$this->pushRequest->getStatusCode() !== BuckarooStatusCode::SUCCESS;
    }

    /**
     * Check if the request is a canceled group transaction
     *
     * @return bool
     */
    public function isCanceledGroupTransaction(): bool
    {
        return (int)$this->pushRequest->getStatusCode() === BuckarooStatusCode::CANCELLED_BY_USER;
    }

    /**
     * Handle push from main group transaction fail
     */
    protected function handleGroupTransactionFailed()
    {
        try {
            $this->cancelOrder($this->pushRequest->getInvoiceNumber());
            $this->groupTransaction->setGroupTransactionsStatus(
                $this->pushRequest->getTransactions(),
                $this->pushRequest->getStatusCode()
            );

            $this->savePartGroupTransaction();
        } catch (\Throwable $th) {
            $this->logger->addError(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - Handle push group transaction fail | [ERROR]: %s',
                __METHOD__,
                __LINE__,
                $th->getMessage()
            ));
        }
    }

    /**
     * Cancel order when group transaction is canceled
     *
     * @throws LocalizedException
     */
    public function cancelGroupTransactionOrder(): void
    {
        if (is_string($this->pushRequest->getInvoiceNumber())) {
            $this->cancelOrder(
                $this->pushRequest->getInvoiceNumber(),
                'Inline giftcard order was canceled'
            );
        }
    }

    /**
     * Ship push handling for a failed transaction
     *
     * @return bool
     */
    protected function skipHandlingForFailedGroupTransactions(): bool
    {
        return
            $this->order->getId() !== null &&
            $this->order->getState() == Order::STATE_CANCELED &&
            $this->pushRequest->hasPostData('transaction_type', ['V202','V203', 'V204']);
    }

    /**
     * Cancel order for failed group transaction
     *
     * @param string $reservedOrderId
     * @param string $historyComment
     *
     * @throws LocalizedException
     */
    protected function cancelOrder(string $reservedOrderId, string $historyComment = 'Giftcard has expired'): void
    {
        $order = $this->order->loadByIncrementId($reservedOrderId);

        if ($order->getEntityId() === null) {
            $order = $this->createOrderFromQuote($reservedOrderId);
        }

        if ($order instanceof OrderInterface &&
            $order->getEntityId() !== null &&
            $order->getState() !== Order::STATE_CANCELED
        ) {
            $this->orderManagement->cancel($order->getEntityId());

            $this->orderCommentHistoryService->add($order, __($historyComment));
        }
    }

    /**
     * Create order from quote
     *
     * @param string $reservedOrderId
     *
     * @throws \Exception
     * @throws LocalizedException
     *
     * @return AbstractExtensibleModel|OrderInterface|object|null
     */
    protected function createOrderFromQuote(string $reservedOrderId)
    {
        $quote = $this->getQuoteByReservedOrderId($reservedOrderId);
        if (!$quote instanceof Quote) {
            return null;
        }

        // fix missing email validation
        if ($quote->getCustomerEmail() == null) {
            $quote->setCustomerEmail(
                $quote->getBillingAddress()->getEmail()
            );
        }

        // Payment is already done; the order must be created
        $quote->setData(VerificationGuard::FLAG_ALREADY_CHECKED, true);
        $order = $this->quoteManagement->submit($quote);

        // keep the quote active but remove the canceled order from it
        $quote->setIsActive(true);
        $quote->setOrigOrderId(0);
        $quote->setReservedOrderId(null);
        $this->cartRepository->save($quote);
        return $order;
    }

    /**
     * Get the quote that made the part-payments, or else the one with the reserved order id
     *
     * @param string $reservedOrderId
     *
     * @return Quote|null
     */
    protected function getQuoteByReservedOrderId(string $reservedOrderId): ?Quote
    {
        $quote = $this->quoteFactory->create();
        $quoteId = $this->groupTransaction->getCartOfPartPayments(
            $reservedOrderId,
            (string)$this->pushRequest->getTransactions()
        );
        if ($quoteId !== null) {
            $this->quoteResource->load($quote, $quoteId);
        } else {
            $this->quoteResource->load($quote, $reservedOrderId, 'reserved_order_id');
        }
        if (!$quote->isEmpty()) {
            return $quote;
        }

        return null;
    }

    /**
     * Save the part group transaction.
     *
     * @throws \Exception
     */
    private function savePartGroupTransaction()
    {
        // getGroupTransactionByTrxId() returns a single model (the collection's first item), not an array
        $groupTransaction = $this->groupTransaction->getGroupTransactionByTrxId($this->pushRequest->getTransactions());
        if ($groupTransaction instanceof DataObject && $groupTransaction->getEntityId()) {
            $this->groupTransaction->updateGroupTransaction([
                'entity_id' => $groupTransaction->getEntityId(),
                'status'    => $this->pushRequest->getStatusCode(),
            ]);
        }
    }

    /**
     * Check if the main/related group transaction has failed
     *
     * This is used when a partial payment SUCCESS push arrives to verify
     * if the overall transaction (remaining payment) has already failed.
     *
     * @return bool
     */
    private function isRelatedTransactionFailed(): bool
    {
        $relatedTransactionKey = $this->pushRequest->getRelatedtransactionPartialpayment();
        if (empty($relatedTransactionKey)) {
            return false;
        }

        $groupTransaction = $this->groupTransaction->getGroupTransactionByTrxId($relatedTransactionKey);
        if ($groupTransaction && $groupTransaction->getEntityId()) {
            $status = (int)$groupTransaction->getData('status');

            return in_array($status, [
                BuckarooStatusCode::FAILED,
                BuckarooStatusCode::VALIDATION_FAILURE,
                BuckarooStatusCode::TECHNICAL_ERROR,
                BuckarooStatusCode::CANCELLED_BY_USER,
                BuckarooStatusCode::CANCELLED_BY_MERCHANT,
                BuckarooStatusCode::REJECTED
            ]);
        }

        return false;
    }

    /**
     * Check if we should skip processing a successful partial payment
     *
     * Returns true if:
     * - Order is already canceled, OR
     * - The related main transaction has failed
     *
     * This prevents partial payment success pushes from incorrectly setting
     * a canceled order back to Processing status.
     *
     * @return bool
     */
    private function shouldSkipSuccessfulPartialPayment(): bool
    {
        if ((int)$this->pushRequest->getStatusCode() !== BuckarooStatusCode::SUCCESS) {
            return false;
        }

        if ($this->order->getState() === Order::STATE_CANCELED) {
            return true;
        }

        return $this->isRelatedTransactionFailed();
    }
}
