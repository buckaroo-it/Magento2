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

namespace Buckaroo\Magento2\Block\Adminhtml\Sales;

use Buckaroo\Magento2\Helper\PaymentFee;
use Magento\Framework\DataObject;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

class Totals extends Template
{
    /**
     * Codes of the fee totals: excluding tax and including tax
     */
    private const FEE_CODES = ['buckaroo_fee', 'buckaroo_fee_incl'];

    /**
     * @var PaymentFee
     */
    protected $helper = null;

    /**
     * @var PriceCurrencyInterface
     */
    protected $currency;

    /**
     * @param Context                $context
     * @param PaymentFee             $helper
     * @param PriceCurrencyInterface $currency
     * @param array                  $data
     */
    public function __construct(
        Context $context,
        PaymentFee $helper,
        PriceCurrencyInterface $currency,
        array $data = []
    ) {
        $this->helper = $helper;
        $this->currency = $currency;
        parent::__construct($context, $data);
    }

    /**
     * Initialize buckaroo fee totals for order/invoice/creditmemo
     *
     * @return $this
     */
    public function initTotals()
    {
        $parent = $this->getParentBlock();
        $source = $parent->getSource();
        $totals = $this->getTotalsForCreditmemo($source);
        foreach ($totals as $total) {
            $this->getParentBlock()->addTotalBefore(new DataObject($total), 'grand_total');
        }
        return $this;
    }

    /**
     * Fee totals for the source; a credit memo being created offers the invoice/order fee to refund
     *
     * A saved credit memo shows only the fee it refunded, as a plain total the parent block formats.
     * A credit memo being created (new form, update qty) gets one invoice/order fee row rendered by the
     * buckaroo_fee block as a refund checkbox, checked when the collected credit memo refunds it. The
     * row is left out once earlier credit memos refunded the whole invoiced fee.
     *
     * @param mixed $source
     *
     * @return array
     */
    protected function getTotalsForCreditmemo($source)
    {
        if ($source instanceof Creditmemo && !$source->getId()) {
            $creditTotals = $this->helper->getTotals($source);
            $order = $source->getOrder();
            $invoice = $source->getInvoice();
            $salesModel = ($invoice != null ? $invoice : $order);
            $saleTotals = $this->getTotalsExceptCode($this->helper->getTotals($salesModel), 'buckaroo_already_paid');

            $feeTotal = $this->getRefundFeeTotal($saleTotals);
            $saleTotals = array_filter($saleTotals, function ($saleTotal) {
                return !in_array($saleTotal['code'], self::FEE_CODES, true);
            });

            $feeTotals = [];
            if ($feeTotal !== null && $this->isFeeLeftToRefund($source)) {
                $feeTotal['block_name'] = 'buckaroo_fee';
                $feeTotal['is_selected'] = $this->isCreditmemoTotalSelected($creditTotals, $feeTotal);
                $feeTotals[] = $feeTotal;
            }

            return array_merge(
                $this->getTotalsByCode($creditTotals, 'buckaroo_already_paid'),
                $feeTotals,
                $saleTotals
            );
        }
        return $this->helper->getTotals($source);
    }

    /**
     * The fee total offered as the refund checkbox: including tax when the store shows it
     *
     * With the "Both" display type the fee has two totals; the form offers a single checkbox, because
     * the parent block renders the buckaroo_fee block once for every total that names it.
     *
     * @param array $saleTotals
     *
     * @return array|null
     */
    private function getRefundFeeTotal(array $saleTotals): ?array
    {
        $feeTotals = [];
        foreach ($saleTotals as $saleTotal) {
            if (in_array($saleTotal['code'], self::FEE_CODES, true)) {
                $feeTotals[$saleTotal['code']] = $saleTotal;
            }
        }

        return $feeTotals['buckaroo_fee_incl'] ?? $feeTotals['buckaroo_fee'] ?? null;
    }

    /**
     * Whether earlier credit memos left part of the invoiced fee unrefunded
     *
     * Collecting the credit memo being created already added its own fee to the order's refunded fee,
     * so that fee is taken off again to get what earlier credit memos refunded.
     *
     * @param Creditmemo $creditmemo
     *
     * @return bool
     */
    private function isFeeLeftToRefund(Creditmemo $creditmemo): bool
    {
        $order = $creditmemo->getOrder();
        $refundedBefore = (float)$order->getBaseBuckarooFeeRefunded() - (float)$creditmemo->getBaseBuckarooFee();

        return (float)$order->getBaseBuckarooFeeInvoiced() - $refundedBefore > 0.0001;
    }

    /**
     * Get creditmemo totals
     *
     * @return array
     */
    public function getTotals()
    {
        $parent = $this->getParentBlock();
        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $source = $parent->getSource();

        return $this->getTotalsForCreditmemo($source);
    }

    /**
     * Check if fee is in creditmemo
     *
     * @param array $creditTotals
     * @param array $saleTotal
     *
     * @return bool
     */
    private function isCreditmemoTotalSelected($creditTotals, $saleTotal)
    {
        foreach ($creditTotals as $creditTotal) {
            if (isset($creditTotal['code']) && $creditTotal['code'] === $saleTotal['code']) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get specific totals by code
     *
     * @param array  $totals
     * @param string $code
     *
     * @return array
     */
    private function getTotalsByCode($totals, $code)
    {
        return array_filter($totals, function ($total) use ($code) {
            return $total['code'] === $code;
        });
    }

    /**
     * Get all totals excluding the total with the code
     *
     * @param array  $totals
     * @param string $code
     *
     * @return array
     */
    private function getTotalsExceptCode($totals, $code)
    {
        return array_filter($totals, function ($total) use ($code) {
            return $total['code'] !== $code;
        });
    }

    /**
     * Get the currency symbol of the order being shown (the fee amounts are in order currency)
     *
     * @return string
     */
    public function getCurrentCurrencySymbol()
    {
        $order = $this->getSourceOrder();
        if ($order !== null && $order->getOrderCurrencyCode()) {
            return $this->currency->getCurrency($order->getStoreId(), $order->getOrderCurrencyCode())
                ->getCurrencySymbol();
        }

        return $this->currency->getCurrency()->getCurrencySymbol();
    }

    /**
     * Order behind the parent totals block (order, invoice or credit memo)
     *
     * @return Order|null
     */
    private function getSourceOrder(): ?Order
    {
        $parent = $this->getParentBlock();
        $source = $parent ? $parent->getSource() : null;

        if ($source instanceof Order) {
            return $source;
        }

        return ($source instanceof Creditmemo || $source instanceof Invoice) ? $source->getOrder() : null;
    }
}
