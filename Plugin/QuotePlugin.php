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

namespace Buckaroo\Magento2\Plugin;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Closure;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;

class QuotePlugin
{
    /**
     * How many new numbers are tried when a new number has part-payments of another cart
     */
    private const ATTEMPTS = 10;

    /**
     * @var PaymentGroupTransaction
     */
    protected $groupTransaction;

    /**
     * Constructor.
     *
     * @param PaymentGroupTransaction $groupTransaction
     */
    public function __construct(
        PaymentGroupTransaction $groupTransaction
    ) {
        $this->groupTransaction = $groupTransaction;
    }

    /**
     * Around plugin for reserveOrderId method.
     *
     * Part-payments (giftcards, vouchers) are stored under the reserved order number of the cart that
     * made them. That cart keeps its number; any other cart that has the number gets a new one.
     *
     * @param Quote   $subject
     * @param Closure $proceed
     *
     * @throws LocalizedException
     *
     * @return Quote
     */
    public function aroundReserveOrderId(Quote $subject, Closure $proceed)
    {
        $reservedOrderId = $subject->getReservedOrderId();

        // Preserve group transaction order IDs. Checked first: a cart never loses a number it paid under
        if ($this->groupTransaction->isGroupTransaction($reservedOrderId, (int)$subject->getId())) {
            return $subject;
        }

        // Preserve second chance order IDs (contain hyphen suffix like "000000230-1")
        // These are set when customer clicks second chance email link
        if ($reservedOrderId
            && strpos($reservedOrderId, '-') !== false
            && !$this->hasNumberOfAnotherCart($subject)
        ) {
            return $subject;
        }

        // Magento only checks a number the cart already has against the orders, so a new one is reserved again
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $previousOrderId = (string)$subject->getReservedOrderId();
            $proceed();

            if ($this->hasNumberOfAnotherCart($subject)) {
                $subject->setReservedOrderId(null);
            } elseif ((string)$subject->getReservedOrderId() === $previousOrderId) {
                return $subject;
            }
        }

        throw new LocalizedException(__('The order number could not be reserved. Please try again.'));
    }

    /**
     * Whether the reserved order number of the cart has part-payments that another cart made
     *
     * @param Quote $quote
     *
     * @return bool
     */
    private function hasNumberOfAnotherCart(Quote $quote): bool
    {
        $reservedOrderId = (string)$quote->getReservedOrderId();

        return $reservedOrderId !== ''
            && $this->groupTransaction->hasPartPaymentsOfAnotherCart($reservedOrderId, (int)$quote->getId());
    }
}
