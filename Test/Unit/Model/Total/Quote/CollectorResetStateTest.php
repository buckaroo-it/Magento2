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

namespace Buckaroo\Magento2\Test\Unit\Model\Total\Quote;

use Buckaroo\Magento2\Model\Total\Quote\BuckarooAlreadyPay;
use Buckaroo\Magento2\Model\Total\Quote\BuckarooFee;
use Buckaroo\Magento2\Model\Total\Quote\BuckarooRemainingAmount;
use Buckaroo\Magento2\Model\Total\Quote\Tax\BuckarooFee as BuckarooFeeTax;
use Buckaroo\Magento2\Model\Total\Quote\Tax\BuckarooFeeAfterTax;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The GraphQL Application Server resets the collectors after each request; they must keep their code
 */
class CollectorResetStateTest extends TestCase
{
    public static function collectorProvider(): array
    {
        return [
            'fee' => [BuckarooFee::class, 'buckaroo_fee'],
            'fee pre tax' => [BuckarooFeeTax::class, 'pretax_buckaroo_fee'],
            'fee tax' => [BuckarooFeeAfterTax::class, 'tax_buckaroo_fee'],
            'already paid' => [BuckarooAlreadyPay::class, 'buckaroo_already_paid'],
            'remaining amount' => [BuckarooRemainingAmount::class, 'remaining_amount'],
        ];
    }

    #[DataProvider('collectorProvider')]
    public function testResetStateKeepsTheCollectorCode(string $class, string $code): void
    {
        /** @var AbstractTotal $collector */
        $collector = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $collector->setCode('stale');
        $address = new \ReflectionProperty(AbstractTotal::class, '_address');
        $address->setValue($collector, $this->createMock(Address::class));

        $collector->_resetState();

        $this->assertSame($code, $collector->getCode());
        $this->assertNull($address->getValue($collector), 'the parent reset must run too');
    }
}
