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

use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Model\RequestPush\JsonPushRequest;
use Buckaroo\Magento2\Model\Validator\Push as ValidatorPush;
use Buckaroo\Magento2\Model\Validator\PushSDK;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An HTTP post push carries every value as a string, a JSON push carries a boolean.
 */
class PushRequestIsTestTest extends \Buckaroo\Magento2\Test\BaseTest
{
    /**
     * @param array $post
     * @param bool  $expected
     */
    #[DataProvider('httpPostProvider')]
    public function testHttpPostTestFlagIsReadAsABoolean(array $post, bool $expected): void
    {
        $request = new HttppostPushRequest($post, $this->getFakeMock(ValidatorPush::class)->getMock());

        $this->assertSame($expected, $request->isTest());
    }

    public static function httpPostProvider(): array
    {
        return [
            'true'          => [['brq_test' => 'true'], true],
            'one'           => [['brq_test' => '1'], true],
            'upper case'    => [['BRQ_TEST' => 'True'], true],
            'encoded true'  => [['brq_test' => 'tru&#101;'], true],
            'encoded one'   => [['brq_test' => '&#49;'], true],
            'false'         => [['brq_test' => 'false'], false],
            'zero'          => [['brq_test' => '0'], false],
            'empty'         => [['brq_test' => ''], false],
            'missing'       => [[], false],
        ];
    }

    /**
     * @param array $transaction
     * @param bool  $expected
     */
    #[DataProvider('jsonProvider')]
    public function testJsonTestFlagIsReadAsABoolean(array $transaction, bool $expected): void
    {
        $request = new JsonPushRequest(
            ['Transaction' => $transaction],
            $this->getFakeMock(PushSDK::class)->getMock()
        );

        $this->assertSame($expected, $request->isTest());
    }

    public static function jsonProvider(): array
    {
        return [
            'true'    => [['IsTest' => true], true],
            'false'   => [['IsTest' => false], false],
            'string'  => [['IsTest' => 'true'], true],
            'missing' => [['Key' => 'ABC'], false],
        ];
    }
}
