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

use Buckaroo\Exceptions\TransferException as SdkTransferException;
use Buckaroo\Magento2\Exception\UnknownOutcomeException;
use Buckaroo\Magento2\Gateway\Http\Client\DefaultTransaction;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Buckaroo\Magento2\Gateway\Http\Client\TransactionType;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Magento2\Model\Adapter\TransportFailureClassifier;
use Buckaroo\Magento2\Service\Transaction\OutcomeResolver;
use Buckaroo\Magento2\Test\BaseTest;
use Buckaroo\Transaction\Response\TransactionResponse;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Model\Method\Logger as PaymentLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
#[AllowMockObjectsWithoutExpectations]
class DefaultTransactionTest extends BaseTest
{
    protected $instanceClass = DefaultTransaction::class;

    /**
     * @var LoggerInterface|MockObject
     */
    private $loggerMock;

    /**
     * @var PaymentLogger|MockObject
     */
    private $paymentLoggerMock;

    /**
     * @var BuckarooAdapter|MockObject
     */
    private $adapterMock;

    /**
     * @var TransactionResponse|Stub
     */
    private $transactionResponseMock;

    public function setUp(): void
    {
        parent::setUp();

        $this->loggerMock = $this->createMock(LoggerInterface::class);
        $this->paymentLoggerMock = $this->createMock(PaymentLogger::class);
        $this->adapterMock = $this->createMock(BuckarooAdapter::class);
        $this->transactionResponseMock = $this->createStub(TransactionResponse::class);
    }

    private function createClient(string $action = TransactionType::PAY): DefaultTransaction
    {
        return new DefaultTransaction(
            $this->loggerMock,
            $this->paymentLoggerMock,
            $this->adapterMock,
            $action
        );
    }

    /**
     * @param array $body
     *
     * @return TransferInterface|Stub
     */
    private function createTransfer(array $body)
    {
        $transfer = $this->createStub(TransferInterface::class);
        $transfer->method('getBody')->willReturn($body);

        return $transfer;
    }

    public function testPlaceRequestStripsPaymentMethodAndForwardsBodyToSdk(): void
    {
        $body = [
            'payment_method' => 'ideal',
            'currency'       => 'EUR',
            'amountDebit'    => 10.5,
            'invoice'        => '100000001',
        ];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->with(
                TransactionType::PAY,
                'ideal',
                [
                    'currency'    => 'EUR',
                    'amountDebit' => 10.5,
                    'invoice'     => '100000001',
                ]
            )
            ->willReturn($this->transactionResponseMock);

        $result = $this->createClient()->placeRequest($this->createTransfer($body));

        $this->assertSame(['object' => $this->transactionResponseMock], $result);
    }

    public function testPlaceRequestUsesConfiguredActionFromConstructor(): void
    {
        $body = [
            'payment_method' => 'creditcards',
            'amountDebit'    => 99.99,
        ];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->with(TransactionType::AUTHORIZE, 'creditcards', ['amountDebit' => 99.99])
            ->willReturn($this->transactionResponseMock);

        $result = $this->createClient(TransactionType::AUTHORIZE)
            ->placeRequest($this->createTransfer($body));

        $this->assertSame(['object' => $this->transactionResponseMock], $result);
    }

    public function testEncryptedCardDataForcesPayEncryptedAction(): void
    {
        $body = [
            'payment_method'    => 'creditcards',
            'encryptedCardData' => 'ENCRYPTED_BLOB',
            'amountDebit'       => 25.0,
        ];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->with(
                TransactionType::PAY_ENCRYPTED,
                'creditcards',
                [
                    'encryptedCardData' => 'ENCRYPTED_BLOB',
                    'amountDebit'       => 25.0,
                ]
            )
            ->willReturn($this->transactionResponseMock);

        $result = $this->createClient()->placeRequest($this->createTransfer($body));

        $this->assertSame(['object' => $this->transactionResponseMock], $result);
    }

    public function testEncryptedCardDataDoesNotChangeTheActionOfLaterRequests(): void
    {
        $actions = [];
        $this->adapterMock->method('execute')->willReturnCallback(
            function (string $action) use (&$actions) {
                $actions[] = $action;
                return $this->transactionResponseMock;
            }
        );

        $client = $this->createClient();
        $client->placeRequest($this->createTransfer(['payment_method' => 'mrcash', 'encryptedCardData' => 'BLOB']));
        $client->placeRequest($this->createTransfer(['payment_method' => 'ideal']));

        $this->assertSame([TransactionType::PAY_ENCRYPTED, TransactionType::PAY], $actions);
    }

