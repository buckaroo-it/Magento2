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

namespace Buckaroo\Magento2\Service;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Magento\Sales\Model\Order;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Shared instance: all memoized state is keyed by order increment id so that
 * requests touching multiple orders (PayLink batches, mass refunds, API flows)
 * never leak one order's remainder or service action into another.
 */
class PayReminderService implements ResetAfterRequestInterface
{
    /**
     * @var float[] keyed by order increment id
     */
    private $payRemainder = [];

    /**
     * @var string[] keyed by order increment id
     */
    private $serviceAction = [];

    /**
     * @var float[] keyed by order increment id
     */
    private $alreadyPaid = [];

    /**
     * @var PaymentGroupTransaction
     */
    private $paymentGroupTransaction;

    /**
     * Constructor
     *
     * @param PaymentGroupTransaction $paymentGroupTransaction
     */
    public function __construct(
        PaymentGroupTransaction $paymentGroupTransaction
    ) {
        $this->paymentGroupTransaction = $paymentGroupTransaction;
    }

    /**
     * Check if is a pay remainder order
     *
     * @param Order $order
     *
     * @return bool
     */
    public function isPayRemainder(Order $order): bool
    {
        return $this->getAlreadyPaid($order->getIncrementId(), (int)$order->getQuoteId()) > 0;
    }

    /**
     * Get the amount already paid by partial payment method (giftcard, voucher)
     *
     * @param string|null $incrementId
     * @param int|null    $quoteId The cart the order was placed from; null counts the payments of every cart
     *
     * @return float
     */
    public function getAlreadyPaid(?string $incrementId = null, ?int $quoteId = null): float
    {
        $key = (string)$incrementId;

        if (!isset($this->alreadyPaid[$key])) {
            $alreadyPaid = 0.0;
            foreach ($this->paymentGroupTransaction->getItemsOfOrder($key, $quoteId) as $item) {
                $alreadyPaid += (float)$item['amount'] - (float)$item['refunded_amount'];
            }
            $this->setAlreadyPaid($alreadyPaid, $incrementId);
        }

        return $this->alreadyPaid[$key];
    }

    /**
     * Set the amount already paid for the given order
     *
     * @param float $alreadyPaid
     * @param string|null $incrementId
     *
     * @return $this
     */
    public function setAlreadyPaid(float $alreadyPaid, ?string $incrementId = null): PayReminderService
    {
        $this->alreadyPaid[(string)$incrementId] = $alreadyPaid;
        return $this;
    }

    /**
     * If we have already paid some value we do a pay reminder request
     *
     * @param Order $order
     *
     * @return float
     */
    public function getPayRemainder(Order $order): float
    {
        $incrementId = (string)$order->getIncrementId();

        if (!isset($this->payRemainder[$incrementId])) {
            $alreadyPaid = $this->getAlreadyPaid($incrementId, (int)$order->getQuoteId());

            $remainder = $alreadyPaid > 0
                ? $this->getPayRemainderAmount((float)$order->getGrandTotal(), $alreadyPaid)
                : 0.0;

            $this->setPayRemainder($remainder, $incrementId);
        }

        return $this->payRemainder[$incrementId];
    }

    /**
     * Set the amount that should be paid for the given order
     *
     * @param mixed $payRemainder
     * @param string|null $incrementId
     *
     * @return $this
     */
    public function setPayRemainder($payRemainder, ?string $incrementId = null): PayReminderService
    {
        $this->payRemainder[(string)$incrementId] = (float)$payRemainder;

        return $this;
    }

    /**
     * Get pay remainder amount
     *
     * @param float $total
     * @param float $alreadyPaid
     *
     * @return float
     */
    private function getPayRemainderAmount(float $total, float $alreadyPaid): float
    {
        return $total - $alreadyPaid;
    }

    /**
     * Get original transaction key by order
     *
     * @param Order $order
     *
     * @return string|null
     */
    public function getOriginalTransactionKey(Order $order): ?string
    {
        $items = $this->paymentGroupTransaction->getItemsOfOrder(
            (string)$order->getIncrementId(),
            (int)$order->getQuoteId()
        );
        // The remainder is added to the payment group of the latest part-payment
        $latest = end($items);

        return $latest ? $latest['relatedtransaction'] : null;
    }

    /**
     * Get payRemainder service action if already paid is positive
     *
     * @param string $incrementId
     * @param string $serviceAction
     * @param string $newServiceAction
     * @param int|null $quoteId The cart the order was placed from; null counts the payments of every cart
     *
     * @return string
     */
    public function getServiceAction(
        string $incrementId,
        string $serviceAction = 'pay',
        string $newServiceAction = 'payRemainder',
        ?int $quoteId = null
    ): string {
        if (!isset($this->serviceAction[$incrementId])) {
            $alreadyPaid = $this->getAlreadyPaid($incrementId, $quoteId);

            if ($alreadyPaid > 0) {
                $serviceAction = $newServiceAction;
            }

            $this->setServiceAction($serviceAction, $incrementId);
        }

        return $this->serviceAction[$incrementId];
    }

    /**
     * Set service action for the given order
     *
     * @param string $serviceAction
     * @param string|null $incrementId
     */
    public function setServiceAction(string $serviceAction, ?string $incrementId = null): void
    {
        $this->serviceAction[(string)$incrementId] = $serviceAction;
    }

    /**
     * Forget the amounts of the previous request (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->payRemainder = [];
        $this->serviceAction = [];
        $this->alreadyPaid = [];
    }
}
