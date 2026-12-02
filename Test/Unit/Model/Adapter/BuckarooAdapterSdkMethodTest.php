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

namespace Buckaroo\Magento2\Test\Unit\Model\Adapter;

use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use PHPUnit\Framework\TestCase;

/**
 * A request may name the SDK method to send it with; the key never reaches the request itself.
 */
class BuckarooAdapterSdkMethodTest extends TestCase
{
    public function testOverrideIsUsedAndStripped(): void
    {
        $data = ['sessionId' => 'token', BuckarooAdapter::SDK_METHOD_KEY => 'creditcard'];

        $this->assertSame('creditcard', $this->extract('mrcash', $data));
        $this->assertSame(['sessionId' => 'token'], $data);
    }

    public function testMethodsOwnSdkMethodIsUsedWithoutOverride(): void
    {
        $data = ['amountDebit' => 10.0];

        $this->assertSame('bancontactmrcash', $this->extract('mrcash', $data));
        $this->assertSame(['amountDebit' => 10.0], $data);
    }

    public function testEmptyOverrideFallsBackAndIsStripped(): void
    {
        $data = [BuckarooAdapter::SDK_METHOD_KEY => ''];

        $this->assertSame('bancontactmrcash', $this->extract('mrcash', $data));
        $this->assertSame([], $data);
    }

    /**
     * @param string $method
     * @param array  $data
     *
     * @return string
     */
    private function extract(string $method, array &$data): string
    {
        $adapter = (new \ReflectionClass(BuckarooAdapter::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(BuckarooAdapter::class, 'mapPaymentMethods'))
            ->setValue($adapter, ['mrcash' => 'bancontactmrcash']);

        $extract = new \ReflectionMethod(BuckarooAdapter::class, 'extractSdkMethod');

        return $extract->invokeArgs($adapter, [$method, &$data]);
    }
}
