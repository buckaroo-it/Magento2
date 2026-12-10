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
namespace Buckaroo\Magento2\Model\Total\Invoice\Tax;

class BuckarooFee extends \Magento\Sales\Model\Order\Invoice\Total\AbstractTotal
{
    /**
     * Collect buckaroo fee tax totals
     *
     * @param \Magento\Sales\Model\Order\Invoice $invoice
     *
     * @return $this
     */
    public function collect(\Magento\Sales\Model\Order\Invoice $invoice)
    {
        $order = $invoice->getOrder();

        $buckarooFeeTaxAmountLeft = $order->getBuckarooFeeTaxAmount() - $order->getBuckarooFeeTaxAmountInvoiced();
        $baseBuckarooFeeTaxAmountLeft = $order->getBuckarooFeeBaseTaxAmount()
            - $order->getBuckarooFeeBaseTaxAmountInvoiced();

        $buckarooFeeInclTaxLeft = $order->getBuckarooFeeInclTax() - $order->getBuckarooFeeInclTaxInvoiced();
        $baseBuckarooFeeInclTaxLeft = $order->getBaseBuckarooFeeInclTax() - $order->getBaseBuckarooFeeInclTaxInvoiced();

        if ($order->getBuckarooFeeBaseTaxAmount() && $baseBuckarooFeeTaxAmountLeft > 0) {
            // Like the fee itself, its tax is added in full, also when it is equal to or
            // higher than the rest of the invoice
            $invoice->setGrandTotal($invoice->getGrandTotal() + $buckarooFeeTaxAmountLeft);
            $invoice->setBaseGrandTotal($invoice->getBaseGrandTotal() + $baseBuckarooFeeTaxAmountLeft);
            $invoice->setTaxAmount($invoice->getTaxAmount() + $buckarooFeeTaxAmountLeft);
            $invoice->setBaseTaxAmount($invoice->getBaseTaxAmount() + $baseBuckarooFeeTaxAmountLeft);

            $invoice->setBuckarooFeeTaxAmount($buckarooFeeTaxAmountLeft);
            $invoice->setBuckarooFeeBaseTaxAmount($baseBuckarooFeeTaxAmountLeft);

            $invoice->setBuckarooFeeInclTax($buckarooFeeInclTaxLeft);
            $invoice->setBaseBuckarooFeeInclTax($baseBuckarooFeeInclTaxLeft);
        }

        return $this;
    }
}
