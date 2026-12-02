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

namespace Buckaroo\Magento2\Test\Unit\Gateway\Http\Client;

use Buckaroo\Magento2\Gateway\Http\Client\TransactionPayOrPayWithToken;
use Buckaroo\Magento2\Gateway\Http\Client\TransactionType;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Model\Method\Logger as PaymentLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A Bancontact Hosted Fields session is paid with PayWithToken through the SDK's credit card method;
 * every other Bancontact request keeps a plain Pay on the method's own SDK method.
 */
class TransactionPayOrPayWithTokenTest extends TestCase
{
    public function testSessionIsPaidWithTokenThroughTheCreditCardSdkMethod(): void
    {
        $adapter = $this->createMock(BuckarooAdapter::class);
        $adapter->expects($this->once())
            ->method('execute')
            ->with(
                TransactionType::PAY_WITH_TOKEN,
                'mrcash',
                [
                    'name'      => 'bancontactmrcash',
                    'sessionId' => 'session-token',
                    BuckarooAdapter::SDK_METHOD_KEY => 'creditcard',
                ]
            )
            ->willReturn($this->createStub(TransactionResponse::class));

        $this->placeRequest($adapter, [
            'payment_method' => 'mrcash',
            'name'           => 'bancontactmrcash',
            'sessionId'      => 'session-token',
        ]);
    }

    /**
     * @param array $body
     */
    #[DataProvider('payRequestProvider')]
    public function testRequestWithoutSessionIsAPlainPay(array $body): void
    {
        $expected = $body;
        unset($expected['payment_method']);

        $adapter = $this->createMock(BuckarooAdapter::class);
        $adapter->expects($this->once())
            ->method('execute')
            ->with(TransactionType::PAY, 'mrcash', $expected)
            ->willReturn($this->createStub(TransactionResponse::class));

        $this->placeRequest($adapter, $body);
    }

    public static function payRequestProvider(): array
    {
        return [
            'redirect'      => [['payment_method' => 'mrcash', 'saveToken' => true]],
            'empty session' => [['payment_method' => 'mrcash', 'sessionId' => '']],
            'not a string'  => [['payment_method' => 'mrcash', 'sessionId' => ['token']]],
        ];
    }

    /**
     * @param BuckarooAdapter $adapter
     * @param array           $body
     */
    private function placeRequest(BuckarooAdapter $adapter, array $body): void
    {
        $transfer = $this->createMock(TransferInterface::class);
        $transfer->method('getBody')->willReturn($body);

        $client = new TransactionPayOrPayWithToken(
            $this->createMock(LoggerInterface::class),
            $this->createMock(PaymentLogger::class),
            $adapter
        );

        $client->placeRequest($transfer);
    }
}
