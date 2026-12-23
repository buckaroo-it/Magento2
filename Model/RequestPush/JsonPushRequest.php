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

namespace Buckaroo\Magento2\Model\RequestPush;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Model\Push\PushTransactionType;
use Buckaroo\Magento2\Model\Validator\PushSDK as Validator;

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
class JsonPushRequest extends AbstractPushRequest implements PushRequestInterface
{
    /**
     * @var Validator $validator
     */
    private $validator;

    /**
     * @param array     $requestData
     * @param Validator $validator
     *
     * @throws Exception
     */
    public function __construct(array $requestData, Validator $validator)
    {
        $this->originalRequest = $requestData;
        if (isset($requestData['Transaction'])) {
            $this->request = $requestData['Transaction'];
        } elseif (isset($requestData['DataRequest'])) {
            $this->request = $requestData['DataRequest'];
        } else {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new Exception(__('Json request could not be processed, please use httppost'));
        }
        $this->validator = $validator;
    }

    /**
     * @inheritdoc
     */
    public function validate($store = null): bool
    {
        return $this->validator->validate($this->getData(), $store);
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
            $propertyName = ucfirst($name);
            if (isset($this->request[$propertyName])) {
                $result = $this->request[$propertyName];
            } elseif (stripos($name, 'service') === 0) {
                $result = $this->readServiceParameter(substr($name, strlen('service')));
            } elseif (strcasecmp($name, 'relatedtransactionpartialpayment') === 0) {
                $result = $this->readPartialPaymentKey();
            }
        }
        return $result;
    }

    /**
     * Value of a service parameter, addressed as in an HTTP POST push.
     *
     * An HTTP POST push sends brq_SERVICE_klarnakp_CaptureId, read through
     * getServiceKlarnakpCaptureid(). A JSON push nests the same value under
     * Services[Name=KlarnaKp].Parameters[Name=CaptureId], so the getter is matched against the
     * service and parameter names together.
     *
     * @param string $serviceAndParameter e.g. "KlarnakpCaptureid"
     *
     * @return string|null
     */
    private function readServiceParameter(string $serviceAndParameter): ?string
    {
        if ($serviceAndParameter === '' || !is_array($this->request['Services'] ?? null)) {
            return null;
        }

        foreach ($this->request['Services'] as $service) {
            $value = is_array($service) ? $this->findServiceParameter($service, $serviceAndParameter) : null;
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Value of the parameter of one service whose service and parameter names match.
     *
     * @param array  $service
     * @param string $serviceAndParameter
     *
     * @return string|null
     */
    private function findServiceParameter(array $service, string $serviceAndParameter): ?string
    {
        if (!isset($service['Name']) || !is_array($service['Parameters'] ?? null)) {
            return null;
        }

        foreach ($service['Parameters'] as $parameter) {
            if (isset($parameter['Name'], $parameter['Value'])
                && strcasecmp($service['Name'] . $parameter['Name'], $serviceAndParameter) === 0
            ) {
                return (string)$parameter['Value'];
            }
        }

        return null;
    }

    /**
     * Key of the split payment this transaction is a part of.
     *
     * An HTTP POST push sends it as brq_relatedtransaction_partialpayment, a JSON push as
     * RelatedTransactions[RelationType=partialpayment].RelatedTransactionKey.
     *
     * Only this relation is read: the refund handling treats a JSON push without a refund relation
     * as the answer to a refund made in Magento.
     *
     * @return string|null
     */
    private function readPartialPaymentKey(): ?string
    {
        // The group transaction holds the parts, it is not a part itself.
        if ($this->getTransactionType() === PushTransactionType::BUCK_PUSH_GROUPTRANSACTION_TYPE
            || !is_array($this->request['RelatedTransactions'] ?? null)
        ) {
            return null;
        }

        foreach ($this->request['RelatedTransactions'] as $related) {
            if (isset($related['RelationType'], $related['RelatedTransactionKey'])
                && strcasecmp((string)$related['RelationType'], 'partialpayment') === 0
            ) {
                return (string)$related['RelatedTransactionKey'];
            }
        }

        return null;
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
    public function getAmountDebit()
    {
        return $this->getAmount();
    }

    /**
     * @inheritdoc
     */
    public function getAmount()
    {
        return $this->request["AmountDebit"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getCurrency(): ?string
    {
        return $this->request["Currency"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getCustomerName(): ?string
    {
        return $this->request["CustomerName"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): ?string
    {
        return $this->request["Description"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getInvoiceNumber(): ?string
    {
        return $this->request["Invoice"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getMutationType(): ?string
    {
        $mutationType = $this->request["MutationType"] ?? null;

        // Convert integer mutation type to string equivalent for compatibility
        if (is_int($mutationType)) {
            switch ($mutationType) {
                case 1:
                    return 'Collecting';
                case 2:
                    return 'Processing';
                default:
                    return (string)$mutationType;
            }
        }

        return $mutationType;
    }

    /**
     * @inheritdoc
     */
    public function getOrderNumber(): ?string
    {
        return $this->request["Order"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getPayment(): ?string
    {
        return $this->request["PaymentKey"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getStatusCode(): ?string
    {
        return isset($this->request["Status"]["Code"]["Code"])
            ? (string)$this->request["Status"]["Code"]["Code"]
            : null;
    }

    /**
     * @inheritdoc
     */
    public function getStatusCodeDetail(): ?string
    {
        return $this->request["Status"]["SubCode"]["Code"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getStatusMessage(): ?string
    {
        return $this->request["Status"]["SubCode"]["Description"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getTransactionMethod(): ?string
    {
        return $this->request["ServiceCode"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getTransactionType(): ?string
    {
        return $this->request["TransactionType"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getDatarequest(): ?string
    {
        return $this->request['Datarequest'] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getTransactions(): ?string
    {
        return $this->request["Key"] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function getAdditionalInformation(string $propertyName): ?string
    {
        if (isset($this->request['AdditionalParameters']['List'])
            && is_array($this->request['AdditionalParameters']['List'])) {
            foreach ($this->request['AdditionalParameters']['List'] as $parameter) {
                if (isset($parameter['Name']) && $parameter['Name'] == $propertyName) {
                    return $parameter['Value'] ?? null;
                }
            }
        }

        return null;
    }

    /**
     * @inheritdoc
     */
    public function isTest(): bool
    {
        return filter_var($this->request["IsTest"] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @inheritdoc
     */
    public function setTransactions($transactions)
    {
        $this->request['Key'] = $transactions;
    }

    /**
     * @inheritdoc
     */
    public function setAmount($amount): void
    {
        $this->request['AmountDebit'] = $amount;
    }
}
