<?php

namespace Buckaroo\Magento2\Model\Data;

use Buckaroo\Magento2\Api\Data\BuckarooResponseDataInterface;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Framework\Api\AbstractSimpleObject;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class BuckarooResponseData extends AbstractSimpleObject implements BuckarooResponseDataInterface, ResetAfterRequestInterface
{
    /**
     * @var TransactionResponse
     */
    private $transactionResponse;

    /**
     * Get Buckaroo Response
     *
     * @return TransactionResponse|null
     */
    public function getResponse(): ?TransactionResponse
    {
        return $this->transactionResponse ?? null;
    }

    /**
     * Set Buckaroo Response
     *
     * @param TransactionResponse $transactionResponse
     *
     * @return $this
     */
    public function setResponse(TransactionResponse $transactionResponse): BuckarooResponseData
    {
        $this->transactionResponse = $transactionResponse;
        return $this;
    }

    /**
     * Forget the previous request's data (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->transactionResponse = null;
    }
}
