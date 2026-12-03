<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please send an email
 * to support@buckaroo.nl so we can send you a copy immediately.
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   MIT
 */
declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request\Invoice;

use Buckaroo\Magento2\Gateway\Request\Articles\ArticleTotalRegistry;
use Buckaroo\Magento2\Gateway\Request\Invoice\InvoiceNumberDataBuilder;
use Buckaroo\Magento2\Helper\Data as BuckarooHelper;
use Buckaroo\Magento2\Test\Unit\Gateway\Request\AbstractDataBuilderTest;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;

class InvoiceNumberDataBuilderTest extends AbstractDataBuilderTest
{
    /**
     * @var InvoiceNumberDataBuilder
     */
    private $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $helper = $this->createMock(BuckarooHelper::class);
        $helper->method('areEqualAmounts')->willReturnCallback(
            static function ($left, $right) {
                return abs((float)$left - (float)$right) < 0.005;
            }
        );
        $this->builder = new InvoiceNumberDataBuilder($helper, new ArticleTotalRegistry());
    }

    public function testFullCaptureSendsTheOrderNumber(): void
    {
        $this->assertSame('100000001', $this->capture('100000001', 50.0, 50.0, 1));
    }

    public function testPartialCaptureSendsTheInvoiceSuffix(): void
    {
        $this->assertSame('100000002-1', $this->capture('100000002', 100.0, 40.0, 1));
    }

    /**
     * One process capturing several orders (bulk ship, async bulk API): a full capture
     * must not turn the next partial capture into a full one.
     */
    public function testPartialCaptureAfterAFullCaptureKeepsTheInvoiceSuffix(): void
    {
        $this->assertSame('100000001', $this->capture('100000001', 50.0, 50.0, 1));
        $this->assertSame('100000002-1', $this->capture('100000002', 100.0, 40.0, 1));
        $this->assertSame('100000002-2', $this->capture('100000002', 100.0, 60.0, 2));
    }

    /**
     * Build the invoice number for a capture of the given order
     *
     * @param string $incrementId
     * @param float $orderTotal
     * @param float $invoiceTotal
     * @param int $numberOfInvoices
     * @return string
     */
    private function capture(string $incrementId, float $orderTotal, float $invoiceTotal, int $numberOfInvoices): string
    {
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getGrandTotal')->willReturn($invoiceTotal);
        $collection = $this->createMock(InvoiceCollection::class);
        $collection->method('count')->willReturn($numberOfInvoices);
        $collection->method('getLastItem')->willReturn($invoice);

        $this->orderMock = $this->createMock(Order::class);
        $this->orderMock->method('getIncrementId')->willReturn($incrementId);
        $this->orderMock->method('getGrandTotal')->willReturn($orderTotal);
        $this->orderMock->method('getTotalPaid')->willReturn(0.0);
        $this->orderMock->method('getInvoiceCollection')->willReturn($collection);

        return $this->builder->build(['payment' => $this->getPaymentDOMock()])['invoice'];
    }
}
