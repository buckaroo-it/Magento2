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

namespace Buckaroo\Magento2\Test\Unit\Service\Order;

use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Service\Order\Uncancel;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Module\Manager;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\TestCase;

class UncancelStockTest extends TestCase
{
    /**
     * The quantities the cancel gave back are taken again, per simple product (BTI-2031).
     *
     * Magento cancels a configurable product on its parent line only (the child keeps qty_canceled 0),
     * while bundle children carry their own qty_canceled (BTI-2188).
     */
    public function testCollectsTheReleasedQuantityOfSimpleProducts(): void
    {
        $configurableChild = $this->item('MH01-XS-Black', 11, 0, 'simple');
        $configurable = $this->item('MH01-XS-Black', 10, 2, 'configurable', [$configurableChild]);
        $configurableChild->method('getParentItem')->willReturn($configurable);

        $bundleChild = $this->item('24-WG080', 21, 3, 'simple');
        $bundle = $this->item('24-WG080-bundle', 20, 1, 'bundle', [$bundleChild]);
        $bundleChild->method('getParentItem')->willReturn($bundle);

        $simple = $this->item('24-MB01', 5, 1, 'simple');
        $shipped = $this->item('24-MB02', 6, 0, 'simple');

        $order = $this->createMock(Order::class);
        $order->method('getAllItems')->willReturn([
            $configurable, $configurableChild, $bundle, $bundleChild, $simple, $shipped
        ]);

        $released = (new \ReflectionMethod(Uncancel::class, 'getReleasedQuantities'))
            ->invoke($this->uncancel(), $order);

        $this->assertSame([
            'MH01-XS-Black' => [11, 2.0, 'simple'],
            '24-WG080'      => [21, 3.0, 'simple'],
            '24-MB01'       => [5, 1.0, 'simple'],
        ], $released);
    }

    /**
     * A configurable child that was not cancelled releases nothing.
     */
    public function testConfigurableChildOfAnUncancelledParentReleasesNothing(): void
    {
        $child = $this->item('MH02-S-Red', 13, 0, 'simple');
        $parent = $this->item('MH02-S-Red', 12, 0, 'configurable', [$child]);
        $child->method('getParentItem')->willReturn($parent);

        $order = $this->createMock(Order::class);
        $order->method('getAllItems')->willReturn([$parent, $child]);

        $released = (new \ReflectionMethod(Uncancel::class, 'getReleasedQuantities'))
            ->invoke($this->uncancel(), $order);

        $this->assertSame([], $released);
    }

    /**
     * @param string $sku
     * @param int    $productId
     * @param float  $qtyCanceled
     * @param string $type
     * @param array  $children
     *
     * @return Item
     */
    private function item(string $sku, int $productId, float $qtyCanceled, string $type, array $children = []): Item
    {
        $item = $this->createMock(Item::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getProductId')->willReturn($productId);
        $item->method('getQtyCanceled')->willReturn($qtyCanceled);
        $item->method('getProductType')->willReturn($type);
        $item->method('getChildrenItems')->willReturn($children);

        return $item;
    }

    /**
     * @return Uncancel
     */
    private function uncancel(): Uncancel
    {
        return new Uncancel(
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(ManagerInterface::class),
            $this->createMock(Manager::class),
            $this->createMock(BuckarooLoggerInterface::class)
        );
    }
}
