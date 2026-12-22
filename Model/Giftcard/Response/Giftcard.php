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

namespace Buckaroo\Magento2\Model\Giftcard\Response;

use Buckaroo\Magento2\Model\Data\BuckarooResponseData;
use Buckaroo\Magento2\Service\Order\OrderCommentHistoryService;
use Buckaroo\Magento2\Model\Idin\VerificationGuard;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\GroupTransaction;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\AbstractExtensibleModel;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Buckaroo\Magento2\Model\Giftcard\Remove as GiftcardRemove;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Giftcard implements ResetAfterRequestInterface
{
    /**
     * @var TransactionResponse
     */
    protected $response;

    /**
     * @var PriceCurrencyInterface
     */
    protected $priceCurrency;

    /**
     * @var PaymentGroupTransaction
     */
    protected $groupTransaction;

    /**
     * @var QuoteManagement
     */
    protected $quoteManagement;

    /**
     * @var OrderManagementInterface
     */
    protected $orderManagement;

    /**
     * @var \Buckaroo\Magento2\Model\Giftcard\Remove
     */
    protected $giftcardRemoveService;

    /**
     * @var BuckarooLoggerInterface
     */
    protected $logger;

    /**
     * @var CartInterface
     */
    private $quote;

    /**
     * @var BuckarooResponseData
     */
    private $buckarooResponseData;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var OrderCommentHistoryService
     */
    private $orderCommentHistoryService;

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * Giftcard response constructor
     *
     * @param PriceCurrencyInterface $priceCurrency
     * @param PaymentGroupTransaction $groupTransaction
     * @param QuoteManagement $quoteManagement
     * @param OrderManagementInterface $orderManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param GiftcardRemove $giftcardRemoveService
     * @param BuckarooLoggerInterface $logger
     * @param BuckarooResponseData $buckarooResponseData
     * @param OrderCommentHistoryService $orderCommentHistoryService
     * @param CartRepositoryInterface $cartRepository
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        PriceCurrencyInterface $priceCurrency,
        PaymentGroupTransaction $groupTransaction,
        QuoteManagement $quoteManagement,
        OrderManagementInterface $orderManagement,
        OrderRepositoryInterface $orderRepository,
        GiftcardRemove $giftcardRemoveService,
        BuckarooLoggerInterface $logger,
        BuckarooResponseData $buckarooResponseData,
        OrderCommentHistoryService $orderCommentHistoryService,
        \Magento\Quote\Api\CartRepositoryInterface $cartRepository
    ) {
        $this->cartRepository = $cartRepository;
        $this->priceCurrency = $priceCurrency;
        $this->groupTransaction = $groupTransaction;
        $this->quoteManagement = $quoteManagement;
        $this->orderManagement = $orderManagement;
        $this->orderRepository = $orderRepository;
        $this->giftcardRemoveService = $giftcardRemoveService;
        $this->logger = $logger;
        $this->buckarooResponseData = $buckarooResponseData;
        $this->orderCommentHistoryService = $orderCommentHistoryService;
    }

    /**
     * Set raw response data
     *
     * @param TransactionResponse $response
     * @param CartInterface       $quote
     *
     * @throws LocalizedException
     */
    public function set(TransactionResponse $response, CartInterface $quote)
    {
        $this->logger->addDebug('[Giftcard] | [Response] | [' . __METHOD__ . ':' . __LINE__ . '] - Set Response');

        $this->quote = $quote;
        $this->response = $response;
        $this->buckarooResponseData->setResponse($response);

        $this->saveGroupTransaction();
        if (!$this->response->isSuccess() && $this->getExistingOrder() !== null) {
            $this->createOrderFromQuote();
        }
    }

    /**
     * Save group transaction data
     */
    protected function saveGroupTransaction()
    {
        $this->groupTransaction->saveGroupTransaction($this->response->data(), (int)$this->quote->getId());
    }

    /**
     * Create order from quote
     *
     * @throws LocalizedException
     *
     * @return AbstractExtensibleModel|OrderInterface|object|null
     */
    protected function createOrderFromQuote()
    {
        $this->logger->addDebug('
          [Giftcard] | [Response] | [' . __METHOD__ . ':' . __LINE__ . '] - Create Order From Quote');

        $this->ensureCustomerEmail();

        $order = $this->getExistingOrder() ?? null;

        if ($this->response->isSuccess()
            || ($order instanceof OrderInterface && $order->getStatus() == Order::STATE_CANCELED)) {
            $order = $order ?? $this->createOrder();
        }

        if ($order && $order->getEntityId()) {
            $this->quote->setOrigOrderId($order->getEntityId());
        }

        $orderId = $order ? $order->getEntityId() : null;
        $this->logger->addDebug(sprintf(
            '[Giftcard] | [Response] | [%s:%s] - Create Order From Quote | QuoteId: %s - OrderId: %s',
            __METHOD__,
            __LINE__,
            $this->quote->getId(),
            $orderId
        ));

        // Keep quote active only if order was created
        if ($order && $order->getEntityId()) {
            $this->quote->setIsActive(true);
            $this->cartRepository->save($this->quote);
        }

        return $order;
    }

    /**
     * Ensure customer email is set in the quote.
     */
    protected function ensureCustomerEmail(): void
    {
        if (!$this->quote->getCustomerEmail()) {
            $this->quote->setCustomerEmail($this->quote->getBillingAddress()->getEmail());
        }
    }

    /**
     * Retrieve the existing order if it exists.
     *
     * @return OrderInterface|null
     */
    protected function getExistingOrder(): ?OrderInterface
    {
        $orderId = $this->quote->getOrigOrderId();
        if (!$orderId) {
            return null;
        }

        try {
            return $this->orderRepository->get($orderId);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * Create order from quote
     *
     * @throws LocalizedException
     *
     * @return AbstractExtensibleModel|OrderInterface|object|null
     */
    protected function createOrder()
    {
        $this->quote->collectTotals();
        // Checked before the giftcard was charged (Giftcard request)
        $this->quote->setData(VerificationGuard::FLAG_ALREADY_CHECKED, true);
        return $this->quoteManagement->submit($this->quote);
    }

    /**
     * Get created group transaction with giftcard name
     *
     * @return GroupTransaction
     */
    public function getCreatedTransaction(): GroupTransaction
    {
        return $this->groupTransaction->getByTransactionIdWithName($this->response->getTransactionKey());
    }

    /**
     * Get transaction key
     *
     * @return string|null
     */
    public function getTransactionKey(): ?string
    {
        if (!isset($this->response->data()['RequiredAction']['PayRemainderDetails']['GroupTransaction'])) {
            return null;
        }
        return $this->response->data()['RequiredAction']['PayRemainderDetails']['GroupTransaction'];
    }

    /**
     * Get already paid amount
     *
     * @return float
     */
    public function getAlreadyPaid(): float
    {
        return $this->groupTransaction->getGroupTransactionAmount(
            $this->quote->getReservedOrderId(),
            (int)$this->quote->getId()
        );
    }

    /**
     * Is successful transaction
     *
     * @return bool
     */
    public function isSuccessful(): bool
    {
        return $this->response->isSuccess();
    }

    /**
     * Get reminder amount
     *
     * @return float
     */
    public function getRemainderAmount()
    {
        if (!isset($this->response->data()['RequiredAction']['PayRemainderDetails']['RemainderAmount']) ||
            !is_scalar($this->response->data()['RequiredAction']['PayRemainderDetails']['RemainderAmount'])
        ) {
            return 0;
        }
        return (float)$this->response->data()['RequiredAction']['PayRemainderDetails']['RemainderAmount'];
    }

    /**
     * Get debit amount
     *
     * @return float
     */
    public function getAmountDebit()
    {
        if (empty($this->response->getAmount()) ||
            !is_scalar($this->response->getAmount())
        ) {
            return 0;
        }
        return (float)$this->response->getAmount();
    }

    /**
     * Get currency
     *
     * @return string|null
     */
    public function getCurrency(): ?string
    {
        if (!isset($this->response->data()['RequiredAction']['PayRemainderDetails']['Currency'])) {
            return null;
        }
        return $this->response->data()['RequiredAction']['PayRemainderDetails']['Currency'];
    }

    /**
     * Cancel order for failed group transaction
     *
     * @throws LocalizedException
     */
    protected function cancelOrder()
    {
        $order = $this->createOrderFromQuote();
        if ($order instanceof OrderInterface &&
            $order->getEntityId() !== null
        ) {
            $this->orderManagement->cancel($order->getEntityId());
            $this->orderCommentHistoryService->add($order, (string)$this->getErrorMessage());
            $this->rollbackAllPartialPayments($order);
        }
    }

    /**
     * Get error message
     *
     * @return mixed|string|null
     */
    public function getErrorMessage()
    {
        if ($this->response->isSuccess()) {
            return null;
        }
        if (!empty($this->response->getSubCodeMessage())) {
            return $this->response->getSubCodeMessage();
        }

        if (isset($this->response->getFirstError()['ErrorMessage'])) {
            return $this->response->getFirstError()['ErrorMessage'];
        }
        if (isset($this->response->data()['Status']['Code']['Description'])) {
            return $this->response->data()['Status']['Code']['Description'];
        }
        return '';
    }

    /**
     * Roll back all partial group transaction payments made on the given order.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @return void
     */
    public function rollbackAllPartialPayments($order)
    {
        try {
            $transactions = $this->groupTransaction->getItemsOfOrder(
                (string)$order->getIncrementId(),
                (int)$order->getQuoteId()
            );
            foreach ($transactions as $transaction) {
                $this->giftcardRemoveService->remove(
                    $transaction->getTransactionId(),
                    $order->getIncrementId(),
                    $order->getPayment()
                );
            }
        } catch (\Throwable $th) {
            $this->logger->addDebug(sprintf(
                '[GIFTCARD] | [Model] | [%s:%s] - Rollback all Partial Payment | [ERROR]: %s',
                __METHOD__,
                __LINE__,
                $th->getMessage()
            ));
        }
    }

    /**
     * Forget the previous request's data (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->quote = null;
        $this->response = null;
    }
}
