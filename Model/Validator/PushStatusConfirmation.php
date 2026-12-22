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
use Buckaroo\Magento2\Helper\StoreId;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Transaction\Response\TransactionResponse;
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
     * @var TransactionMode
     */
    private TransactionMode $transactionMode;

    /**
     * @var BuckarooLoggerInterface
     */
    private BuckarooLoggerInterface $logger;

    /**
     * @param BuckarooAdapter         $adapter
     * @param TransactionMode         $transactionMode
     * @param BuckarooLoggerInterface $logger
     */
    public function __construct(
        BuckarooAdapter $adapter,
        TransactionMode $transactionMode,
        BuckarooLoggerInterface $logger
    ) {
        $this->adapter = $adapter;
        $this->transactionMode = $transactionMode;
        $this->logger = $logger;
    }

    /**
     * Whether the push may be processed for this order
     *
     * Only form pushes that report a successful payment are looked up. Buckaroo must report one of
     * the transactions the push names as paid, for the same invoice, amount and currency. When the
     * lookup fails the push is refused, so Buckaroo sends it again later.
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

        if ((int)$statusCode !== self::STATUS_SUCCESS || !empty($request->getAmountCredit())) {
            return true;
        }

        $transactionKeys = $this->transactionKeys($request);
        if ($transactionKeys === []) {
            // Data request pushes (Klarna reservations) have no transaction to look up.
            if (!empty($request->getDatarequest())) {
                return true;
            }

            return $this->refuse($order, 'no transaction key');
        }

        return $this->confirmsAnyTransaction($order, $request, $transactionKeys);
    }

    /**
     * The transaction keys the push names, the last one first
     *
     * A push can name several transactions (e.g. a PayPerEmail payment names the invitation and
     * the payment); the last one is the payment.
     *
     * @param PushRequestInterface $request
     *
     * @return string[]
     */
    private function transactionKeys(PushRequestInterface $request): array
    {
        $keys = array_filter(
            array_map('trim', explode(',', (string)$request->getTransactions())),
            static fn (string $key): bool => $key !== ''
        );

        return array_reverse($keys);
    }

    /**
     * Whether Buckaroo confirms any of the transactions the push names
     *
     * A push that names several transactions continues with the confirmed one as its transaction key.
     *
     * @param OrderInterface       $order
     * @param PushRequestInterface $request
     * @param string[]             $transactionKeys
     *
     * @return bool
     */
    private function confirmsAnyTransaction(
        OrderInterface $order,
        PushRequestInterface $request,
        array $transactionKeys
    ): bool {
        $payment = $order->getPayment();
        $failures = [];
        $mismatches = [];
        foreach ($transactionKeys as $transactionKey) {
            try {
                $status = $this->adapter->getTransactionStatus(
                    str_replace('buckaroo_magento2_', '', (string)$payment->getMethod()),
                    StoreId::normalize($order->getStoreId()),
                    $transactionKey,
                    $this->transactionMode->wasTest($payment)
                );
            } catch (\Throwable $exception) {
                $failures[] = $transactionKey . ': ' . $exception->getMessage();
                continue;
            }

            $mismatch = $this->mismatch($status, $request);
            if ($mismatch === null) {
                // The push is processed with the one transaction key that was confirmed.
                if (count($transactionKeys) > 1) {
                    $request->setTransactions($transactionKey);
                }

                return true;
            }
            $mismatches[] = $transactionKey . ': ' . $mismatch;
        }

        if ($mismatches === []) {
            return $this->refuse($order, 'status lookup failed: ' . implode('; ', $failures));
        }

        return $this->refuse($order, implode('; ', array_merge($mismatches, $failures)));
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
