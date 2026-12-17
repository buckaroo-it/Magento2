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

use Buckaroo\Transaction\Response\TransactionResponse;

/**
 * Pays with a Hosted Fields session when the request carries one, otherwise with the configured action
 *
 * The Buckaroo SDK only offers PayWithToken on its credit card method, which sends the service named in the
 * request ("name"). A Hosted Fields session of another card service, such as Bancontact, is therefore sent
 * through that SDK method, while the account and mode settings of the order's own payment method still apply.
 */
class TransactionPayOrPayWithToken extends DefaultTransaction
{
    public const SESSION_ID = 'sessionId';

    private const TOKEN_SDK_METHOD = 'creditcard';

    /**
     * @inheritdoc
     */
    protected function process(string $paymentMethod, array $data): TransactionResponse
    {
        if (!$this->hasSession($data)) {
            return parent::process($paymentMethod, $data);
        }

        return $this->adapter->execute(TransactionType::PAY_WITH_TOKEN, $paymentMethod, $data, self::TOKEN_SDK_METHOD);
    }

    /**
     * @inheritdoc
     */
    protected function getRequestAction(array $data): string
    {
        return $this->hasSession($data) ? TransactionType::PAY_WITH_TOKEN : parent::getRequestAction($data);
    }

    /**
     * Whether the request pays with a Hosted Fields session
     *
     * @param array $data
     *
     * @return bool
     */
    private function hasSession(array $data): bool
    {
        return isset($data[self::SESSION_ID]) && $data[self::SESSION_ID] !== '';
    }
}
