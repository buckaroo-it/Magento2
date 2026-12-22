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

namespace Buckaroo\Magento2\Helper;

use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Logging\LogSanitizer;
use Buckaroo\Magento2\Model\GroupTransactionFactory;
use Buckaroo\Magento2\Model\ResourceModel\GroupTransaction as GroupTransactionResource;
use Buckaroo\Magento2\Model\GroupTransaction;
use Buckaroo\Magento2\Model\ResourceModel\GroupTransaction\CollectionFactory as GroupTransactionCollectionFactory;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Stdlib\DateTime\DateTime;

class PaymentGroupTransaction extends AbstractHelper
{
    /**
     * @var DateTime
     */
    protected $dateTime;

    /**
     * @var GroupTransactionFactory
     */
    protected $groupTransactionFactory;

    /**
     * @var GroupTransactionCollectionFactory
     */
    protected $grTrCollectionFactory;

    /**
     * @var GroupTransactionResource
     */
    protected $resourceModel;

    /**
     * @var BuckarooLoggerInterface
     */
    private $logger;

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * Constructor
     *
     * @param Context                           $context
     * @param GroupTransactionFactory           $groupTransactionFactory
     * @param DateTime                          $dateTime
     * @param BuckarooLoggerInterface           $logger
     * @param GroupTransactionCollectionFactory $grTrCollectionFactory
     * @param GroupTransactionResource          $resourceModel
     * @param ResourceConnection|null           $resourceConnection
     */
    public function __construct(
        Context $context,
        GroupTransactionFactory $groupTransactionFactory,
        DateTime $dateTime,
        BuckarooLoggerInterface $logger,
        GroupTransactionCollectionFactory $grTrCollectionFactory,
        GroupTransactionResource $resourceModel,
        ResourceConnection $resourceConnection
    ) {
        parent::__construct($context);

        $this->groupTransactionFactory = $groupTransactionFactory;
        $this->dateTime = $dateTime;
        $this->logger = $logger;
        $this->grTrCollectionFactory = $grTrCollectionFactory;
        $this->resourceModel = $resourceModel;
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Get additional information when there's a partial payment.
     *
     * @param int $incrementId
     *
     * @return mixed
     */
    public function getAdditionalData($incrementId)
    {
        $connection = $this->resourceConnection->getConnection();

        $tableName = $this->resourceConnection->getTableName('sales_order_payment');

        $select = $connection->select()
            ->from($tableName)
            ->where('parent_id = ?', $incrementId)
            ->order('entity_id DESC')
            ->limit(1);

        $result = $connection->fetchRow($select);

        if (empty($result)) {
            return [];
        }

        return json_decode($result["additional_information"], true);
    }

    /**
     * Saves a group transaction in the database.
     *
     * Checks for existing transaction to prevent duplicates from multiple push notifications.
     *
     * @param array    $response
     * @param int|null $quoteId The cart that made the payment
     *
     * @return mixed
     * @throws \Exception
     */
    public function saveGroupTransaction($response, ?int $quoteId = null)
    {
        $this->logger->addDebug(sprintf(
            '[GROUP_TRANSACTION] | [Helper] | [%s:%s] - Save group transaction in database | response: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export($response)
        ));

        // Check if this transaction already exists to prevent duplicates
        if (isset($response['Key'])) {
            $existingTransaction = $this->getGroupTransactionByTrxId($response['Key']);
            if ($existingTransaction && $existingTransaction->getEntityId()) {
                $this->logger->addDebug(sprintf(
                    '[GROUP_TRANSACTION] | [Helper] | [%s:%s] - Transaction already exists, skipping save | Key: %s',
                    __METHOD__,
                    __LINE__,
                    $response['Key']
                ));
                return $existingTransaction;
            }
        }

        $groupTransaction = $this->groupTransactionFactory->create();
        $data['order_id'] = $response['Invoice'];
        $data['transaction_id'] = $response['Key'];
        $data['relatedtransaction'] = $response['RequiredAction']['PayRemainderDetails']['GroupTransaction'] ??
            $response['RelatedTransactions'][0]['RelatedTransactionKey'] ?? null;
        $data['servicecode'] = $response['ServiceCode'];
        $data['currency'] = $response['Currency'];
        $data['amount'] = number_format((float)$response['AmountDebit'], 2, '.', '');
        $data['type'] = $response['RelatedTransactions'][0]['RelationType'] ?? null;
        $data['status'] = $response['Status']['Code']['Code'];
        $data['created_at'] = $this->dateTime->gmtDate();
        $data['quote_id'] = $quoteId;
        $groupTransaction->setData($data);

        $this->logger->addDebug(sprintf(
            '[GROUP_TRANSACTION] | [Helper] | [%s:%s] - Saving NEW group transaction | Key: %s | Service: %s',
            __METHOD__,
            __LINE__,
            $response['Key'],
            $response['ServiceCode']
        ));

        $this->resourceModel->save($groupTransaction);

        return $groupTransaction;
    }

    /**
     * Create and save a group transaction using typed parameters (preferred method)
     *
     * This is the Magento-way of creating models with proper type safety.
     * Use this method instead of saveGroupTransaction() for new code.
     *
     * @param string $orderId Order increment ID
     * @param string $transactionId Transaction key from Buckaroo
     * @param string $servicecode Payment service code (e.g., 'ideal', 'vvvgiftcard')
     * @param string $currency Currency code (e.g., 'EUR')
     * @param float $amount Transaction amount
     * @param int $statusCode Buckaroo status code
     * @param string|null $relatedTransaction Related transaction key for group transactions
     * @param string $relationType Relation type (e.g., 'partialpayment')
     * @param int|null $quoteId The cart that made the payment
     *
     * @return GroupTransaction
     * @throws \Exception
     */
    public function createGroupTransaction(
        string $orderId,
        string $transactionId,
        string $servicecode,
        string $currency,
        float $amount,
        int $statusCode,
        ?string $relatedTransaction = null,
        string $relationType = 'partialpayment',
        ?int $quoteId = null
    ): GroupTransaction {
        // Check for duplicates
        $existingTransaction = $this->getGroupTransactionByTrxId($transactionId);
        if ($existingTransaction && $existingTransaction->getEntityId()) {
            $this->logger->addDebug(sprintf(
                '[GROUP_TRANSACTION] | [Helper] | [%s:%s] - Transaction already exists | Key: %s',
                __METHOD__,
                __LINE__,
                $transactionId
            ));
            return $existingTransaction;
        }

        /** @var GroupTransaction $groupTransaction */
        $groupTransaction = $this->groupTransactionFactory->create();
        $groupTransaction->setData([
            'order_id' => $orderId,
            'transaction_id' => $transactionId,
            'relatedtransaction' => $relatedTransaction,
            'servicecode' => $servicecode,
            'currency' => $currency,
            'amount' => number_format($amount, 2, '.', ''),
            'type' => $relationType,
            'status' => $statusCode,
            'created_at' => $this->dateTime->gmtDate(),
            'quote_id' => $quoteId
        ]);

        $this->logger->addDebug(sprintf(
            '[GROUP_TRANSACTION] | [Helper] | [%s:%s] - Creating group transaction | Key: %s | Service: %s',
            __METHOD__,
            __LINE__,
            $transactionId,
            $servicecode
        ));

        $this->resourceModel->save($groupTransaction);

        return $groupTransaction;
    }

    /**
     * Updates a group transaction in the database.
     *
     * @param array $item
     *
     * @throws \Exception
     *
     * @return mixed
     */
    public function updateGroupTransaction($item)
    {
        $groupTransaction = $this->groupTransactionFactory->create();
        $this->resourceModel->load($groupTransaction, $item['entity_id']);
        $groupTransaction->setData($item);
        $this->resourceModel->save($groupTransaction);

        return $groupTransaction;
    }

    /**
     * Check if is group transaction the order
     *
     * @param string|int|null $orderId
     * @param int|null        $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return bool
     */
    public function isGroupTransaction($orderId, ?int $quoteId = null)
    {
        $groupTransactions = $this->getGroupTransactionItems($orderId, $quoteId);
        return is_array($groupTransactions) && count($groupTransactions) > 0;
    }

    /**
     * Check if is group transaction the order
     *
     * @param string|int $orderId
     *
     * @return bool
     */
    public function isAnyGroupTransaction($orderId)
    {
        $groupTransactions = $this->getAnyGroupTransactionItems($orderId);
        return is_array($groupTransactions) && count($groupTransactions) > 0;
    }

    /**
     * Retrieves the group transaction items for a given order ID.
     *
     * @param string|int|null $orderId
     * @param int|null        $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return array
     */
    public function getGroupTransactionItems($orderId, ?int $quoteId = null)
    {
        $collection = $this->groupTransactionFactory->create()
            ->getCollection()
            ->addFieldToFilter(
                'order_id',
                ['eq' => $orderId]
            )
            ->addFieldToFilter(
                'status',
                ['eq' => '190']
            );
        $this->filterByCart($collection, $quoteId);
        $items = array_values($collection->getItems());

        return array_filter($items, function ($item) {
            return (float)$item['amount'] - (float)$item['refunded_amount'] > 0;
        });
    }

    /**
     * Retrieves the group transaction items for a given order ID.
     *
     * @param string|int $orderId
     *
     * @return array
     */
    public function getAnyGroupTransactionItems($orderId)
    {
        return array_filter($this->getAllGroupTransactionItems($orderId), function ($item) {
            return (float)$item['amount'] - (float)$item['refunded_amount'] > 0;
        });
    }

    /**
     * Every group transaction of an order, failed and fully refunded ones included
     *
     * @param string|int $orderId
     *
     * @return GroupTransaction[]
     */
    public function getAllGroupTransactionItems($orderId): array
    {
        $collection = $this->groupTransactionFactory->create()
            ->getCollection()
            ->addFieldToFilter(
                'order_id',
                ['eq' => $orderId]
            );

        return array_values($collection->getItems());
    }

    /**
     * Get already paid amount from db
     *
     * @param string|int|null $orderId
     * @param int|null        $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return float
     */
    public function getAlreadyPaid($orderId, ?int $quoteId = null)
    {
        if ($orderId === null) {
            return 0;
        }
        return $this->getGroupTransactionAmount($orderId, $quoteId);
    }

    /**
     * Calculates the total amount of group transactions for a given order ID.
     *
     * @param string|int|null $orderId
     * @param int|null        $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return float|int
     */
    public function getGroupTransactionAmount($orderId, ?int $quoteId = null)
    {
        $total = 0;
        foreach ($this->getGroupTransactionItems($orderId, $quoteId) as $value) {
            if ($value['status'] == '190') {
                $total += (float)$value['amount'] - (float)$value['refunded_amount'];
            }
        }
        return $total;
    }

    /**
     * Get last transaction from group transaction filter by order
     *
     * @param string|int|null $orderId
     * @param int|null        $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return string|null
     */
    public function getGroupTransactionOriginalTransactionKey($orderId, ?int $quoteId = null): ?string
    {
        if ($orderId === null) {
            return null;
        }
        $collection = $this->grTrCollectionFactory->create();
        $this->filterByCart($collection, $quoteId);
        $groupTransaction = $collection
            ->addFieldToFilter(
                'order_id',
                ['eq' => $orderId]
            )
            ->addFieldToFilter(
                'status',
                ['eq' => '190']
            )->setOrder('entity_id', 'DESC')
            ->getFirstItem();
        if (!$groupTransaction->isEmpty()) {
            return $groupTransaction->getData('relatedtransaction');
        }

        return null;
    }

    /**
     * Retrieves the group transaction items that have not been refunded for a given order ID.
     *
     * @param string|int      $orderId
     * @param int|null        $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return array
     */
    public function getGroupTransactionItemsNotRefunded($orderId, ?int $quoteId = null)
    {
        $collection = $this->groupTransactionFactory->create()
            ->getCollection()
            ->addFieldToFilter('order_id', $orderId)
            ->addFieldToFilter('status', '190')
            ->addFieldToFilter('refunded_amount', ['null' => true]);
        $this->filterByCart($collection, $quoteId);
        return array_values($collection->getItems());
    }

    /**
     * Retrieves the group transaction item for a given entity ID.
     *
     * @param int|string $entityId
     *
     * @return mixed
     */
    public function getGroupTransactionById($entityId)
    {
        $collection = $this->groupTransactionFactory->create()
            ->getCollection()
            ->addFieldToFilter('entity_id', ['eq' => $entityId]);
        return $collection->getItems();
    }

    /**
     * Retrieves the group transaction item for a given transaction ID.
     *
     * @param int|string $trxId
     *
     * @return GroupTransaction
     */
    public function getGroupTransactionByTrxId($trxId)
    {
        $collection = $this->groupTransactionFactory->create()
            ->getCollection()
            ->addFieldToFilter('transaction_id', $trxId);

        return $collection->getFirstItem();
    }

    /**
     * Get successful group transactions for orderId with giftcard label
     *
     * @param string|null $orderId
     * @param int|null    $quoteId Only the part-payments this cart made; null for those of every cart
     *
     * @return GroupTransaction[]
     */
    public function getActiveItemsWithName($orderId, ?int $quoteId = null)
    {
        if ($orderId === null) {
            return [];
        }

        $collection = $this->grTrCollectionFactory->create();
        $this->filterByCart($collection, $quoteId);
        $collection
            ->addFieldToFilter(
                'order_id',
                ['eq' => $orderId]
            )
            ->addFieldToFilter(
                'status',
                ['eq' => '190']
            )
            ->getSelect()
            ->joinLeft(
                ['buckaroo_magento2_giftcard'],
                'main_table.servicecode = buckaroo_magento2_giftcard.servicecode',
                ['buckaroo_magento2_giftcard.label']
            );
        return $collection->getItems();
    }

    /**
     * Get successful group transaction dor transaction id with giftcard label
     *
     * @param string $transactionId
     *
     * @return GroupTransaction
     */
    public function getByTransactionIdWithName(string $transactionId)
    {
        $collection = $this->grTrCollectionFactory->create();
        $collection
            ->addFieldToFilter(
                'transaction_id',
                ['eq' => $transactionId]
            )
            ->getSelect()
            ->joinLeft(
                ['buckaroo_magento2_giftcard'],
                'main_table.servicecode = buckaroo_magento2_giftcard.servicecode',
                ['buckaroo_magento2_giftcard.label']
            );
        return $collection->getFirstItem();
    }

    /**
     * Whether another cart has part-payments under the reserved order number
     *
     * @param string $orderId
     * @param int    $quoteId
     *
     * @return bool
     */
    public function hasPartPaymentsOfAnotherCart(string $orderId, int $quoteId): bool
    {
        foreach ($this->getGroupTransactionItems($orderId) as $item) {
            if ((int)$item['quote_id'] !== $quoteId) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cart that made the part-payments under a reserved order number
     *
     * The part-payments of the given transaction (its own key or that of the group) decide; otherwise the
     * successful ones, otherwise any.
     *
     * @param string      $orderId
     * @param string|null $transactionId
     *
     * @return int|null
     */
    public function getCartOfPartPayments(string $orderId, ?string $transactionId = null): ?int
    {
        $carts = [];
        foreach ($this->getAllGroupTransactionItems($orderId) as $item) {
            $quoteId = (int)$item['quote_id'];
            if ($quoteId === 0) {
                continue;
            }

            if ((string)$transactionId !== ''
                && in_array($transactionId, [$item['transaction_id'], $item['relatedtransaction']], true)
            ) {
                return $quoteId;
            }

            $carts[(string)$item['status'] === '190' ? 'successful' : 'other'][] = $quoteId;
        }

        return $carts['successful'][0] ?? $carts['other'][0] ?? null;
    }

    /**
     * The successful part-payments of an order, not refunded in full
     *
     * Part-payments stored without a cart, before the cart was stored, belong to the order with their number.
     *
     * @param string   $incrementId
     * @param int|null $quoteId The cart the order was placed from; null when the order has none
     *
     * @return GroupTransaction[]
     */
    public function getItemsOfOrder(string $incrementId, ?int $quoteId): array
    {
        return self::ofCart($this->getGroupTransactionItems($incrementId), $quoteId);
    }

    /**
     * The part-payments of the cart an order was placed from, and those stored without a cart
     *
     * @param GroupTransaction[] $items
     * @param int|null           $quoteId null or 0 when the order has no cart: all part-payments
     *
     * @return GroupTransaction[]
     */
    public static function ofCart(array $items, ?int $quoteId): array
    {
        return array_values(array_filter(
            $items,
            static fn($item): bool => !$quoteId || in_array((int)($item['quote_id'] ?? 0), [0, $quoteId], true)
        ));
    }

    /**
     * Hand the part-payments of earlier carts to the cart that continues the order
     *
     * @param string $orderId
     * @param int[]  $fromQuoteIds
     * @param int    $quoteId
     *
     * @return void
     */
    public function moveToCart(string $orderId, array $fromQuoteIds, int $quoteId): void
    {
        if ($fromQuoteIds !== []) {
            $this->resourceModel->updateQuoteId($orderId, $fromQuoteIds, $quoteId);
        }
    }

    /**
     * Limit a collection to the part-payments of one cart
     *
     * @param AbstractDb $collection
     * @param int|null   $quoteId
     *
     * @return void
     */
    private function filterByCart(AbstractDb $collection, ?int $quoteId): void
    {
        if ($quoteId !== null) {
            $collection->addFieldToFilter('quote_id', ['eq' => $quoteId]);
        }
    }

    /**
     * Set status to all transactions in a group
     *
     * @param string $groupTransactionId
     * @param string $status
     */
    public function setGroupTransactionsStatus(string $groupTransactionId, string $status)
    {
        $this->resourceModel->updateStatusByRelatedTransaction($groupTransactionId, $status);
    }
}
