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

namespace Buckaroo\Magento2\Test\Unit\Controller\Mrcash;

use Buckaroo\Magento2\Controller\Mrcash\Pay;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Bancontact QR page only shows the QR code of the Bancontact QR order this session just placed.
 */
class PayTest extends TestCase
{
    private const KEY = '2ECCAAB0B23D44B5BAA7DF8DE62F8AAB';

    public function testIsPostOnly(): void
    {
        $pay = $this->createController(true, self::KEY, $this->createOrder());

        $this->assertInstanceOf(HttpPostActionInterface::class, $pay);
        $this->assertNotInstanceOf(HttpGetActionInterface::class, $pay);
    }

    public function testShowsTheQrCodeOfTheSessionsOwnOrder(): void
    {
        $page = $this->createMock(Page::class);
        $pay = $this->createController(true, self::KEY, $this->createOrder(), $page);

        $this->assertSame($page, $pay->execute());
    }

    /**
     * @param bool        $validFormKey
     * @param string      $postedKey
     * @param string|null $method
     * @param string|null $mode
     * @param string|null $orderKey
     * @param bool        $hasOrder
     */
    #[DataProvider('refusedProvider')]
    public function testRefusesEveryOtherRequest(
        bool $validFormKey,
        string $postedKey,
        ?string $method,
        ?string $mode,
        ?string $orderKey,
        bool $hasOrder = true
    ): void {
        $order = $hasOrder ? $this->createOrder($method, $mode, $orderKey) : null;
        $pay = $this->createController($validFormKey, $postedKey, $order);

        $this->assertNull($pay->execute());
    }

    public static function refusedProvider(): array
    {
        $method = 'buckaroo_magento2_mrcash';

        return [
            'invalid form key'      => [false, self::KEY, $method, 'mobile', self::KEY],
            'no key posted'         => [true, '', $method, 'mobile', self::KEY],
            'no order in session'   => [true, self::KEY, null, null, null, false],
            'other payment method'  => [true, self::KEY, 'buckaroo_magento2_ideal', 'mobile', self::KEY],
            'not a qr code order'   => [true, self::KEY, $method, 'cc', self::KEY],
            'other transaction key' => [true, self::KEY, $method, 'mobile', 'ANOTHERKEY'],
            'order without key'     => [true, self::KEY, $method, 'mobile', null],
        ];
    }

    /**
     * @param string|null $method
     * @param string|null $mode
     * @param string|null $transactionKey
     *
     * @return Order
     */
    private function createOrder(
        ?string $method = 'buckaroo_magento2_mrcash',
        ?string $mode = 'mobile',
        ?string $transactionKey = self::KEY
    ): Order {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->willReturnMap([
            ['client_side_mode', $mode],
            ['buckaroo_original_transaction_key', $transactionKey],
        ]);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($method === null ? null : $payment);

        return $order;
    }

    /**
     * @param bool       $validFormKey
     * @param string     $postedKey
     * @param Order|null $order
     * @param Page|null  $page
     *
     * @return Pay
     */
    private function createController(bool $validFormKey, string $postedKey, ?Order $order, ?Page $page = null): Pay
    {
        $request = $this->createMock(Http::class);
        $request->method('getParam')->willReturnMap([['Key', '', $postedKey]]);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);

        $pageFactory = $this->createMock(PageFactory::class);
        if ($page === null) {
            $pageFactory->expects($this->never())->method('create');
        } else {
            $pageFactory->method('create')->willReturn($page);
        }

        $formKeyValidator = $this->createMock(FormKeyValidator::class);
        $formKeyValidator->method('validate')->willReturn($validFormKey);

        $checkoutSession = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLastRealOrder'])
            ->getMock();
        $checkoutSession->method('getLastRealOrder')->willReturn($order);

        return new Pay($context, $pageFactory, $formKeyValidator, $checkoutSession);
    }
}
