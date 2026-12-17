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

namespace Buckaroo\Magento2\Test\Unit\Gateway\Response;

use Buckaroo\Magento2\Gateway\Response\TestNotificationHandler;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use PHPUnit\Framework\Attributes\DataProvider;

class TestNotificationHandlerTest extends AbstractResponseHandlerTest
{
    /**
     * @param mixed $isTest
     * @param array $expectedWrites
     */
    #[DataProvider('responseProvider')]
    public function testStoresTheTransactionEnvironment($isTest, array $expectedWrites): void
    {
        $this->transactionResponse->method('get')->with('IsTest')->willReturn($isTest);

        $writes = [];
        $this->orderPaymentMock->method('setAdditionalInformation')
            ->willReturnCallback(function ($key, $value) use (&$writes) {
                $writes[$key] = $value;
                return $this->orderPaymentMock;
            });

        (new TestNotificationHandler())->handle(
            ['payment' => $this->getPaymentDOMock()],
            $this->getTransactionResponse()
        );

        $this->assertSame($expectedWrites, $writes);
    }

    public static function responseProvider(): array
    {
        return [
            'test transaction' => [true, [
                TransactionMode::ORDER_TRANSACTION_MODE => TransactionMode::MODE_TEST,
                AddInTestModeMessage::PAYMENT_IN_TEST_MODE => true,
            ]],
            'live transaction' => [false, [
                TransactionMode::ORDER_TRANSACTION_MODE => TransactionMode::MODE_LIVE,
            ]],
            'test transaction as a string' => ['true', [
                TransactionMode::ORDER_TRANSACTION_MODE => TransactionMode::MODE_TEST,
                AddInTestModeMessage::PAYMENT_IN_TEST_MODE => true,
            ]],
            'live transaction as a string' => ['false', [
                TransactionMode::ORDER_TRANSACTION_MODE => TransactionMode::MODE_LIVE,
            ]],
            'no environment in the response' => [null, []],
        ];
    }
}
