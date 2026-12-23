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

namespace Buckaroo\Magento2\Model\Validator;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Confirms a form push that reports a payment against the transaction status at Buckaroo
 */
class PushStatusConfirmation
{
    private const STATUS_SUCCESS = 190;

    /**
     * @var BuckarooAdapter
     */
    private BuckarooAdapter $adapter;

    /**
     * @var BuckarooLoggerInterface
     */
    private BuckarooLoggerInterface $logger;

    /**
     * @param BuckarooAdapter         $adapter
     * @param BuckarooLoggerInterface $logger
     */
    public function __construct(
        BuckarooAdapter $adapter,
        BuckarooLoggerInterface $logger
    ) {
        $this->adapter = $adapter;
        $this->logger = $logger;
    }

    /**
     * Whether the push may be processed for this order
     *
     * Only form pushes that report a successful payment are looked up. Buckaroo must report the
     * payment as paid, for the same invoice, amount and currency. When the lookup fails the push is
     * refused, so Buckaroo sends it again later.
     *
     * @param OrderInterface       $order
     * @param PushRequestInterface $request
     *
     * @return bool
     */
    public function confirms(OrderInterface $order, PushRequestInterface $request): bool
    {
        if (!$request instanceof HttppostPushRequest) {
            return true;
        }

        // Pushes without a status code (Credit Management invoice pushes) report no payment.
        if (!array_key_exists('brq_statuscode', $request->getData())) {
            return true;
        }

        $statusCode = $request->getStatusCode();
        if ($statusCode === null) {
            return $this->refuse($order, 'status code is not a number');
        }

        // Every push about a payment is processed with the same key, whatever its status
        $transactionKey = $this->paymentKey($request);
        if ($transactionKey !== '') {
            $request->setTransactions($transactionKey);
        }

        if ((int)$statusCode !== self::STATUS_SUCCESS || !empty($request->getAmountCredit())) {
            return true;
        }

        if ($transactionKey === '') {
            // Data request pushes (Klarna reservations) have no transaction to look up.
            if (!empty($request->getDatarequest())) {
                return true;
            }

            return $this->refuse($order, 'no transaction key');
        }

        return $this->confirmsTransaction($order, $request, $transactionKey);
    }

    /**
     * The transaction key of the payment the push reports
     *
     * A push can name several transactions (e.g. a PayPerEmail payment names the invitation and
     * the payment); the last one is the payment.
     *
     * @param PushRequestInterface $request
     *
     * @return string
     */
    private function paymentKey(PushRequestInterface $request): string
    {
        $keys = array_filter(
            array_map('trim', explode(',', (string)$request->getTransactions())),
            static fn (string $key): bool => $key !== ''
        );

        return (string)end($keys);
    }

    /**
     * Whether Buckaroo confirms the payment the push reports
     *
     * @param OrderInterface       $order
     * @param PushRequestInterface $request
     * @param string               $transactionKey
     *
     * @return bool
     */
    private function confirmsTransaction(
        OrderInterface $order,
        PushRequestInterface $request,
        string $transactionKey
    ): bool {
        $payment = $order->getPayment();
        try {
            $status = $this->adapter->getTransactionStatus(
                str_replace('buckaroo_magento2_', '', (string)$payment->getMethod()),
                (int)$order->getStoreId(),
                $transactionKey,
                $this->wasTest($payment)
            );
        } catch (\Throwable $exception) {
            return $this->refuse($order, 'status lookup failed: ' . $exception->getMessage());
        }

        $mismatch = $this->mismatch($status, $request);
        if ($mismatch !== null) {
            return $this->refuse($order, $mismatch);
        }

        return true;
    }

    /**
     * Why Buckaroo's status does not confirm the push
     *
     * Null when Buckaroo reports the transaction as paid, for the invoice, amount and currency of the push.
     *
     * @param TransactionResponse  $status
     * @param PushRequestInterface $request
     *
     * @return string|null
     */
    private function mismatch(TransactionResponse $status, PushRequestInterface $request): ?string
    {
        if ($status->getStatusCode() !== self::STATUS_SUCCESS) {
            return 'Buckaroo status ' . $status->getStatusCode();
        }

        if (strcasecmp($status->getInvoice(), (string)$request->getInvoiceNumber()) !== 0
            || strcasecmp($status->getCurrency(), (string)$request->getCurrency()) !== 0
            || !$this->sameAmount($status->getAmount(), (string)$request->getAmount())
        ) {
            return 'invoice, amount or currency differ from Buckaroo';
        }

        return null;
    }

    /**
     * Whether the payment was made in test mode; null when this is not stored
     *
     * @param InfoInterface $payment
     *
     * @return bool|null
     */
    private function wasTest(InfoInterface $payment): ?bool
    {
        $stored = $payment->getAdditionalInformation(AddInTestModeMessage::PAYMENT_IN_TEST_MODE);

        return is_bool($stored) ? $stored : null;
    }

    /**
     * Compare two amounts to the cent
     *
     * @param string $first
     * @param string $second
     *
     * @return bool
     */
    private function sameAmount(string $first, string $second): bool
    {
        if (!is_numeric($first) || !is_numeric($second)) {
            return false;
        }

        return (int)round((float)$first * 100) === (int)round((float)$second * 100);
    }

    /**
     * Log why a push was refused
     *
     * @param OrderInterface $order
     * @param string         $reason
     *
     * @return bool
     */
    private function refuse(OrderInterface $order, string $reason): bool
    {
        $this->logger->addDebug(sprintf(
            '[PUSH] | [Validator] | [%s:%s] - Push not confirmed by Buckaroo | order: %s | reason: %s',
            __METHOD__,
            __LINE__,
            (string)$order->getIncrementId(),
            $reason
        ));

        return false;
    }
}
