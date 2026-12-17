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

use Buckaroo\Magento2\Model\ConfigProvider\Factory;
use Buckaroo\Magento2\Model\ConfigProvider\Method\PayLink;
use Buckaroo\Magento2\Plugin\PluginBefore;
use Magento\Backend\Block\Widget\Button\ButtonList;
use Magento\Backend\Block\Widget\Button\Toolbar;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PluginBeforeTest extends TestCase
{
    /**
     * @var Factory|MockObject
     */
    private $configFactoryMock;

    /**
     * @var PayLink|MockObject
     */
    private $payLinkConfigMock;

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepositoryMock;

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

    protected function setUp(): void
    {
        $this->payLinkConfigMock = $this->createMock(PayLink::class);
        $this->configFactoryMock = $this->createMock(Factory::class);
        $this->configFactoryMock->method('get')->with('paylink')->willReturn($this->payLinkConfigMock);
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $this->urlBuilderMock = $this->createMock(UrlInterface::class);
        $this->urlBuilderMock->method('getUrl')
            ->willReturn('https://admin.example.com/buckaroo/paylink/index/order/order_id/123');
        $this->toolbarMock = $this->createMock(Toolbar::class);
        $this->buttonListMock = $this->createMock(ButtonList::class);
    }

    public function testAddsButtonWhenPaylinkResourceIsAllowed(): void
    {
        // Arrange
        $this->payLinkConfigMock->method('getActive')->willReturn('1');
        $this->orderRepositoryMock->method('get')->with('123')
            ->willReturn($this->createOrderMock('new', 'buckaroo_magento2_ideal'));
        $this->urlBuilderMock->expects($this->once())
            ->method('getUrl')
            ->with('buckaroo/paylink/index/order', ['order_id' => '123']);

        // Assert
        $this->buttonListMock->expects($this->once())
            ->method('add')
            ->with('payLinkButton', $this->callback(function (array $button): bool {
                return (string)$button['label'] === 'Create Paylink'
                    && $button['class'] === 'reset'
                    && str_contains(
                        $button['onclick'],
                        'https://admin.example.com/buckaroo/paylink/index/order/order_id/123'
                    );
            }), -1);

        // Act
        $this->createPlugin(true)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock('123', 'sales_order_view'),
            $this->buttonListMock
        );
    }

    public function testDoesNotAddButtonWhenPaylinkResourceIsDenied(): void
    {
        // Arrange
        $this->payLinkConfigMock->method('getActive')->willReturn('1');
        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock('new', 'buckaroo_magento2_ideal'));

        // Assert
        $this->orderRepositoryMock->expects($this->never())->method('get');
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->createPlugin(false)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock('123', 'sales_order_view'),
            $this->buttonListMock
        );
    }

    public function testDoesNotAddButtonWhenPaylinkIsDisabled(): void
    {
        // Arrange
        $this->payLinkConfigMock->method('getActive')->willReturn('0');
        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock('new', 'buckaroo_magento2_ideal'));

        // Assert
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->createPlugin(true)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock('123', 'sales_order_view'),
            $this->buttonListMock
        );
    }

    public function testDoesNotAddButtonWhenOrderIsPaidWithPaylink(): void
    {
        // Arrange
        $this->payLinkConfigMock->method('getActive')->willReturn('1');
        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock('new', PayLink::CODE));

        // Assert
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->createPlugin(true)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock('123', 'sales_order_view'),
            $this->buttonListMock
        );
    }

    public function testDoesNotAddButtonWhenOrderIsNotNew(): void
    {
        // Arrange
        $this->payLinkConfigMock->method('getActive')->willReturn('1');
        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock('processing', 'buckaroo_magento2_ideal'));

        // Assert
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->createPlugin(true)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock('123', 'sales_order_view'),
            $this->buttonListMock
        );
    }

    public function testDoesNotAddButtonOnOtherAdminPages(): void
    {
        // Arrange
        $this->payLinkConfigMock->method('getActive')->willReturn('1');
        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock('new', 'buckaroo_magento2_ideal'));

        // Assert
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->createPlugin(true)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock('123', 'sales_order_invoice_view'),
            $this->buttonListMock
        );
    }

    public function testDoesNotAddButtonWithoutOrderIdParam(): void
    {
        // Assert
        $this->orderRepositoryMock->expects($this->never())->method('get');
        $this->buttonListMock->expects($this->never())->method('add');

        // Act
        $this->createPlugin(true)->beforePushButtons(
            $this->toolbarMock,
            $this->createContextMock(null, 'sales_order_view'),
            $this->buttonListMock
        );
    }

    /**
     * Build the plugin with an authorization mock that answers only for the PayLink resource.
     *
     * @param bool $allowed
     *
     * @return PluginBefore
     */
    private function createPlugin(bool $allowed): PluginBefore
    {
        $authorizationMock = $this->createMock(AuthorizationInterface::class);
        $authorizationMock->method('isAllowed')
            ->willReturnCallback(
                fn (string $resource) => $allowed && $resource === 'Buckaroo_Magento2::paylink'
            );

        return new PluginBefore(
            $this->configFactoryMock,
            $this->orderRepositoryMock,
            $this->urlBuilderMock,
            $authorizationMock
        );
    }

    /**
     * @param string $state
     * @param string $paymentMethod
     *
     * @return Order|MockObject
     */
    private function createOrderMock(string $state, string $paymentMethod)
    {
        $paymentMock = $this->createMock(Payment::class);
        $paymentMock->method('getMethod')->willReturn($paymentMethod);

        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getState')->willReturn($state);
        $orderMock->method('getStoreId')->willReturn(1);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        return $orderMock;
    }

    /**
     * @param string|null $orderId
     * @param string      $fullActionName
     *
     * @return AbstractBlock|MockObject
     */
    private function createContextMock(?string $orderId, string $fullActionName)
    {
        $requestMock = $this->createMock(Http::class);
        $requestMock->method('getParam')->with('order_id')->willReturn($orderId);
        $requestMock->method('getFullActionName')->willReturn($fullActionName);

        $contextMock = $this->createMock(AbstractBlock::class);
        $contextMock->method('getRequest')->willReturn($requestMock);

        return $contextMock;
    }
}
