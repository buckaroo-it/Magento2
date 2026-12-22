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

namespace Buckaroo\Magento2\Model\Total\Quote;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Service\BuckarooFee\Calculate;
use Magento\Framework\Phrase;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use Psr\Log\LoggerInterface;

class BuckarooFee extends AbstractTotal
{
    /**
     * @var PriceCurrencyInterface
     */
    public $priceCurrency;

    /**
     * @var PaymentGroupTransaction
     */
    public $groupTransaction;

    /**
     * @var Calculate
     */
    protected $calculate;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @param PriceCurrencyInterface                           $priceCurrency
     * @param PaymentGroupTransaction                          $groupTransaction
     * @param \Buckaroo\Magento2\Service\BuckarooFee\Calculate $calculate
     * @param LoggerInterface                                  $logger
     */
    public function __construct(
        PriceCurrencyInterface $priceCurrency,
        PaymentGroupTransaction $groupTransaction,
        Calculate $calculate,
        LoggerInterface $logger
    ) {
        $this->setCode('buckaroo_fee');

        $this->priceCurrency = $priceCurrency;
        $this->groupTransaction = $groupTransaction;
        $this->calculate = $calculate;
        $this->logger = $logger;
    }

    /**
     * Clear the request state and keep the collector code (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        parent::_resetState();
        $this->setCode('buckaroo_fee');
    }

    /**
     * Collect grand total address amount
     *
     * @param Quote                       $quote
     * @param ShippingAssignmentInterface $shippingAssignment
     * @param Total                       $total
     *
     * @return $this
     */
    public function collect(
        Quote $quote,
        ShippingAssignmentInterface $shippingAssignment,
        Total $total
    ) {
        parent::collect($quote, $shippingAssignment, $total);

        if (!$shippingAssignment->getItems()) {
            return $this;
        }

        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $total->setBuckarooFee(0);
        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $total->setBaseBuckarooFee(0);

        $orderId = $quote->getReservedOrderId();

        // Check if already paid amount is affecting the calculation
        if ($this->groupTransaction->getAlreadyPaid($orderId, (int)$quote->getId()) > 0) {
            return $this;
        }

        $result = $this->calculate->calculatePaymentFee($quote, $total);

        if ($result === null || $result->getAmount() < 0.01) {
            return $this;
        }
        // Convert with the quote store's currencies, not the ambient store's (admin order create)
        $amount = $this->priceCurrency->convert($result->getRoundedAmount(), $quote->getStore());

        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $quote->setBuckarooFee($amount);
        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $quote->setBaseBuckarooFee($result->getRoundedAmount());
        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $total->setBuckarooFee($amount);
        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $total->setBaseBuckarooFee($result->getRoundedAmount());

        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $total->setGrandTotal($total->getGrandTotal() + $amount);

        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $total->setBaseGrandTotal($total->getBaseGrandTotal() + $result->getRoundedAmount());

        return $this;
    }

    /**
     * Add buckaroo fee information to address
     *
     * @param Quote $quote
     * @param Total $total
     *
     * @return array
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function fetch(Quote $quote, Total $total)
    {
        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        return [
            'code' => $this->getCode(),
            'title' => $this->getLabel(),
            'buckaroo_fee' => $total->getBuckarooFee(),
            'base_buckaroo_fee' => $total->getBaseBuckarooFee(),
            'buckaroo_fee_incl_tax' => $total->getBuckarooFeeInclTax(),
            'base_buckaroo_fee_incl_tax' => $total->getBaseBuckarooFeeInclTax(),
            'buckaroo_fee_tax_amount' => $total->getBuckarooFeeTaxAmount(),
            'buckaroo_fee_base_tax_amount' => $total->getBuckarooFeeBaseTaxAmount(),
        ];
    }

    /**
     * Get Buckaroo label
     *
     * @return Phrase
     */
    public function getLabel()
    {
        return __('Payment Fee');
    }
}
