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

namespace Buckaroo\Magento2\Gateway\Http\Client;

use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Transaction\Response\TransactionResponse;

/**
 * Sends a Pay, or a PayWithToken when the request carries a Hosted Fields session
 *
 * The Buckaroo SDK only implements PayWithToken on its credit card method, which takes the
 * service name from the request ("name"). A Hosted Fields payment of another card service, such
 * as Bancontact, is therefore sent through that SDK method; the payment method keeps its own
 * configuration.
 */
class TransactionPayOrPayWithToken extends DefaultTransaction
{
    public const TOKEN_SDK_METHOD = 'creditcard';

    /**
     * @inheritdoc
     */
    protected function process(string $paymentMethod, array $data): TransactionResponse
    {
        $action = $this->getRequestAction($data);

        if ($action === TransactionType::PAY_WITH_TOKEN) {
            $data[BuckarooAdapter::SDK_METHOD_KEY] = self::TOKEN_SDK_METHOD;
        }

        return $this->adapter->execute($action, $paymentMethod, $data);
    }

    /**
     * @inheritdoc
     */
    protected function getRequestAction(array $data): string
    {
        if (isset($data['sessionId']) && is_string($data['sessionId']) && $data['sessionId'] !== '') {
            return TransactionType::PAY_WITH_TOKEN;
        }

        return parent::getRequestAction($data);
    }
}
