<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please send an email
 * to support@buckaroo.nl so we can send you a copy immediately.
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

namespace Buckaroo\Magento2\Model\Validator;

use Buckaroo\Magento2\Gateway\Http\Client\Json;
use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Logging\Log;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Framework\Encryption\Encryptor;
use Magento\Sales\Model\Order;

/**
 * Confirms a form push that reports a payment against the transaction status at Buckaroo
 */
class PushStatusConfirmation
{
    private const STATUS_SUCCESS = 190;

    /** @var Json */
    private $client;

    /** @var Account */
    private $configProviderAccount;

    /** @var Encryptor */
    private $encryptor;

    /** @var Data */
    private $helper;

    /** @var Log */
    private $logging;

    /**
     * @param Json      $client
     * @param Account   $configProviderAccount
     * @param Encryptor $encryptor
     * @param Data      $helper
     * @param Log       $logging
     */
    public function __construct(
        Json $client,
        Account $configProviderAccount,
        Encryptor $encryptor,
        Data $helper,
        Log $logging
    ) {
        $this->client = $client;
        $this->configProviderAccount = $configProviderAccount;
        $this->encryptor = $encryptor;
        $this->helper = $helper;
        $this->logging = $logging;
    }

    /**
     * Whether the push may be processed for this order
     *
     * Only pushes that report a successful payment are looked up. Buckaroo must report the same
     * transaction as paid, for the same invoice, amount and currency. When the lookup fails the push
     * is refused, so Buckaroo sends it again later.
     *
     * @param Order $order
     * @param array $postData The push data with lower-cased keys
     *
     * @return bool
     */
    public function confirms(Order $order, array $postData): bool
    {
        // Pushes without a status code (Credit Management invoice pushes) report no payment.
        if (!array_key_exists('brq_statuscode', $postData)) {
            return true;
        }

        $statusCode = $postData['brq_statuscode'];
        if (!is_string($statusCode) || !ctype_digit($statusCode)) {
            return $this->refuse($order, 'status code is not a number');
        }

        if ((int) $statusCode !== self::STATUS_SUCCESS || !empty($postData['brq_amount_credit'])) {
            return true;
        }

        $transactionKey = (string) ($postData['brq_transactions'] ?? '');
        if ($transactionKey === '') {
            // Data request pushes (Klarna reservations) have no transaction to look up.
            if (!empty($postData['brq_datarequest'])) {
                return true;
            }

            return $this->refuse($order, 'no transaction key');
        }

        $status = $this->lookUp($order, $transactionKey);
        if (!is_array($status)) {
            return $this->refuse($order, 'status lookup failed');
        }

        return $this->matchesBuckaroo($order, $status, $postData);
    }

    /**
     * Ask Buckaroo for the status of the transaction, with the keys and mode of the order's store
     *
     * @param Order  $order
     * @param string $transactionKey
     *
     * @return array|false
     */
    private function lookUp(Order $order, string $transactionKey)
    {
        $store = $order->getStore();
        $payment = $order->getPayment();

        $storedTestMode = $payment->getAdditionalInformation(AddInTestModeMessage::PAYMENT_IN_TEST_MODE);
        $mode = is_bool($storedTestMode)
            ? ($storedTestMode ? Data::MODE_TEST : Data::MODE_LIVE)
            : $this->helper->getMode($payment->getMethod(), $store);

        try {
            $this->client->setSecretKey($this->encryptor->decrypt($this->configProviderAccount->getSecretKey($store)));
            $this->client->setWebsiteKey(
                $this->encryptor->decrypt($this->configProviderAccount->getMerchantKey($store))
            );

            return $this->client->doStatusRequest(rawurlencode($transactionKey), $mode);
        } catch (\Throwable $exception) {
            $this->logging->addDebug(__METHOD__ . '|' . $exception->getMessage());
            return false;
        }
    }

    /**
     * Whether Buckaroo reports the transaction as paid, for the invoice, amount and currency of the push
     *
     * @param Order $order
     * @param array $status
     * @param array $postData
     *
     * @return bool
     */
    private function matchesBuckaroo(Order $order, array $status, array $postData): bool
    {
        if ((int) ($status['Status']['Code']['Code'] ?? 0) !== self::STATUS_SUCCESS) {
            return $this->refuse($order, 'Buckaroo status ' . (string) ($status['Status']['Code']['Code'] ?? ''));
        }

        if (strcasecmp((string) ($status['Invoice'] ?? ''), (string) ($postData['brq_invoicenumber'] ?? '')) !== 0
            || strcasecmp((string) ($status['Currency'] ?? ''), (string) ($postData['brq_currency'] ?? '')) !== 0
            || !$this->sameAmount((string) ($status['AmountDebit'] ?? ''), (string) ($postData['brq_amount'] ?? ''))
        ) {
            return $this->refuse($order, 'invoice, amount or currency differ from Buckaroo');
        }

        return true;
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

        return (int) round((float) $first * 100) === (int) round((float) $second * 100);
    }

    /**
     * Log why a push was refused
     *
     * @param Order  $order
     * @param string $reason
     *
     * @return bool
     */
    private function refuse(Order $order, string $reason): bool
    {
        $this->logging->addDebug(sprintf(
            '%s|Push not confirmed by Buckaroo | order: %s | reason: %s',
            __METHOD__,
            (string) $order->getIncrementId(),
            $reason
        ));

        return false;
    }
}
