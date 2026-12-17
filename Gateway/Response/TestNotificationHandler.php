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

namespace Buckaroo\Magento2\Gateway\Response;

use Buckaroo\Magento2\Gateway\Helper\SubjectReader;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Payment\Gateway\Response\HandlerInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;

class TestNotificationHandler implements HandlerInterface
{
    /**
     * Store the environment (test or live) of the transaction on the payment, and flag a test mode transaction.
     *
     * @param array $handlingSubject
     * @param array $response
     * @return void
     */
    public function handle(array $handlingSubject, array $response)
    {
        $paymentDO = SubjectReader::readPayment($handlingSubject);
        /** @var OrderPaymentInterface $payment */
        $payment = $paymentDO->getPayment();

        /** @var TransactionResponse $transaction */
        $transactionResponse = SubjectReader::readTransactionResponse($response);

        $isTest = $transactionResponse->get('IsTest');
        if ($isTest === null) {
            return;
        }

        $isTest = filter_var($isTest, FILTER_VALIDATE_BOOLEAN);
        $payment->setAdditionalInformation(
            TransactionMode::ORDER_TRANSACTION_MODE,
            $isTest ? TransactionMode::MODE_TEST : TransactionMode::MODE_LIVE
        );

        if ($isTest) {
            $payment->setAdditionalInformation(AddInTestModeMessage::PAYMENT_IN_TEST_MODE, true);
        }
    }
}
