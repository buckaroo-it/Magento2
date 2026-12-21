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
use Buckaroo\Magento2\Model\Validator\Push as ValidatorPush;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HttppostPushRequestStatusCodeTest extends TestCase
{
    #[DataProvider('statusCodeProvider')]
    public function testStatusCodeIsOnlyReadWhenItIsANumber(?string $sent, ?string $expected): void
    {
        $request = new HttppostPushRequest(
            $sent === null ? [] : ['brq_statuscode' => $sent],
            $this->createMock(ValidatorPush::class)
        );

        $this->assertSame($expected, $request->getStatusCode());
    }

    public static function statusCodeProvider(): array
    {
        return [
            'success'              => ['190', '190'],
            'cancelled'            => ['890', '890'],
            'missing'              => [null, null],
            'empty'                => ['', null],
            'trailing field text'  => ['190brq_test=true', null],
            'leading space'        => [' 190', null],
            'decimal'              => ['190.0', null],
        ];
    }
}
