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

namespace Buckaroo\Magento2\Model\Validator;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Checks that a push or return belongs to the same environment (test or live) as the order's transaction
 */
class TransactionMode
{
    /**
     * Payment additional information key holding the environment of the order's transaction
     */
    public const ORDER_TRANSACTION_MODE = 'buckaroo_transaction_mode';

    public const MODE_TEST = 'test';
    public const MODE_LIVE = 'live';

    /**
     * Whether the request may be applied to the order
     *
     * Only a test request for an order whose transaction ran live is refused. Orders placed before the
     * environment was stored, and test orders, accept every request as before.
     *
     * @param OrderInterface       $order
     * @param PushRequestInterface $request
     *
     * @return bool
     */
    public function matchesOrder(OrderInterface $order, PushRequestInterface $request): bool
    {
        $payment = $order->getPayment();
        if ($payment === null) {
            return true;
        }

        if ($payment->getAdditionalInformation(self::ORDER_TRANSACTION_MODE) !== self::MODE_LIVE) {
            return true;
        }

        return !$request->isTest();
    }

    /**
     * Whether the transaction of the payment ran in test mode, or null when that was not recorded
     *
     * The stored environment comes first. Orders placed before it was stored only carry the test mode flag,
     * which was written for test transactions alone.
     *
     * @param InfoInterface $payment
     *
     * @return bool|null
     */
    public function wasTest(InfoInterface $payment): ?bool
    {
        $mode = $payment->getAdditionalInformation(self::ORDER_TRANSACTION_MODE);
        if ($mode === self::MODE_TEST) {
            return true;
        }
        if ($mode === self::MODE_LIVE) {
            return false;
        }

        return $payment->getAdditionalInformation(AddInTestModeMessage::PAYMENT_IN_TEST_MODE) === true ? true : null;
    }
}
