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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TransactionPayOrPayWithTokenTest extends TestCase
{
    /**
     * @var BuckarooAdapter|MockObject
     */
    private $adapter;

    /**
     * @var TransactionPayOrPayWithToken
     */
    private $client;

    protected function setUp(): void
    {
        $this->adapter = $this->createMock(BuckarooAdapter::class);
        $this->client = new TransactionPayOrPayWithToken(
            $this->createStub(LoggerInterface::class),
            $this->createStub(PaymentLogger::class),
            $this->adapter
        );
    }

    public function testSessionIsPaidWithTokenThroughTheSdkCreditCardMethod(): void
    {
        $response = $this->createStub(TransactionResponse::class);
        $this->adapter->expects($this->once())
            ->method('execute')
            ->with(
                TransactionType::PAY_WITH_TOKEN,
                'mrcash',
                ['name' => 'bancontactmrcash', 'sessionId' => 'hf_session'],
                'creditcard'
            )
            ->willReturn($response);

        $result = $this->client->placeRequest($this->transfer([
            'payment_method' => 'mrcash',
            'name' => 'bancontactmrcash',
            'sessionId' => 'hf_session',
        ]));

        $this->assertSame(['object' => $response], $result);
    }

    public function testRequestWithoutSessionIsAStandardPay(): void
    {
        $this->adapter->expects($this->once())
            ->method('execute')
            ->with(TransactionType::PAY, 'mrcash', ['saveToken' => true])
            ->willReturn($this->createStub(TransactionResponse::class));

        $this->client->placeRequest($this->transfer(['payment_method' => 'mrcash', 'saveToken' => true]));
    }

    public function testEmptySessionIsAStandardPay(): void
    {
        $this->adapter->expects($this->once())
            ->method('execute')
            ->with(TransactionType::PAY, 'mrcash', ['sessionId' => ''])
            ->willReturn($this->createStub(TransactionResponse::class));

        $this->client->placeRequest($this->transfer(['payment_method' => 'mrcash', 'sessionId' => '']));
    }

    /**
     * @param array $body
     *
     * @return TransferInterface
     */
    private function transfer(array $body): TransferInterface
    {
        $transfer = $this->createStub(TransferInterface::class);
        $transfer->method('getBody')->willReturn($body);

        return $transfer;
    }
}
