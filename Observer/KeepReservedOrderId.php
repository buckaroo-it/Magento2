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

/**
 * Keeps a reserved order number with part-payments on the cart it was reserved for
 *
 * Part-payments (giftcards, vouchers) are stored under the reserved order number of the cart. A cart
 * therefore keeps the number it had when it is saved with a number that already has part-payments.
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
     * @var BuckarooLoggerInterface
     */
    private BuckarooLoggerInterface $logger;

    /**
     * @param PaymentGroupTransaction $groupTransaction
     * @param QuoteResource           $quoteResource
     * @param BuckarooLoggerInterface $logger
     */
    public function __construct(
        PaymentGroupTransaction $groupTransaction,
        QuoteResource $quoteResource,
        BuckarooLoggerInterface $logger
    ) {
        $this->groupTransaction = $groupTransaction;
        $this->quoteResource = $quoteResource;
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

        $storedOrderId = $this->getStoredReservedOrderId($quote);
        if ($storedOrderId === $reservedOrderId
            || count($this->groupTransaction->getAllGroupTransactionItems($reservedOrderId)) === 0
        ) {
            return;
        }

        $this->logger->addWarning(sprintf(
            '[QUOTE] | [Observer] | [%s:%s] - Reserved order number kept | quote: %s | requested: %s | kept: %s',
            __METHOD__,
            __LINE__,
            (string)$quote->getId(),
            $reservedOrderId,
            $storedOrderId
        ));

        $quote->setReservedOrderId($storedOrderId !== '' ? $storedOrderId : null);
    }

    /**
     * The reserved order number the cart has in the database
     *
     * @param Quote $quote
     *
     * @return string
     */
    private function getStoredReservedOrderId(Quote $quote): string
    {
        $original = $quote->getOrigData();
        if (is_array($original) && array_key_exists('reserved_order_id', $original)) {
            return (string)$original['reserved_order_id'];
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
