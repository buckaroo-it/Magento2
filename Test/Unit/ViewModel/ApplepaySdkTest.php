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

namespace Buckaroo\Magento2\Test\Unit\ViewModel;

use Buckaroo\Magento2\Model\ConfigProvider\Method\Applepay as ApplepayConfig;
use Buckaroo\Magento2\ViewModel\ApplepaySdk;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ApplepaySdkTest extends TestCase
{
    /** @var ApplepayConfig&MockObject */
    private $applepayConfig;

    /** @var ApplepaySdk */
    private $viewModel;

    protected function setUp(): void
    {
        $this->applepayConfig = $this->createMock(ApplepayConfig::class);
        $this->viewModel = new ApplepaySdk($this->applepayConfig);
    }

    public function testGetSdkUrl(): void
    {
        $this->assertSame(
            'https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js',
            $this->viewModel->getSdkUrl()
        );
    }

    public static function checkoutStatusProvider(): array
    {
        return [
            'test'           => ['1', true],
            'live'           => ['2', true],
            'test as int'    => [1, true],
            'disabled'       => ['0', false],
            'not configured' => [null, false],
        ];
    }

    /**
     * @param mixed $status
     * @param bool  $expected
     */
    #[DataProvider('checkoutStatusProvider')]
    public function testCheckoutLoadsWhenApplePayIsActive($status, bool $expected): void
    {
        $this->applepayConfig->method('getActive')->willReturn($status);
        // The checkout offers Apple Pay as a method, so the express button pages don't matter
        $this->applepayConfig->expects($this->never())->method('isButtonEnabledForPage');

        $this->assertSame($expected, $this->viewModel->shouldLoad('Checkout'));
    }

    public static function buttonPageProvider(): array
    {
        return [
            'product enabled'  => ['Product', true],
            'product disabled' => ['Product', false],
            'cart enabled'     => ['Cart', true],
            'cart disabled'    => ['Cart', false],
        ];
    }

    #[DataProvider('buttonPageProvider')]
    public function testButtonPagesFollowTheButtonSetting(string $page, bool $enabled): void
    {
        $this->applepayConfig->expects($this->once())
            ->method('isButtonEnabledForPage')
            ->with($page)
            ->willReturn($enabled);

        $this->assertSame($enabled, $this->viewModel->shouldLoad($page));
    }

    public function testMissingStoreDoesNotLoadTheSdk(): void
    {
        $this->applepayConfig->method('isButtonEnabledForPage')
            ->willThrowException(new NoSuchEntityException());

        $this->assertFalse($this->viewModel->shouldLoad('Product'));
    }
}
