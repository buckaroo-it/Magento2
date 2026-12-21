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

use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Logging\Log;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ValidatorInterface;
use Exception;
use Magento\Framework\Encryption\Encryptor;

class Push implements ValidatorInterface
{
    /**
     * Expected format of a field name.
     */
    private const SIGNED_NAME = '/^(?:brq|add|cust)_[^=]+$/i';

    /**
     * Field name prefixes.
     */
    private const FIELD_PREFIX = '/(?:brq|add|cust)_/i';

    /**
     * A field name followed by a value.
     */
    private const FIELD_PAIR = '/(?:brq|add|cust)_[^=]*=/i';

    /** @var Account $configProviderAccount */
    public $configProviderAccount;

    /** @var Data $helper */
    public $helper;

    /** @var Log $logging */
    public $logging;

    /** @var Encryptor $encryptor */
    private $encryptor;

    public $bpeResponseMessages = [
        190 => 'Success',
        490 => 'Payment failure',
        491 => 'Validation error',
        492 => 'Technical error',
        690 => 'Payment rejected',
        790 => 'Waiting for user input',
        791 => 'Waiting for processor',
        792 => 'Waiting on consumer action',
        793 => 'Payment on hold',
        890 => 'Cancelled by consumer',
        891 => 'Cancelled by merchant',
    ];

    /**
     * @param Data      $helper
     * @param Account   $configProviderAccount
     * @param Log       $logging
     * @param Encryptor $encryptor
     */
    public function __construct(
        Data $helper,
        Account $configProviderAccount,
        Log $logging,
        Encryptor $encryptor
    ) {
        $this->helper                   = $helper;
        $this->configProviderAccount    = $configProviderAccount;
        $this->logging                  = $logging;
        $this->encryptor                = $encryptor;
    }

    /**
     * @param $data
     *
     * @return bool
     */
    public function validate($data)
    {
        return true;
    }

    /**
     * Checks if the status code is returned by the bpe push and is valid.
     *
     * @param $code
     *
     * @return array
     */
    public function validateStatusCode($code)
    {
        if (null !== $this->helper->getStatusByValue($code)
            && isset($this->bpeResponseMessages[$code])
        ) {
            return [
                'message' => $this->bpeResponseMessages[$code],
                'status'  => $this->helper->getStatusByValue($code),
                'code'    => $code,
            ];
        } else {
            return [
                'message' => 'Onbekende responsecode: ' . $code,
                'status'  => 'BUCKAROO_MAGENTO2_STATUSCODE_NEUTRAL',
                'code'    => $code,
            ];
        }
    }

    /**
     * Generate/calculate the signature with the buckaroo config value and check if thats equal to the signature
     * received from the push
     *
     * @param array $originalPostData Raw request data, original key casing preserved
     * @param array $postData The same data with lower-cased keys
     * @param null|mixed $store
     *
     * @return bool
     * @throws Exception
     */
    public function validateSignature($originalPostData, $postData, $store = null)
    {
        if (!is_array($originalPostData) || !is_array($postData)) {
            return false;
        }

        // Consumers read keys case-insensitively. Reject ambiguous names before authenticating them.
        if (count(array_change_key_case($originalPostData, CASE_LOWER)) !== count($originalPostData)) {
            $this->logging->addDebug(__METHOD__ . '|Rejected: parameter names that differ only in case');
            return false;
        }

        $receivedSignature = $postData['brq_signature'] ?? null;
        if (!is_string($receivedSignature) || trim($receivedSignature) === '') {
            return false;
        }

        if (!$this->hasValidSignedFields($originalPostData) || !$this->isForConfiguredWebsite($postData, $store)) {
            $this->logging->addDebug(__METHOD__ . '|Rejected: reply fields do not have the expected format');
            return false;
        }

        if (trim((string) $this->encryptor->decrypt($this->configProviderAccount->getSecretKey($store))) === '') {
            return false;
        }

        return hash_equals($this->calculateSignature($originalPostData, $store), trim($receivedSignature));
    }

