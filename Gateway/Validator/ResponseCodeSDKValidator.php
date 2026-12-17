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

namespace Buckaroo\Magento2\Gateway\Validator;

use Buckaroo\Magento2\Gateway\Helper\GatewayFailureDescription;
use Buckaroo\Magento2\Gateway\Helper\SubjectReader;
use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Model\Method\BuckarooAdapter;
use Buckaroo\Magento2\Model\Transaction\Status\Response;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Payment\Gateway\Validator\AbstractValidator;
use Magento\Payment\Gateway\Validator\ResultInterface;
use Magento\Payment\Gateway\Validator\ResultInterfaceFactory;
use Psr\Log\LoggerInterface;

class ResponseCodeSDKValidator extends AbstractValidator implements ResetAfterRequestInterface
{
    /**
     * @var Data $helper
     */
    protected $helper;

    /**
     * @var TransactionResponse
     */
    protected $transaction;

    /**
     * @var Http
     */
    protected $request;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Whether this request turned the void request off after a failed Klarna payment
     *
     * @var bool
     */
    private bool $voidRequestDisabled = false;

    /**
     * @param Data                   $helper
     * @param Http                   $request
     * @param ResultInterfaceFactory $resultFactory
     * @param LoggerInterface        $logger
     */
    public function __construct(
        Data $helper,
        Http $request,
        ResultInterfaceFactory $resultFactory,
        LoggerInterface $logger
    ) {
        parent::__construct($resultFactory);
        $this->helper = $helper;
        $this->request = $request;
        $this->logger = $logger;
    }

    /**
     * Performs validation of result code
     *
     * @param array $validationSubject
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     *
     * @throws LocalizedException
     *
     * @return ResultInterface
     */
    public function validate(array $validationSubject): ResultInterface
    {
        // Skip validation if refund was already completed via group transactions
        if (isset($validationSubject['response']['group_transaction_refund_complete'])
            && $validationSubject['response']['group_transaction_refund_complete'] === true
        ) {
            return $this->createResult(true, [__('Refund completed via group transactions')]);
        }

        $response = $validationSubject['response']['object'] ?? null;

        if (!$response instanceof TransactionResponse) {
            return $this->createResult(false, [__('Data must be an instance of "TransactionResponse"')]);
        }

        $this->transaction = $response;
        $statusCode = $this->getStatusCode();

        if ($statusCode === null) {
            return $this->handleMissingStatusCode($validationSubject);
        }

        if ($this->isSuccessStatusCode($statusCode)) {
            return $this->createResult(true, [__('Transaction Success')], [$statusCode]);
        } elseif ($this->isFailedStatusCode($statusCode)) {
            return $this->handleFailureStatusCode($validationSubject, $statusCode);
        }

        return $this->createResult(false, [__('Invalid Buckaroo status code received: %1.', $statusCode)], [$statusCode]);
    }

    /**
     * Fail the payment when the gateway response carries no status code
     *
     * Buckaroo can answer without a Status block, e.g. when the request itself is rejected.
     * Without a status the outcome cannot be judged, so the payment fails with the gateway's
     * error when it gives one, or the standard decline message, and logs the response identifiers.
     *
     * @param array $validationSubject
     *
     * @throws LocalizedException
     *
     * @return ResultInterface
     */
    private function handleMissingStatusCode(array $validationSubject): ResultInterface
    {
        $message = trim((string)$this->transaction->getSomeError());

        $this->logger->critical(sprintf(
            'Buckaroo gateway response has no status code. '
            . 'sub_code: %s, error: "%s", transaction_key: %s, invoice: %s',
            (string)$this->transaction->getSubStatusCode(),
            $message,
            (string)($this->transaction['Key'] ?? ''),
            (string)($this->transaction['Invoice'] ?? '')
        ));

        if (GatewayFailureDescription::isUninformative($message)) {
            $message = '';
        }

        $this->disableKlarnaVoidRequest($validationSubject);

        return $this->createResult(false, [__($message)]);
    }

    /**
     * Get Buckaroo status code
     *
     * @return int|null
     */
    public function getStatusCode(): ?int
    {
        $statusCode = $this->transaction->getStatusCode();

        if ((!isset($statusCode) || $statusCode == null) && $this->transaction->isCanceled()) {
            $statusCode = Response::STATUSCODE_SUCCESS;
        }

        if ((!isset($statusCode) || $statusCode == null)
            && $this->request->getParam('cancel')
        ) {
            $statusCode = Response::STATUSCODE_CANCELLED_BY_USER;
        }

        return $statusCode;
    }

