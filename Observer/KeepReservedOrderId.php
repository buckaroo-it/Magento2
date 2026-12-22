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

namespace Buckaroo\Magento2\Observer;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * Keeps a reserved order number with part-payments on the cart it was reserved for
 *
 * Part-payments (giftcards, vouchers) are stored under the reserved order number of the cart, so the
 * number of a cart is not taken from a request: a cart that is saved as it came in with the request keeps
 * the number it has in the database. A cart that this code loaded keeps its number when it is saved with
 * one that already has part-payments, and gets a new one when it had none.
 *
 * Registered for web API requests, where a cart can be saved with values from the request.
 */
class KeepReservedOrderId implements ObserverInterface
{
    /**
     * @var PaymentGroupTransaction
     */
    private PaymentGroupTransaction $groupTransaction;

    /**
     * @var QuoteResource
     */
    private QuoteResource $quoteResource;

    /**
     * @var OrderResource
     */
    private OrderResource $orderResource;

    /**
     * @var BuckarooLoggerInterface
     */
    private BuckarooLoggerInterface $logger;

    /**
     * How often a new number is taken before the cart is left without one
     */
    private const NEW_NUMBER_ATTEMPTS = 5;

    /**
     * @param PaymentGroupTransaction $groupTransaction
     * @param QuoteResource           $quoteResource
     * @param OrderResource           $orderResource
     * @param BuckarooLoggerInterface $logger
     */
    public function __construct(
        PaymentGroupTransaction $groupTransaction,
        QuoteResource $quoteResource,
        OrderResource $orderResource,
        BuckarooLoggerInterface $logger
    ) {
        $this->groupTransaction = $groupTransaction;
        $this->quoteResource = $quoteResource;
        $this->orderResource = $orderResource;
        $this->logger = $logger;
    }

    /**
     * Restore the reserved order number of a cart that is saved with one that has part-payments
     *
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $quote = $observer->getEvent()->getData('quote');
        if (!$quote instanceof Quote) {
            return;
        }

        $reservedOrderId = (string)$quote->getReservedOrderId();
        if ($reservedOrderId === '') {
            return;
        }

        $storedOrderId = $this->getStoredReservedOrderId($quote, $reservedOrderId);
        if ($storedOrderId === $reservedOrderId) {
            return;
        }

        if ($this->isSavedAsReceived($quote)) {
            $keptOrderId = $storedOrderId !== '' ? $storedOrderId : null;
        } elseif (!$this->hasPartPayments($reservedOrderId) || $this->isNumberOfOwnOrder($quote, $reservedOrderId)) {
            return;
        } else {
            $keptOrderId = $storedOrderId !== '' ? $storedOrderId : $this->getNewReservedOrderId($quote);
        }

        $this->logger->addWarning(sprintf(
            '[QUOTE] | [Observer] | [%s:%s] - Reserved order number kept | quote: %s | requested: %s | kept: %s',
            __METHOD__,
            __LINE__,
            (string)$quote->getId(),
            $reservedOrderId,
            (string)$keptOrderId
        ));

        $quote->setReservedOrderId($keptOrderId);
    }

    /**
     * Whether an existing cart is saved without having been loaded, with the values of the request
     *
     * @param Quote $quote
     *
     * @return bool
     */
    private function isSavedAsReceived(Quote $quote): bool
    {
        return (bool)$quote->getId() && !is_array($quote->getOrigData());
    }

    /**
     * Whether part-payments are stored under the reserved order number
     *
     * @param string $reservedOrderId
     *
     * @return bool
     */
    private function hasPartPayments(string $reservedOrderId): bool
    {
        return count($this->groupTransaction->getAllGroupTransactionItems($reservedOrderId)) > 0;
    }

    /**
     * Whether the order placed from this cart has the reserved order number
     *
     * @param Quote  $quote
     * @param string $reservedOrderId
     *
     * @return bool
     */
    private function isNumberOfOwnOrder(Quote $quote, string $reservedOrderId): bool
    {
        if (!$quote->getId()) {
            return false;
        }

        $connection = $this->orderResource->getConnection();
        $select = $connection->select()
            ->from($this->orderResource->getMainTable(), ['entity_id'])
            ->where('increment_id = ?', $reservedOrderId)
            ->where('quote_id = ?', (int)$quote->getId())
            ->limit(1);

        return (bool)$connection->fetchOne($select);
    }

    /**
     * A new reserved order number without part-payments, so the cart is not left without a number
     *
     * @param Quote $quote
     *
     * @return string|null
     */
    private function getNewReservedOrderId(Quote $quote): ?string
    {
        for ($attempt = 0; $attempt < self::NEW_NUMBER_ATTEMPTS; $attempt++) {
            $newOrderId = (string)$this->quoteResource->getReservedOrderId($quote);
            if ($newOrderId !== '' && !$this->hasPartPayments($newOrderId)) {
                return $newOrderId;
            }
        }

        return null;
    }

    /**
     * The reserved order number the cart has in the database
     *
     * The number the cart was loaded with is only trusted when it is the same: it is not refreshed
     * when the cart is saved, so after an earlier save in this request the database is read.
     *
     * @param Quote  $quote
     * @param string $reservedOrderId
     *
     * @return string
     */
    private function getStoredReservedOrderId(Quote $quote, string $reservedOrderId): string
    {
        $original = $quote->getOrigData();
        if (is_array($original) && (string)($original['reserved_order_id'] ?? '') === $reservedOrderId) {
            return $reservedOrderId;
        }

        if (!$quote->getId()) {
            return '';
        }

        $connection = $this->quoteResource->getConnection();
        $select = $connection->select()
            ->from($this->quoteResource->getMainTable(), ['reserved_order_id'])
            ->where('entity_id = ?', (int)$quote->getId());

        return (string)$connection->fetchOne($select);
    }
}
