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

namespace Buckaroo\Magento2\Gateway\Request;

use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Mrcash;
use Buckaroo\Magento2\Observer\DataAssignObserver;

/**
 * Pays a Bancontact order with the Hosted Fields session token, or keeps the standard Bancontact flow
 *
 * The token is only used when the shopper chose the card in the checkout and Hosted Fields are
 * enabled for the order's store; every other Bancontact order (redirect, QR code) stays as it was.
 */
class BancontactHostedFieldsDataBuilder extends AbstractDataBuilder
{
    /**
     * Buckaroo service the Hosted Fields session token is paid with
     */
    public const SERVICE_NAME = 'bancontactmrcash';

    /**
     * @var Mrcash
     */
    private $mrcashConfig;

    /**
     * @param Mrcash $mrcashConfig
     */
    public function __construct(Mrcash $mrcashConfig)
    {
        $this->mrcashConfig = $mrcashConfig;
    }

    /**
     * @inheritdoc
     *
     * @throws Exception
     */
    public function build(array $buildSubject): array
    {
        parent::initialize($buildSubject);

        $additionalInformation = (array)$this->getPayment()->getAdditionalInformation();
        $mode = $additionalInformation[DataAssignObserver::CLIENT_SIDE_MODE] ?? null;

        if ($mode !== Mrcash::CHECKOUT_MODE_HOSTED_FIELDS
            || !$this->mrcashConfig->isHostedFieldsEnabled($this->getStoreId())
        ) {
            return ['saveToken' => true];
        }

        $sessionId = $additionalInformation[DataAssignObserver::CUSTOMER_ENCRYPTEDDATA] ?? null;
        if (!is_string($sessionId) || trim($sessionId) === '') {
            throw new Exception(
                __('An error occurred trying to send the Bancontact card data to Buckaroo.')
            );
        }

        return [
            'name'      => self::SERVICE_NAME,
            'sessionId' => trim($sessionId),
        ];
    }
}
