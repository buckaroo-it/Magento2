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

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request;

use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Gateway\Data\Order\OrderAdapter;
use Buckaroo\Magento2\Gateway\Request\BancontactHostedFieldsDataBuilder;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Mrcash;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Hosted Fields session token is only paid when the shopper chose the card and Hosted Fields
 * are enabled for the order's store; every other Bancontact order keeps the standard flow.
 */
class BancontactHostedFieldsDataBuilderTest extends TestCase
{
    public function testHostedFieldsOrderIsPaidWithTheSessionToken(): void
    {
        $result = $this->build(true, [
            'client_side_mode'       => 'cc',
            'customer_encrypteddata' => ' session-token ',
        ]);

        $this->assertSame(['name' => 'bancontactmrcash', 'sessionId' => 'session-token'], $result);
    }

    /**
     * @param bool  $enabled
     * @param array $additionalInformation
     */
    #[DataProvider('standardFlowProvider')]
    public function testOtherOrdersKeepTheStandardFlow(bool $enabled, array $additionalInformation): void
    {
        $this->assertSame(['saveToken' => true], $this->build($enabled, $additionalInformation));
    }

    public static function standardFlowProvider(): array
    {
        return [
            'redirect'                      => [true, []],
            'qr code'                       => [true, ['client_side_mode' => 'mobile']],
            'token while hosted fields off' => [false, ['client_side_mode' => 'cc', 'customer_encrypteddata' => 'x']],
        ];
    }

    /**
     * @param mixed $token
     */
    #[DataProvider('missingTokenProvider')]
    public function testHostedFieldsOrderWithoutTokenIsRefused($token): void
    {
        $additionalInformation = ['client_side_mode' => 'cc'];
        if ($token !== null) {
            $additionalInformation['customer_encrypteddata'] = $token;
        }

        $this->expectException(Exception::class);
        $this->build(true, $additionalInformation);
    }

    public static function missingTokenProvider(): array
    {
        return [
            'missing'   => [null],
            'blank'     => ['  '],
            'not text'  => [['token']],
        ];
    }

    public function testHostedFieldsSettingIsReadForTheOrdersStore(): void
    {
        $config = $this->createMock(Mrcash::class);
        $config->expects($this->once())->method('isHostedFieldsEnabled')->with(7)->willReturn(false);

        (new BancontactHostedFieldsDataBuilder($config))->build([
            'payment' => $this->paymentDataObject(['client_side_mode' => 'cc'], 7),
        ]);
    }

    /**
     * @param bool  $enabled
     * @param array $additionalInformation
     *
     * @return array
     */
    private function build(bool $enabled, array $additionalInformation): array
    {
        $config = $this->createMock(Mrcash::class);
        $config->method('isHostedFieldsEnabled')->willReturn($enabled);

        return (new BancontactHostedFieldsDataBuilder($config))->build([
            'payment' => $this->paymentDataObject($additionalInformation, 1),
        ]);
    }

    /**
     * @param array $additionalInformation
     * @param int   $storeId
     *
     * @return PaymentDataObjectInterface
     */
    private function paymentDataObject(array $additionalInformation, int $storeId): PaymentDataObjectInterface
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn($storeId);

        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturn($additionalInformation);
        $payment->method('getOrder')->willReturn($order);

        $orderAdapter = $this->createMock(OrderAdapter::class);
        $orderAdapter->method('getOrder')->willReturn($order);

        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);
        $paymentDO->method('getOrder')->willReturn($orderAdapter);

        return $paymentDO;
    }
}