    public function testPlaceRequestLogsRequestAndResponseViaPaymentLogger(): void
    {
        $body = [
            'payment_method' => 'ideal',
            'currency'       => 'EUR',
        ];

        $this->adapterMock->method('execute')->willReturn($this->transactionResponseMock);

        $this->paymentLoggerMock->expects($this->once())
            ->method('debug')
            ->with($this->callback(function (array $log) use ($body): bool {
                return $log['request'] === $body
                    && $log['client'] === DefaultTransaction::class
                    && array_key_exists('response', $log)
                    && is_array($log['response']);
            }));

        $this->createClient()->placeRequest($this->createTransfer($body));
    }

    public function testRefundBelowMinimumAmountSkipsSdkCall(): void
    {
        $body = [
            'payment_method' => 'giftcards',
            'amountCredit'   => 0.005,
        ];

        $this->adapterMock->expects($this->never())->method('execute');
        $this->paymentLoggerMock->expects($this->never())->method('debug');

        $this->loggerMock->expects($this->once())
            ->method('debug')
            ->with(
                'Skipping refund API call - amount already fully refunded via group transactions (giftcards/vouchers)'
            );

        $result = $this->createClient(TransactionType::REFUND)
            ->placeRequest($this->createTransfer($body));

        $this->assertSame(
            [
                'object'                            => [],
                'group_transaction_refund_complete' => true,
            ],
            $result
        );
    }

    public function testRefundAtMinimumAmountThresholdStillCallsSdk(): void
    {
        $body = [
            'payment_method' => 'giftcards',
            'amountCredit'   => 0.01,
        ];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->with(TransactionType::REFUND, 'giftcards', ['amountCredit' => 0.01])
            ->willReturn($this->transactionResponseMock);

        $result = $this->createClient(TransactionType::REFUND)
            ->placeRequest($this->createTransfer($body));

        $this->assertSame(['object' => $this->transactionResponseMock], $result);
    }

    public function testRefundWithoutAmountCreditIsNotSkipped(): void
    {
        $body = ['payment_method' => 'ideal'];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->with(TransactionType::REFUND, 'ideal', [])
            ->willReturn($this->transactionResponseMock);

        $result = $this->createClient(TransactionType::REFUND)
            ->placeRequest($this->createTransfer($body));

        $this->assertSame(['object' => $this->transactionResponseMock], $result);
    }

    public function testSdkExceptionIsWrappedInClientExceptionAndLogged(): void
    {
        $body = ['payment_method' => 'ideal', 'currency' => 'EUR'];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->willThrowException(new \Exception('SDK failure'));

        $this->loggerMock->expects($this->once())->method('critical');
        // The finally block must still log the request even when the SDK throws.
        $this->paymentLoggerMock->expects($this->once())->method('debug');

        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('SDK failure');

        $this->createClient()->placeRequest($this->createTransfer($body));
    }

