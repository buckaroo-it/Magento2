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

namespace Buckaroo\Magento2\Gateway\Request\BasicParameter;

use Buckaroo\Magento2\Gateway\Helper\SubjectReader;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Payment\Gateway\Request\BuilderInterface;

/**
 * Store ID Data Builder
 * Extracts the order's store ID and original transaction mode (test/live)
 * This is needed for multi-store setups and post-transaction operations
 * to ensure they use the order's original store and environment
 */
class StoreIdDataBuilder implements BuilderInterface
{
    /**
     * @var TransactionMode
     */
    private TransactionMode $transactionMode;

    /**
     * @param TransactionMode|null $transactionMode
     */
    public function __construct(?TransactionMode $transactionMode = null)
    {
        $this->transactionMode = $transactionMode ?? new TransactionMode();
    }

    /**
     * @inheritdoc
     */
    public function build(array $buildSubject): array
    {
        $paymentDO = SubjectReader::readPayment($buildSubject);
        $payment = $paymentDO->getPayment();
        $order = $paymentDO->getOrder()->getOrder();

        // The original transaction mode (test/live), when it was recorded. Post-transaction operations
        // (refund/capture/cancel) use it to target the same environment as the original transaction
        $originalTransactionWasTest = $this->transactionMode->wasTest($payment);

        return [
            'orderStoreId' => (int)$order->getStoreId(),
            AddInTestModeMessage::PAYMENT_IN_TEST_MODE => $originalTransactionWasTest,
        ];
    }
}
