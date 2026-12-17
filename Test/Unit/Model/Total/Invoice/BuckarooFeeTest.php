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

namespace Buckaroo\Magento2\Test\Unit\Model\Total\Invoice;

use Buckaroo\Magento2\Model\Total\Invoice\BuckarooFee;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;

class BuckarooFeeTest extends BaseTest
{
    protected $instanceClass = BuckarooFee::class;

    /**
     * @param array $orderData order-level fee data (snake_case keys)
     * @param array $invoiceData invoice totals before collect
     * @return Invoice
     */
    private function createInvoice(array $orderData, array $invoiceData)
    {
        $orderMock = $this->getFakeMock(Order::class)->onlyMethods([])->getMock();
        $orderMock->setData($orderData);

        $invoiceMock = $this->getFakeMock(Invoice::class)->onlyMethods(['getOrder'])->getMock();
        $invoiceMock->method('getOrder')->willReturn($orderMock);
        $invoiceMock->setData($invoiceData);

        return $invoiceMock;
    }

    /**
     * @return array
     */
    public static function feeProvider(): array
    {
        return [
            'fee lower than the rest of the order' => [5.0, 0.0, 39.0, 44.0, 5.0],
            'fee higher than the rest of the order' => [50.0, 0.0, 22.0, 72.0, 50.0],
            'fee equal to the rest of the order' => [22.0, 0.0, 22.0, 44.0, 22.0],
            'fee partly invoiced before' => [50.0, 20.0, 22.0, 52.0, 30.0],
        ];
    }

    /**
     * @dataProvider feeProvider
     */
    public function testCollectAddsRemainingFeeToInvoice(
        float $fee,
        float $feeInvoiced,
        float $invoiceTotal,
        float $expectedTotal,
        float $expectedFee
    ): void {
        $invoice = $this->createInvoice(
            [
                'buckaroo_fee'                => $fee,
                'base_buckaroo_fee'           => $fee,
                'buckaroo_fee_invoiced'       => $feeInvoiced,
                'base_buckaroo_fee_invoiced'  => $feeInvoiced,
            ],
            [
                'grand_total'      => $invoiceTotal,
                'base_grand_total' => $invoiceTotal,
            ]
        );

        $this->getInstance()->collect($invoice);

        $this->assertEquals($expectedTotal, $invoice->getGrandTotal());
        $this->assertEquals($expectedTotal, $invoice->getBaseGrandTotal());
        $this->assertEquals($expectedFee, $invoice->getBuckarooFee());
        $this->assertEquals($expectedFee, $invoice->getBaseBuckarooFee());
    }

    public function testCollectUsesTheStoreAndBaseAmountsSeparately(): void
    {
        $invoice = $this->createInvoice(
            [
                'buckaroo_fee'                => 60.0,
                'base_buckaroo_fee'           => 50.0,
                'buckaroo_fee_invoiced'       => 0.0,
                'base_buckaroo_fee_invoiced'  => 0.0,
            ],
            [
                'grand_total'      => 26.4,
                'base_grand_total' => 22.0,
            ]
        );

        $this->getInstance()->collect($invoice);

        $this->assertEquals(86.4, $invoice->getGrandTotal());
        $this->assertEquals(72.0, $invoice->getBaseGrandTotal());
        $this->assertEquals(60.0, $invoice->getBuckarooFee());
        $this->assertEquals(50.0, $invoice->getBaseBuckarooFee());
    }

    public function testCollectLeavesInvoiceUntouchedWhenFeeIsFullyInvoiced(): void
    {
        $invoice = $this->createInvoice(
            [
                'buckaroo_fee'                => 50.0,
                'base_buckaroo_fee'           => 50.0,
                'buckaroo_fee_invoiced'       => 50.0,
                'base_buckaroo_fee_invoiced'  => 50.0,
            ],
            [
                'grand_total'      => 22.0,
                'base_grand_total' => 22.0,
            ]
        );

        $this->getInstance()->collect($invoice);

        $this->assertEquals(22.0, $invoice->getGrandTotal());
        $this->assertEquals(22.0, $invoice->getBaseGrandTotal());
        $this->assertNull($invoice->getBuckarooFee());
        $this->assertNull($invoice->getBaseBuckarooFee());
    }

    public function testCollectLeavesInvoiceUntouchedWithoutFee(): void
    {
        $invoice = $this->createInvoice(
            [
                'buckaroo_fee'      => 0.0,
                'base_buckaroo_fee' => 0.0,
            ],
            [
                'grand_total'      => 22.0,
                'base_grand_total' => 22.0,
            ]
        );

        $this->getInstance()->collect($invoice);

        $this->assertEquals(22.0, $invoice->getGrandTotal());
        $this->assertNull($invoice->getBuckarooFee());
    }
}
