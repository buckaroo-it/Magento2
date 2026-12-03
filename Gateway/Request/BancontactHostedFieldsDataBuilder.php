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
use Buckaroo\Magento2\Gateway\Http\Client\TransactionPayOrPayWithToken;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Mrcash;
use Buckaroo\Magento2\Observer\DataAssignObserver;

/**
 * Pays a Bancontact order with the Hosted Fields session when the shopper entered the card in the checkout
 *
 * Every other Bancontact payment (redirect or QR code) keeps the standard Pay request.
 */
class BancontactHostedFieldsDataBuilder extends AbstractDataBuilder
{
    /**
     * Checkout mode the Bancontact renderer sends when the card was entered in the Hosted Fields
     */
    public const CHECKOUT_MODE_HOSTED_FIELDS = 'hosted_fields';

    /**
     * Buckaroo service a Bancontact Hosted Fields session is paid with
     */
    private const SERVICE_NAME = 'bancontactmrcash';

    /**
     * @var Mrcash
     */
    private Mrcash $mrcashConfig;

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

        $payment = $this->getPayment();
        $mode = $payment->getAdditionalInformation(DataAssignObserver::CLIENT_SIDE_MODE);

        if ($mode !== self::CHECKOUT_MODE_HOSTED_FIELDS
            || !$this->mrcashConfig->isHostedFieldsEnabled($this->getStoreId())
        ) {
            return ['saveToken' => true];
        }

        $sessionId = $payment->getAdditionalInformation(DataAssignObserver::CUSTOMER_ENCRYPTEDDATA);
        if (!is_string($sessionId) || $sessionId === '') {
            throw new Exception(__('An error occurred trying to send the Bancontact card data to Buckaroo.'));
        }

        return [
            'name' => self::SERVICE_NAME,
            TransactionPayOrPayWithToken::SESSION_ID => $sessionId,
        ];
    }
}