    /**
     * Checks that every signed field has the expected format
     *
     * @param array $postData Raw request data, original key casing preserved
     *
     * @return bool
     */
    private function hasValidSignedFields(array $postData): bool
    {
        foreach ($postData as $key => $value) {
            $key = (string) $key;
            if (strtolower($key) === 'brq_signature'
                || !in_array(strtolower(explode('_', $key)[0]), ['brq', 'add', 'cust'], true)
            ) {
                continue;
            }

            if (!is_string($value)
                || !preg_match(self::SIGNED_NAME, $key)
                || preg_match(self::FIELD_PREFIX, explode('_', $key, 2)[1] ?? '')
                || preg_match(self::FIELD_PAIR, $this->decodePushValue($key, $value))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The reply must belong to the configured website, when both are known
     *
     * @param array      $postData The request data with lower-cased keys
     * @param null|mixed $store
     *
     * @return bool
     */
    private function isForConfiguredWebsite(array $postData, $store): bool
    {
        $websiteKey = $postData['brq_websitekey'] ?? null;
        if ($websiteKey === null) {
            return true;
        }

        $encryptedKey = (string) $this->configProviderAccount->getMerchantKey($store);
        if ($encryptedKey === '') {
            return true;
        }

        $configuredKey = strtolower(trim((string) $this->encryptor->decrypt($encryptedKey)));

        return $configuredKey === '' || hash_equals($configuredKey, strtolower(trim((string) $websiteKey)));
    }

    /**
     * Determines the signature using array sorting and the SHA1 hash algorithm
     *
     * @param            $postData
     * @param null|mixed $store
     *
     * @return string
     * @throws Exception
     */
    public function calculateSignature($postData, $store = null)
    {
        ksort($postData, SORT_FLAG_CASE | SORT_STRING);

        // Sign every brq/add/cust parameter regardless of casing, keeping the original key names.
        $data = array_filter($postData, function ($key) {
            $key = strtolower((string) $key);

            return $key !== 'brq_signature'
                && in_array(explode('_', $key)[0], ['brq', 'add', 'cust'], true);
        }, ARRAY_FILTER_USE_KEY);

        $data = array_map(function ($value, $key) {
            return $key . '=' . $this->decodePushValue($key, $value);
        }, $data, array_keys($data));


        $digitalSignature = $this->encryptor->decrypt($this->configProviderAccount->getSecretKey($store));
        $signatureString = implode('', $data) . trim($digitalSignature);

        $signature = SHA1($signatureString);

        return $signature;
    }

    /**
     * Decode push value according to field type
     *
     * This method handles value decoding for signature calculation.
     * Different fields require different decoding strategies to match
     * how Buckaroo calculates the signature on their side.
     *
     * Fields in the whitelist are NOT decoded (kept as-is after PHP's POST decode).
     * Other fields are URL-decoded only (NOT HTML-decoded).
     *
     * @param string $brqKey   The parameter key (e.g., 'brq_service_paypal_address_line_1')
     * @param string $brqValue The parameter value
     *
     * @return string The decoded value
     */
    protected function decodePushValue($brqKey, $brqValue)
    {
        $brqValue = (string) $brqValue;

        $noDecodeFields = [
            'brq_customer_name',
            'brq_service_ideal_consumername',
            'brq_service_transfer_consumername',
            'brq_service_payconiq_payconiqandroidurl',
            'brq_service_payconiq_payconiqiosurl',
            'brq_service_payconiq_payconiqurl',
            'brq_service_payconiq_qrurl',
            'brq_service_masterpass_customerphonenumber',
            'brq_service_masterpass_shippingrecipientphonenumber',
            // PayPal fields - keep HTML entities intact
            'brq_service_paypal_payeremail',
            'brq_service_paypal_payerfirstname',
            'brq_service_paypal_payerlastname',
            'brq_service_paypal_customername',
            // Date/time fields
            'brq_invoicedate',
            'brq_duedate',
            'brq_previousstepdatetime',
            'brq_eventdatetime',
            // Transfer fields
            'brq_service_transfer_accountholdername',
            'brq_service_transfer_customeraccountname',
            // Customer billing fields
            'cust_customerbillingfirstname',
            'cust_customerbillinglastname',
            'cust_customerbillingemail',
            'cust_customerbillingstreet',
            'cust_customerbillingtelephone',
            'cust_customerbillinghousenumber',
            'cust_customerbillinghouseadditionalnumber',
            // Customer shipping fields
            'cust_customershippingfirstname',
            'cust_customershippinglastname',
            'cust_customershippingemail',
            'cust_customershippingstreet',
            'cust_customershippingtelephone',
            'cust_customershippinghousenumber',
            'cust_customershippinghouseadditionalnumber',
        ];

        // Check if this field is in the no-decode whitelist (case-insensitive)
        if (in_array(strtolower($brqKey), $noDecodeFields)) {
            return $brqValue;
        }

        return urldecode($brqValue);
    }
}
