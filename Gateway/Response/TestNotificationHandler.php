<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please email
 * to support@buckaroo.nl, so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this module to newer
 * versions in the future. If you wish to customize this module for your
 * needs please contact support@buckaroo.nl for more information.
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   https://tldrlegal.com/license/mit-license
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