    /**
     * @return array<string, array{0: \Buckaroo\Exceptions\BuckarooException}>
     */
    public static function sdkExceptionProvider(): array
    {
        return [
            'connection failure' => [new \Buckaroo\Exceptions\TransferException(
                'Transfer failed: cURL error 28: Operation timed out for https://testcheckout.buckaroo.nl/json/Transaction'
            )],
            'rejected credentials' => [new \Buckaroo\Exceptions\AuthenticationException(
                'Status code: 400 Message: Access is denied'
            )],
            'non-JSON response' => [new \Buckaroo\Exceptions\BuckarooApiException(
                'Status code: 502 Message: <html>Bad Gateway</html>'
            )],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sdkExceptionProvider')]
    public function testSdkExceptionShowsGenericMessageAndLogsTheDetails(
        \Buckaroo\Exceptions\BuckarooException $sdkException
    ): void {
        $this->adapterMock->method('execute')->willThrowException($sdkException);

        $this->loggerMock->expects($this->once())
            ->method('critical')
            ->with($sdkException->getMessage());

        try {
            $this->createClient()->placeRequest($this->createTransfer(['payment_method' => 'ideal']));
            $this->fail('Expected a ClientException');
        } catch (ClientException $e) {
            $this->assertSame(
                'Unfortunately an error occurred while processing your payment. Please try again. '
                . 'If this error persists, please choose a different payment method.',
                $e->getMessage()
            );
            $this->assertSame($sdkException, $e->getPrevious());
        }
    }

    public function testEmptyExceptionMessageFallsBackToGenericMessage(): void
    {
        $body = ['payment_method' => 'ideal'];

        $this->adapterMock->expects($this->once())
            ->method('execute')
            ->willThrowException(new \Exception(''));

        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('Sorry, but something went wrong');

        $this->createClient()->placeRequest($this->createTransfer($body));
    }

    /**
     * Client whose request reached Buckaroo but lost its answer, and whose lookup finds $resolved
     *
     * @param TransactionResponse|null $resolved
     * @param OutcomeResolver|null     $resolver Replaces the default resolver that returns $resolved
     *
     * @return DefaultTransaction
     */
    private function createClientWithLostAnswer(
        ?TransactionResponse $resolved,
        ?OutcomeResolver $resolver = null
    ): DefaultTransaction {
        $guzzle = new ConnectException(
            'cURL error 28: Operation timed out',
            new Request('POST', 'https://testcheckout.buckaroo.nl/json/Transaction'),
            null,
            ['errno' => 28, 'pretransfer_time' => 0.124, 'size_upload' => 572]
        );
        $this->adapterMock->method('execute')
            ->willThrowException(new SdkTransferException('Transfer failed: cURL error 28', 0, $guzzle));

        if ($resolver === null) {
            $resolver = $this->createMock(OutcomeResolver::class);
            $resolver->expects($this->once())->method('resolve')->willReturn($resolved);
        }

        return new DefaultTransaction(
            $this->loggerMock,
            $this->paymentLoggerMock,
            $this->adapterMock,
            TransactionType::PAY,
            $resolver,
            new TransportFailureClassifier()
        );
    }

    /**
     * @param array $data
     *
     * @return TransactionResponse
     */
    private function createSdkResponse(array $data): TransactionResponse
    {
        $response = $this->createStub(\Psr\Http\Message\ResponseInterface::class);

        return new TransactionResponse($response, $data);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function waitingForTheShopperProvider(): array
    {
        return [
            // As the status lookup reports a Hosted Fields card payment that waits for 3D Secure
            'card waiting for 3D Secure'     => [[
                'Code'    => ['Code' => 791, 'Description' => 'Pending processing'],
                'SubCode' => ['Code' => 'S002', 'Description' => 'An additional action is required: TestStatusRedirect'],
            ]],
            'pending input, action required' => [[
                'Code'    => ['Code' => 790, 'Description' => 'Pending input'],
                'SubCode' => ['Code' => 'S002', 'Description' => 'An additional action is required'],
            ]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('waitingForTheShopperProvider')]
    public function testFoundTransactionWaitingForTheShopperWithoutRedirectFailsThePayment(array $status): void
    {
        // Buckaroo's status lookup returns no RequiredAction: the 3D Secure redirect is gone with the lost answer
        $resolved = $this->createSdkResponse([
            'Key'    => 'FA376AF205ED452D973837B45A2AF4DD',
            'Status' => $status,
        ]);

        $this->loggerMock->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('FA376AF205ED452D973837B45A2AF4DD'));

        // The payment log keeps the transaction that was found, although the payment fails
        $this->paymentLoggerMock->expects($this->once())
            ->method('debug')
            ->with($this->callback(static fn (array $log): bool => $log['response'] === (array)$resolved));

        try {
            $this->createClientWithLostAnswer($resolved)
                ->placeRequest($this->createTransfer(['payment_method' => 'creditcards', 'invoice' => '000003536']));
            $this->fail('Expected a ClientException');
        } catch (UnknownOutcomeException $e) {
            $this->fail('Nothing was charged: the payment must fail, not wait for an unknown outcome');
        } catch (ClientException $e) {
            $this->assertSame(
                'Unfortunately an error occurred while processing your payment. Please try again. '
                . 'If this error persists, please choose a different payment method.',
                $e->getMessage()
            );
            $this->assertInstanceOf(SdkTransferException::class, $e->getPrevious());
        }
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function usableFoundTransactionProvider(): array
    {
        return [
            'paid'                       => [['Status' => ['Code' => ['Code' => 190]]]],
            'pending processing'         => [['Status' => ['Code' => ['Code' => 791]]]],
            'direct debit to bank'       => [['Status' => ['Code' => ['Code' => 791], 'SubCode' => ['Code' => 'C620']]]],
            // A direct debit is briefly 790 right after it is created, then collected without the shopper
            'just created, pending input' => [['Status' => ['Code' => ['Code' => 790]]]],
            'waiting with redirect'      => [[
                'Status'         => ['Code' => ['Code' => 790], 'SubCode' => ['Code' => 'S002']],
                'RequiredAction' => ['Name' => 'Redirect', 'RedirectURL' => 'https://testcheckout.buckaroo.nl/3ds'],
            ]],
            'S002 with redirect'         => [[
                'Status'         => ['Code' => ['Code' => 791], 'SubCode' => ['Code' => 'S002']],
                'RequiredAction' => ['Name' => 'Redirect', 'RedirectURL' => 'https://testcheckout.buckaroo.nl/3ds'],
            ]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('usableFoundTransactionProvider')]
    public function testFoundTransactionIsUsedAsTheAnswer(array $data): void
    {
        $resolved = $this->createSdkResponse($data + ['Key' => 'A3BA0DC8C5804107A01256E05E7FAAB4']);

        $this->loggerMock->expects($this->never())->method('warning');

        $result = $this->createClientWithLostAnswer($resolved)
            ->placeRequest($this->createTransfer(['payment_method' => 'sepadirectdebit']));

        $this->assertSame(['object' => $resolved], $result);
    }

    /**
     * @return array<string, array{0: bool|null, 1: bool|null, 2: bool|null}>
     */
    public static function lostAnswerEnvironmentProvider(): array
    {
        return [
            // A capture sent with the pay action follows the configuration, not the stored environment
            'request went live, stored test'  => [false, true, false],
            'request went to test, no flag'   => [true, null, true],
            'no request recorded, stored test' => [null, true, true],
            'nothing known'                   => [null, null, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lostAnswerEnvironmentProvider')]
    public function testLostAnswerIsLookedUpInTheEnvironmentTheRequestWentTo(
        ?bool $lastRequestWasTest,
        ?bool $storedTest,
        ?bool $expectedWasTest
    ): void {
        $this->adapterMock->method('lastRequestWasTest')->willReturn($lastRequestWasTest);
        $resolved = $this->createSdkResponse([
            'Key'    => 'A3BA0DC8C5804107A01256E05E7FAAB4',
            'Status' => ['Code' => ['Code' => 190]],
        ]);

        $resolver = $this->createMock(OutcomeResolver::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->identicalTo($expectedWasTest)
            )
            ->willReturn($resolved);

        $data = ['payment_method' => 'sepadirectdebit'];
        if ($storedTest !== null) {
            $data[AddInTestModeMessage::PAYMENT_IN_TEST_MODE] = $storedTest;
        }

        $result = $this->createClientWithLostAnswer($resolved, $resolver)->placeRequest($this->createTransfer($data));

        $this->assertSame(['object' => $resolved], $result);
    }

    /**
     * @return array<string, array{0: bool|null}>
     */
    public static function requestEnvironmentProvider(): array
    {
        return ['test' => [true], 'live' => [false], 'unknown' => [null]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requestEnvironmentProvider')]
    public function testUnknownOutcomeCarriesTheEnvironmentTheRequestWentTo(?bool $lastRequestWasTest): void
    {
        $this->adapterMock->method('lastRequestWasTest')->willReturn($lastRequestWasTest);

        try {
            $this->createClientWithLostAnswer(null)
                ->placeRequest($this->createTransfer(['payment_method' => 'applepay', 'invoice' => '000003523']));
            $this->fail('Expected an UnknownOutcomeException');
        } catch (UnknownOutcomeException $e) {
            $this->assertSame($lastRequestWasTest, $e->requestWasTest());
            $this->assertSame('000003523', $e->getInvoice());
        }
    }

    public function testLostAnswerWithoutFoundTransactionIsAnUnknownOutcome(): void
    {
        $this->expectException(UnknownOutcomeException::class);

        $this->createClientWithLostAnswer(null)
            ->placeRequest($this->createTransfer(['payment_method' => 'sepadirectdebit', 'invoice' => '000003523']));
    }
}