    /**
     * Check if status code indicates success
     *
     * @param int $statusCode
     * @return bool
     */
    private function isSuccessStatusCode(int $statusCode): bool
    {
        return in_array($statusCode, [
            Response::STATUSCODE_SUCCESS,
            Response::STATUSCODE_PENDING_PROCESSING,
            Response::STATUSCODE_WAITING_ON_USER_INPUT,
            Response::STATUSCODE_WAITING_ON_CONSUMER,
            Response::STATUSCODE_PAYMENT_ON_HOLD,
        ]);
    }

    /**
     * Check if status code indicates failure
     *
     * @param int $statusCode
     * @return bool
     */
    private function isFailedStatusCode(int $statusCode): bool
    {
        return in_array($statusCode, [
            Response::ORDER_FAILED,
            Response::STATUSCODE_VALIDATION_FAILURE,
            Response::STATUSCODE_TECHNICAL_ERROR,
            Response::STATUSCODE_FAILED,
            Response::STATUSCODE_REJECTED,
            Response::STATUSCODE_CANCELLED_BY_USER,
            Response::STATUSCODE_CANCELLED_BY_MERCHANT,
        ]);
    }

    /**
     * Handle failure status code and create error result
     *
     * @param array $validationSubject
     * @param ?int  $statusCode
     * @throws LocalizedException
     * @return ResultInterface
     */
    private function handleFailureStatusCode(array $validationSubject, ?int $statusCode): ResultInterface
    {
        $this->disableKlarnaVoidRequest($validationSubject);

        $message = trim((string)$this->transaction->getSomeError());

        if ($statusCode === 690
            && strpos($message, "deliveryCustomer.address.countryCode") !== false
        ) {
            $message = "Pay rejected: It is not allowed to specify another country " .
                "for the invoice and delivery address for Afterpay transactions.";
        } elseif (GatewayFailureDescription::isUninformative($message)) {
            // Plaza can decline with a description that carries no reason, e.g. SubCode
            // S996 "An error occurred while processing the transaction: .". Hand an empty
            // description to the gateway command so the shopper gets the standard decline
            // message, and log the raw response so support can still diagnose the decline.
            $this->logRejectionWithoutReason($message);
            $message = '';
        }

        $fraudMessage = $this->getFailureMessageOnFraud();
        if ($fraudMessage !== null) {
            $message = $fraudMessage;
        }

        return $this->createResult(false, [__($message)], [$statusCode]);
    }

    /**
     * A failed Klarna payment must not send a void request for it
     *
     * @param array $validationSubject
     *
     * @return void
     */
    private function disableKlarnaVoidRequest(array $validationSubject): void
    {
        $payment = SubjectReader::readPayment($validationSubject)->getPayment();
        $methodInstanceClass = $payment->getMethodInstance();
        if (in_array($methodInstanceClass->getCode(), [
            'buckaroo_magento2_klarnakp',
            'buckaroo_magento2_klarna',
        ])) {
            $methodInstanceClass::$requestOnVoid = false;
            $this->voidRequestDisabled = true;
        }
    }

    /**
     * Forget the last response and turn the void request back on for the next request
     *
     * The GraphQL Application Server keeps this validator and the static flag between requests.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->transaction = null;
        if ($this->voidRequestDisabled) {
            BuckarooAdapter::$requestOnVoid = true;
            $this->voidRequestDisabled = false;
        }
    }

    /**
     * Record a decline the gateway gave no reason for, so support can still trace it.
     *
     * @param string $rawDescription
     *
     * @return void
     */
    private function logRejectionWithoutReason(string $rawDescription): void
    {
        $this->logger->critical(sprintf(
            'Buckaroo gateway declined the transaction without a failure reason. '
            . 'status_code: %s, sub_code: %s, raw_description: "%s", transaction_key: %s, invoice: %s',
            (string)$this->transaction->getStatusCode(),
            (string)$this->transaction->getSubStatusCode(),
            $rawDescription,
            (string)($this->transaction['Key'] ?? ''),
            (string)($this->transaction['Invoice'] ?? '')
        ));
    }

    /**
     * Get failure message for fraud cases
     *
     * @return string|null
     */
    public function getFailureMessageOnFraud(): ?string
    {
        if ($this->transaction->getSubStatusCode() == 'S103') {
            return 'An anti-fraud rule has blocked this transaction automatically. Please contact the webshop.';
        }

        return null;
    }
}
