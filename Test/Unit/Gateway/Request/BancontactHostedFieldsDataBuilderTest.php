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
use Buckaroo\Magento2\Observer\DataAssignObserver;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BancontactHostedFieldsDataBuilderTest extends TestCase
{
    private const STORE_ID = 3;

    public function testHostedFieldsPaymentPaysWithTheSession(): void
    {
        $result = $this->build(BancontactHostedFieldsDataBuilder::CHECKOUT_MODE_HOSTED_FIELDS, 'hf_session', true);

        $this->assertSame(['name' => 'bancontactmrcash', 'sessionId' => 'hf_session'], $result);
    }

    public static function standardPaymentProvider(): array
    {
        return [
            'redirect' => ['redirect', null, true],
            'QR code' => ['qr', null, true],
            // A session left on the quote by an earlier Hosted Fields attempt is not reused
            'QR code after a Hosted Fields attempt' => ['qr', 'hf_stale', true],
            'no checkout mode' => [null, null, true],
            'Hosted Fields turned off after the checkout loaded' => ['hosted_fields', 'hf_session', false],
        ];
    }

    #[DataProvider('standardPaymentProvider')]
    public function testOtherPaymentsKeepTheStandardPay(?string $mode, ?string $sessionId, bool $hostedFields): void
    {
        $this->assertSame(['saveToken' => true], $this->build($mode, $sessionId, $hostedFields));
    }

    public static function missingSessionProvider(): array
    {
        return [
            'no session' => [null],
            'empty session' => [''],
        ];
    }

    #[DataProvider('missingSessionProvider')]
    public function testHostedFieldsPaymentWithoutSessionIsRefused(?string $sessionId): void
    {
        $this->expectException(Exception::class);

        $this->build(BancontactHostedFieldsDataBuilder::CHECKOUT_MODE_HOSTED_FIELDS, $sessionId, true);
    }

    /**
     * @param string|null $mode         Checkout mode the renderer sent
     * @param string|null $sessionId    Hosted Fields session on the payment
     * @param bool        $hostedFields Whether Bancontact Hosted Fields are on for the order's store
     *
     * @return array
     */
    private function build(?string $mode, ?string $sessionId, bool $hostedFields): array
    {
        $payment = $this->createMock(InfoInterface::class);
        $payment->method('getAdditionalInformation')->willReturnMap([
            [DataAssignObserver::CLIENT_SIDE_MODE, $mode],
            [DataAssignObserver::CUSTOMER_ENCRYPTEDDATA, $sessionId],
        ]);

        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(self::STORE_ID);

        $orderAdapter = $this->createMock(OrderAdapter::class);
        $orderAdapter->method('getOrder')->willReturn($order);

        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);
        $paymentDataObject->method('getOrder')->willReturn($orderAdapter);

        $config = $this->createMock(Mrcash::class);
        $config->method('isHostedFieldsEnabled')->with(self::STORE_ID)->willReturn($hostedFields);

        return (new BancontactHostedFieldsDataBuilder($config))->build(['payment' => $paymentDataObject]);
    }
}
