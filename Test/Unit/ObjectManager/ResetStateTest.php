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

namespace Buckaroo\Magento2\Test\Unit\ObjectManager;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Shared classes on the GraphQL checkout path clear the previous request's data after each request
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ResetStateTest extends TestCase
{
    public static function classProvider(): array
    {
        return [
            'Json' => [\Buckaroo\Magento2\Gateway\Http\Client\Json::class, ['secretKey' => '', 'websiteKey' => '']],
            'BuckarooResponseData' => [\Buckaroo\Magento2\Model\Data\BuckarooResponseData::class, ['transactionResponse' => null]],
            'PaymentFee' => [\Buckaroo\Magento2\Helper\PaymentFee::class, ['buckarooFee' => false, 'buckarooFeeTax' => false]],
            'BuckarooAdapter' => [\Buckaroo\Magento2\Model\Adapter\BuckarooAdapter::class, ['buckaroo' => null]],
            'Giftcard' => [\Buckaroo\Magento2\Model\Giftcard\Response\Giftcard::class, ['quote' => null, 'response' => null]],
            'ProcessResponse' => [\Buckaroo\Magento2\Model\Transaction\Status\ProcessResponse::class, ['response' => null, 'order' => null, 'payment' => null, 'paymentConfig' => null]],
            'CreditManagementOrderHandler' => [\Buckaroo\Magento2\Gateway\Response\CreditManagementOrderHandler::class, ['response' => null]],
            'AbstractDataBuilder (LocaleDataBuilder)' => [\Buckaroo\Magento2\Gateway\Request\LocaleDataBuilder::class, ['order' => null, 'payment' => null]],
            'AbstractArticlesHandler (DefaultHandler)' => [\Buckaroo\Magento2\Gateway\Request\Articles\ArticlesHandler\DefaultHandler::class, ['order' => null, 'quote' => null, 'payment' => null, 'creditAllocationInvoice' => null]],
            'DataBuilderService' => [\Buckaroo\Magento2\Service\DataBuilderService::class, ['data' => []]],
            'ReturnUrlDataBuilder' => [\Buckaroo\Magento2\Gateway\Request\BasicParameter\ReturnUrlDataBuilder::class, ['returnUrl' => null, 'returnUrlOrderKey' => null]],
            'InvoiceDataBuilder' => [\Buckaroo\Magento2\Gateway\Request\BasicParameter\InvoiceDataBuilder::class, ['order' => null, 'invoiceId' => null, 'isCustomInvoiceId' => false]],
        ];
    }

    #[DataProvider('classProvider')]
    public function testResetStateRestoresTheInitialValues(string $class, array $initial): void
    {
        $instance = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $this->assertInstanceOf(ResetAfterRequestInterface::class, $instance);

        foreach (array_keys($initial) as $property) {
            $reflection = $this->property($class, $property);
            $type = $reflection->getType();
            $stale = $type instanceof \ReflectionNamedType && !$type->isBuiltin()
                ? $this->createMock($type->getName())
                : new \stdClass();
            $reflection->setValue($instance, $stale);
        }

        $instance->_resetState();

        foreach ($initial as $property => $value) {
            $this->assertSame($value, $this->property($class, $property)->getValue($instance), $property);
        }
    }

    /**
     * The property where it is declared (abstract bases declare the private ones)
     *
     * @param string $class
     * @param string $property
     * @return \ReflectionProperty
     */
    private function property(string $class, string $property): \ReflectionProperty
    {
        $reflection = new \ReflectionClass($class);
        while (!$reflection->hasProperty($property) || $reflection->getProperty($property)->class !== $reflection->name) {
            $reflection = $reflection->getParentClass();
        }

        return $reflection->getProperty($property);
    }
}
