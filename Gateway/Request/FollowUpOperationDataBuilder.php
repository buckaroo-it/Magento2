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

use Buckaroo\Magento2\Service\TransactionOperationValidator;
use Magento\Payment\Gateway\Request\BuilderInterface;

/**
 * Marks a request as a follow-up on an existing transaction although its action is a new payment's
 *
 * The Klarna captures are sent with the pay action. With this marker they use the order's stored environment
 * and work when the method is disabled, like other captures (see TransactionOperationValidator).
 */
class FollowUpOperationDataBuilder implements BuilderInterface
{
    /**
     * @inheritdoc
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function build(array $buildSubject): array
    {
        return [TransactionOperationValidator::FOLLOW_UP_OPERATION => true];
    }
}
