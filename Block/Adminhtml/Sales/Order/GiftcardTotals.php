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

namespace Buckaroo\Magento2\Block\Adminhtml\Sales\Order;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection as GiftcardCollection;
use Magento\Framework\DataObject;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Buckaroo\Magento2\Model\PartialPayment\PartialPaymentMethods;

class GiftcardTotals extends Template
{
    /**
     * @var PaymentGroupTransaction
     */
    protected $groupTransaction;

    /**
     * @var GiftcardCollection
     */
    protected $giftcardCollection;

    /**
     * @var PartialPaymentMethods|null
     */
    private $partialPaymentMethods;

    /**
     * @param Context $context
     * @param PaymentGroupTransaction $groupTransaction
     * @param GiftcardCollection $giftcardCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        PaymentGroupTransaction $groupTransaction,
        GiftcardCollection $giftcardCollection,
        array $data = []
    ) {
        $this->groupTransaction = $groupTransaction;
        $this->giftcardCollection = $giftcardCollection;
        parent::__construct($context, $data);
    }

    /**
     * Initialize giftcard totals for order view
     *
     * @return $this
     */
    public function initTotals()
    {
        $parent = $this->getParentBlock();
        $order = $parent->getOrder();

        $totals = $this->getGiftcardTotals($order);
        foreach ($totals as $total) {
            $parent->addTotalBefore(new DataObject($total), 'grand_total');
        }

        return $this;
    }

    /**
     * Get giftcard totals for order
     *
     * IMPORTANT: This block ONLY handles single full giftcard payments without group transactions.
     * Orders with group transactions are already handled by PaymentFee->getTotals() via Totals block.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array
     */
    protected function getGiftcardTotals($order)
    {
        $totals = [];

        // Check if group transactions exist - if they do, the PaymentFee helper already displays them
        // This prevents duplicate display
        $items = $this->groupTransaction->getItemsOfOrder(
            (string)$order->getIncrementId(),
            (int)$order->getQuoteId()
        );
        if (!empty($items)) {
            // Group transactions exist - already being displayed by the standard Totals block
            return $totals;
        }

        // Only handle single giftcard payments without group transactions
        if ($this->isSingleGiftcardPayment($order)) {
            $giftcardInfo = $this->getSingleGiftcardInfo($order);
            if ($giftcardInfo) {
                $totals[] = $giftcardInfo;
            }
        }

        return $totals;
    }

    /**
     * Check if this is a single giftcard payment (not a group transaction)
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    private function isSingleGiftcardPayment($order): bool
    {
        $payment = $order->getPayment();
        $method = $payment->getMethod();

        // Check if payment method is giftcards
        if ($method !== 'buckaroo_magento2_giftcards') {
            return false;
        }

        // Check if transaction method in raw details is a giftcard
        $rawDetailsInfo = $payment->getAdditionalInformation('raw_details_info');
        if (!is_array($rawDetailsInfo) || empty($rawDetailsInfo)) {
            return false;
        }

        $firstTransaction = reset($rawDetailsInfo);
        $transactionMethod = $firstTransaction['brq_transaction_method'] ?? null;

        return $transactionMethod !== null && $transactionMethod !== '';
    }

    /**
     * Get single giftcard information from raw transaction details
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array|null
     */
    private function getSingleGiftcardInfo($order): ?array
    {
        $payment = $order->getPayment();
        $rawDetailsInfo = $payment->getAdditionalInformation('raw_details_info');

        if (!is_array($rawDetailsInfo) || empty($rawDetailsInfo)) {
            return null;
        }

        $firstTransaction = reset($rawDetailsInfo);
        $servicecode = $firstTransaction['brq_transaction_method'] ?? null;
        $amount = $firstTransaction['brq_amount'] ?? null;

        if (!$servicecode || !$amount) {
            return null;
        }

        $label = $this->getPartialPaymentMethods()->getLabel($servicecode);
        if ($label === null) {
            // It's NOT a giftcard or voucher (e.g., ideal, paypal, etc.)
            // Don't display it as a giftcard total
            return null;
        }

        return [
            'code'  => 'buckaroo_giftcard_' . $servicecode,
            'label' => __('Paid with %1', $label),
            'value' => (float)$amount,
            'base_value' => $this->toBaseCurrencyAmount($order, (float)$amount),
        ];
    }

    /**
     * Express an amount in the order currency (the Buckaroo transaction currency) in the base currency
     *
     * @param \Magento\Sales\Model\Order $order
     * @param float                      $amount
     *
     * @return float
     */
    private function toBaseCurrencyAmount($order, float $amount): float
    {
        if ($order->getBaseCurrencyCode() === $order->getOrderCurrencyCode()) {
            return $amount;
        }

        $rate = (float)$order->getBaseToOrderRate();

        return $rate > 0 ? round($amount / $rate, 2) : $amount;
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
