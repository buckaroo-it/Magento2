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

namespace Buckaroo\Magento2\Test\Unit\Model\RequestPush;

use Buckaroo\Magento2\Model\RequestPush\JsonPushRequest;
use Buckaroo\Magento2\Model\Validator\PushSDK;
use PHPUnit\Framework\TestCase;

class JsonPushPartialPaymentTest extends TestCase
{
    public function testReadsThePaymentAPartBelongsTo(): void
    {
        $part = ['RelationType' => 'partialpayment', 'RelatedTransactionKey' => 'GROUP'];
        $refund = ['RelationType' => 'refund', 'RelatedTransactionKey' => 'PAID'];

        $this->assertSame('GROUP', $this->partialPaymentKey('V734', [$refund, $part]));
        $this->assertNull($this->partialPaymentKey('V734', [$refund]));
        $this->assertNull($this->partialPaymentKey('V734', null));
        $this->assertNull($this->partialPaymentKey('I150', [$part]));
    }

    private function partialPaymentKey(string $type, ?array $related): ?string
    {
        $push = new JsonPushRequest(
            ['Transaction' => ['TransactionType' => $type, 'RelatedTransactions' => $related]],
            $this->createMock(PushSDK::class)
        );

        return $push->getRelatedtransactionPartialpayment();
    }
}
