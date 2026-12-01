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
     * Magento puts qty_canceled on the invoiced line: on the parent line only for a configurable product
     * and a fixed-price bundle (children keep 0), on the child lines for a dynamic-price bundle (BTI-2188).
     */
    public function testCollectsTheReleasedQuantityOfSimpleProducts(): void
    {
        $configurableChild = $this->item('MH01-XS-Black', 11, 0, 'simple', [], 2);
        $configurable = $this->item('MH01-XS-Black', 10, 2, 'configurable', [$configurableChild], 2);
        $configurableChild->method('getParentItem')->willReturn($configurable);

        $dynamicChild = $this->item('24-WG081-blue', 21, 3, 'simple', [], 3);
        $dynamicBundle = $this->item('24-WG080-dynamic', 20, 0, 'bundle', [$dynamicChild], 1);
        $dynamicChild->method('getParentItem')->willReturn($dynamicBundle);

        // Fixed-price bundle ordered twice, three of the child per bundle
        $fixedChild = $this->item('24-WG084', 31, 0, 'simple', [], 6);
        $fixedBundle = $this->item('24-WG080-fixed', 30, 2, 'bundle', [$fixedChild], 2);
        $fixedChild->method('getParentItem')->willReturn($fixedBundle);

        $simple = $this->item('24-MB01', 5, 1, 'simple');
        $shipped = $this->item('24-MB02', 6, 0, 'simple');
        // The same simple product on a line of its own adds up with the configurable's child
        $sameSku = $this->item('MH01-XS-Black', 11, 1, 'simple');

        $order = $this->createMock(Order::class);
        $order->method('getAllItems')->willReturn([
            $configurable, $configurableChild, $dynamicBundle, $dynamicChild, $fixedBundle, $fixedChild, $simple, $shipped,
            $sameSku
        ]);

        $released = (new \ReflectionMethod(Uncancel::class, 'getReleasedQuantities'))
            ->invoke($this->uncancel(), $order);

        $this->assertSame([
            'MH01-XS-Black' => [11, 3.0, 'simple'],
            '24-WG081-blue' => [21, 3.0, 'simple'],
            '24-WG084'      => [31, 6.0, 'simple'],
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
     * A parent line without an ordered quantity releases nothing instead of dividing by zero.
     */
    public function testChildOfAParentWithoutOrderedQuantityReleasesNothing(): void
    {
        $child = $this->item('MH03-M-Blue', 15, 0, 'simple', [], 1);
        $parent = $this->item('MH03-M-Blue', 14, 1, 'configurable', [$child], 0);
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
     * @param float  $qtyOrdered
     *
     * @return Item
     */
    private function item(
        string $sku,
        int $productId,
        float $qtyCanceled,
        string $type,
        array $children = [],
        float $qtyOrdered = 1
    ): Item {
        $item = $this->createMock(Item::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getProductId')->willReturn($productId);
        // Magento loads quantities from the database as numeric strings
        $item->method('getQtyCanceled')->willReturn(sprintf('%.4F', $qtyCanceled));
        $item->method('getProductType')->willReturn($type);
        $item->method('getChildrenItems')->willReturn($children);
        $item->method('getQtyOrdered')->willReturn(sprintf('%.4F', $qtyOrdered));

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
