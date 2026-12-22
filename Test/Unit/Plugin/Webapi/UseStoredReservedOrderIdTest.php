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

namespace Buckaroo\Magento2\Test\Unit\Plugin\Webapi;

use Buckaroo\Magento2\Plugin\Webapi\UseStoredReservedOrderId;
use Magento\Framework\DataObject;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UseStoredReservedOrderIdTest extends TestCase
{
    /**
     * Magento fills in the stored value of every field that the cart does not have when it is saved
     */
    #[DataProvider('reservedOrderIdProvider')]
    public function testReservedOrderNumberOfACartInTheRequestIsLeftOut(?string $reservedOrderId): void
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $quote->setData(['entity_id' => 7, 'customer_note' => 'Note', 'reserved_order_id' => $reservedOrderId]);

        $this->assertSame($quote, $this->convert($quote));
        $this->assertFalse($quote->hasData('reserved_order_id'));
        $this->assertSame(['entity_id' => 7, 'customer_note' => 'Note'], $quote->getData());
    }

    public static function reservedOrderIdProvider(): array
    {
        return ['number' => ['300000001'], 'empty' => [''], 'null' => [null]];
    }

    public function testOtherValuesAreLeftAsTheyAre(): void
    {
        $other = new DataObject(['reserved_order_id' => '300000001']);

        foreach ([1, null, 'text', ['reserved_order_id' => '300000001'], $other] as $value) {
            $this->assertSame($value, $this->convert($value));
        }
        $this->assertSame('300000001', $other->getData('reserved_order_id'));
    }

    public function testPluginIsRegisteredForWebApiInput(): void
    {
        $plugins = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml')->xpath(sprintf(
            '/config/type[@name="%s"]/plugin[@type="%s"]',
            ServiceInputProcessor::class,
            UseStoredReservedOrderId::class
        ));

        $this->assertCount(1, $plugins);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private function convert($value)
    {
        return (new UseStoredReservedOrderId())->afterConvertValue(
            $this->createMock(ServiceInputProcessor::class),
            $value
        );
    }
}
