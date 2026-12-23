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

namespace Buckaroo\Magento2\Model\RequestPush;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Model\Validator\Push as ValidatorPush;

/**
 * @method getAmountCredit()
 * @method getRelatedtransactionRefund()
 * @method getInvoicekey()
 * @method getSchemekey()
 * @method getServiceCreditmanagement3Invoicekey()
 * @method getEventparametersStatuscode()
 * @method getEventparametersTransactionstatuscode()
 * @method getIspaid()
 * @method getInvoicestatuscode()
 * @method getRelatedtransactionPartialpayment()
 */
class HttppostPushRequest extends AbstractPushRequest implements PushRequestInterface
{
    /**
     * @var ValidatorPush $validator
     */
    private $validator;

    /**
     * @param array         $requestData
     * @param ValidatorPush $validator
     */
    public function __construct(array $requestData, ValidatorPush $validator)
    {
        $this->originalRequest = $requestData;
        /** Magento may add the SID session parameter, depending on the store configuration.
         * We don't need or want to use this parameter, so remove it from the retrieved post data. */
        unset($requestData['SID']);
        // Read each value as it was signed: the signature covers the decoded value.
        $this->request = array_map(
            static function ($value) {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction -- same decoding as the signature check
                return is_string($value) ? html_entity_decode($value) : $value;
            },
            array_change_key_case($requestData)
        );
        $this->validator = $validator;
    }

    /**
     * @inheritdoc
     */
    public function validate($store = null): bool
    {
        return $this->validator->validateSignature(
            $this->originalRequest,
            $this->request,
            $store
        );
    }

    /**
     * Retrieves the value of the specified property or method result.
     *
     * @param string $name
     *
     * @return mixed|null
     */
    public function get(string $name)
    {
        $result = null;

        if (method_exists($this, $name)) {
            $result = $this->$name();
        } elseif (property_exists($this, $name)) {
            $result = $this->$name;
        } else {
            $propertyName = 'brq_' . strtolower(preg_replace('~(?!^)(?=[A-Z])~', '_', $name));
            if (isset($this->request[$propertyName])) {
                $result = $this->request[$propertyName];
            }
        }
        return $result;
    }

    /**
     * Get entire request
     *
     * @return array
     */
    public function getData(): array
    {
        return $this->request;
    }

    /**
     * Get original request without keys modified
     *
     * @return array
     */
    public function getOriginalRequest()
    {
        return $this->originalRequest;
    }

    /**
     * @inheritdoc
     */
    public function getAmount()
    {
        return $this->request['brq_amount'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getAmountDebit()
    {
        return $this->request['brq_amountdebit'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getCurrency(): ?string
    {
        return $this->request['brq_currency'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getCustomerName(): ?string
    {
        return $this->request['brq_customer_name'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): ?string
    {
        return $this->request['brq_description'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getInvoiceNumber(): ?string
    {
        return $this->request['brq_invoicenumber'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getMutationType(): ?string
    {
        return $this->request['brq_mutationtype'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getOrderNumber(): ?string
    {
        return $this->request['brq_ordernumber'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getPayment(): ?string
    {
        return $this->request['brq_payment'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getStatusCode(): ?string
    {
        $value = $this->request['brq_statuscode'] ?? null;

        // A status code is a number; anything else is not a status Buckaroo sent.
        return is_string($value) && ctype_digit($value) ? $value : null;
    }

    /**
     * @inheritdoc
     */
    public function getStatusCodeDetail(): ?string
    {
        return $this->request['brq_statuscode_detail'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getStatusMessage(): ?string
    {
        return $this->request['brq_statusmessage'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getTransactionMethod(): ?string
    {
        return $this->request['brq_transaction_method'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getTransactionType(): ?string
    {
        return $this->request['brq_transaction_type'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getPaymentMethod(): ?string
    {
        return $this->request['brq_payment_method'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getDatarequest(): ?string
    {
        return $this->request['brq_datarequest'] ?? null;
    }

    /**
     * Get the related/parent data request key when provided by Buckaroo.
     *
     * @return string|null
     */
    public function getRelatedDatarequest(): ?string
    {
        return $this->request['brq_datarequest_'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getTransactions(): ?string
    {
        return $this->request['brq_transactions'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function isTest(): bool
    {
        return filter_var($this->request['brq_test'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @inheritdoc
     */
    public function setTransactions($transactions)
    {
        $this->request['brq_transactions'] = $transactions;
    }

    /**
     * @inheritdoc
     */
    public function setAmount($amount): void
    {
        $this->request['brq_amount'] = $amount;
    }
}
