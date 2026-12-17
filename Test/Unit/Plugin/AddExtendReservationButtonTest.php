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

namespace Buckaroo\Magento2\Test\Unit\Plugin;

use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Service\Order\ExtendReservation;
use Buckaroo\Magento2\Plugin\AddExtendReservationButton;
use Magento\Backend\Block\Widget\Button\ButtonList;
use Magento\Backend\Block\Widget\Button\Toolbar;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AddExtendReservationButtonTest extends TestCase
{
    /**
     * @var AddExtendReservationButton
     */
    private AddExtendReservationButton $plugin;

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepositoryMock;

    /**
     * @var ExtendReservation|MockObject
     */
    private $extendReservationMock;

    /**
     * @var UrlInterface|MockObject
     */
    private $urlBuilderMock;

    /**
     * @var Toolbar|MockObject
     */
    private $toolbarMock;

    /**
     * @var ButtonList|MockObject
     */
    private $buttonListMock;

    /**
     * @var AuthorizationInterface|MockObject
     */
    private $authorizationMock;

    protected function setUp(): void
    {
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $this->extendReservationMock = $this->createMock(ExtendReservation::class);
        $this->urlBuilderMock = $this->createMock(UrlInterface::class);
        $this->toolbarMock = $this->createMock(Toolbar::class);
        $this->buttonListMock = $this->createMock(ButtonList::class);
        $this->authorizationMock = $this->createMock(AuthorizationInterface::class);
        $this->authorizationMock->method('isAllowed')
            ->willReturnCallback(fn (string $resource) => $resource === 'Buckaroo_Magento2::extend_reservation');

        $this->plugin = new AddExtendReservationButton(
            $this->orderRepositoryMock,
            $this->extendReservationMock,
            $this->urlBuilderMock,
            $this->createMock(BuckarooLoggerInterface::class),
            $this->authorizationMock
        );
    }

    public function testAddsButtonWhenReservationCanBeExtended(): void
    {
        // Arrange
        $orderMock = $this->createMock(Order::class);
        $contextMock = $this->createContextMock('123', 'sales_order_view');

        $this->orderRepositoryMock->method('get')->with(123)->willReturn($orderMock);
        $this->extendReservationMock->method('canExtend')->with($orderMock)->willReturn(true);
        $this->urlBuilderMock->method('getUrl')
            ->with('buckaroo/klarna/extendreservation', ['order_id' => '123'])
            ->willReturn('https://admin.example.com/buckaroo/klarna/extendreservation/order_id/123');

        // Assert
        $this->buttonListMock->expects($this->once())
            ->method('add')
            ->with('extendKlarnaReservationButton', $this->callback(function (array $button): bool {
                return (string)$button['label'] === 'Extend Klarna Reservation'
                    && $button['class'] === 'reset'
                    && str_contains($button['onclick'], 'https://admin.example.com/buckaroo/klarna/extendreservation/order_id/123');
            }), -1);

        // Act
        $this->plugin->beforePushButtons($this->toolbarMock, $contextMock, $this->buttonListMock);
    }

    public function testDoesNotAddButtonWhenExtendReservationResourceIsDenied(): void
    {
        // Arrange
        $authorizationMock = $this->createMock(AuthorizationInterface::class);
        $authorizationMock->expects($this->once())
            ->method('isAllowed')
            ->with('Buckaroo_Magento2::extend_reservation')
            ->willReturn(false);
        $plugin = new AddExtendReservationButton(
            $this->orderRepositoryMock,
            $this->extendReservationMock,
            $this->urlBuilderMock,
            $this->createMock(BuckarooLoggerInterface::class),
            $authorizationMock
        );
        $contextMock = $this->createContextMock('123', 'sales_order_view');
        $this->extendReservationMock->method('canExtend')->willReturn(true);

        // Assert
        $this->orderRepositoryMock->expects($this->never())->method('get');
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $plugin->beforePushButtons($this->toolbarMock, $contextMock, $this->buttonListMock);
    }

    public function testDoesNotAddButtonWithoutOrderIdParam(): void
    {
        // Arrange
        $contextMock = $this->createContextMock(null, 'sales_order_view');

        // Assert
        $this->orderRepositoryMock->expects($this->never())->method('get');
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->plugin->beforePushButtons($this->toolbarMock, $contextMock, $this->buttonListMock);
    }

    public function testDoesNotAddButtonOnOtherAdminPages(): void
    {
        // Arrange
        $contextMock = $this->createContextMock('123', 'sales_order_invoice_view');

        // Assert
        $this->orderRepositoryMock->expects($this->never())->method('get');
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->plugin->beforePushButtons($this->toolbarMock, $contextMock, $this->buttonListMock);
    }

    public function testDoesNotAddButtonWhenReservationCannotBeExtended(): void
    {
        // Arrange
        $orderMock = $this->createMock(Order::class);
        $contextMock = $this->createContextMock('123', 'sales_order_view');

        $this->orderRepositoryMock->method('get')->with(123)->willReturn($orderMock);
        $this->extendReservationMock->method('canExtend')->with($orderMock)->willReturn(false);

        // Assert
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->plugin->beforePushButtons($this->toolbarMock, $contextMock, $this->buttonListMock);
    }

    public function testDoesNotAddButtonWhenOrderCannotBeLoaded(): void
    {
        // Arrange
        $contextMock = $this->createContextMock('999', 'sales_order_view');

        $this->orderRepositoryMock->method('get')
            ->with(999)
            ->willThrowException(new \Exception('Order not found'));

        // Assert
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->plugin->beforePushButtons($this->toolbarMock, $contextMock, $this->buttonListMock);
    }

    /**
     * Create a block context mock exposing the given request parameters.
     *
     * @param string|null $orderId
     * @param string      $fullActionName
     *
     * @return AbstractBlock|MockObject
     */
    private function createContextMock(?string $orderId, string $fullActionName)
    {
        $requestMock = $this->getMockBuilder(\Buckaroo\Magento2\Test\Unit\Stubs\RequestInterfaceStub::class)
            ->getMock();
        $requestMock->method('getParam')->with('order_id')->willReturn($orderId);
        $requestMock->method('getFullActionName')->willReturn($fullActionName);

        $contextMock = $this->createMock(AbstractBlock::class);
        $contextMock->method('getRequest')->willReturn($requestMock);

        return $contextMock;
    }
}
