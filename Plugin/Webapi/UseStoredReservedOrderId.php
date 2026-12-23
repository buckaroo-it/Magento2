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

namespace Buckaroo\Magento2\Plugin\Webapi;

use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;

/**
 * The reserved order number of a cart is set by the shop, not by a web API request.
 */
class UseStoredReservedOrderId
{
    /**
     * Leave the reserved order number out of a cart in the request; Magento then keeps the stored one
     *
     * REST, SOAP and asynchronous requests all convert their values here.
     *
     * @param ServiceInputProcessor $subject
     * @param mixed                 $result
     *
     * @return mixed
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterConvertValue(ServiceInputProcessor $subject, $result)
    {
        if ($result instanceof Quote) {
            $result->unsetData(CartInterface::KEY_RESERVED_ORDER_ID);
        }

        return $result;
    }
}
