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

namespace Buckaroo\Magento2\Test\Unit\Block\Catalog\Product\View;

use Buckaroo\Magento2\Block\Catalog\Product\View\Applepay;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Applepay as ApplepayConfig;
use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\CompositeConfigProvider;
use Magento\Framework\View\Element\Template\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ApplepayTest extends TestCase
{
    public static function pageProvider(): array
    {
        return [
            'product shown' => ['Product', true],
            'cart hidden'   => ['Cart', false],
        ];
    }

    #[DataProvider('pageProvider')]
    public function testCanShowButtonUsesTheConfigProvider(string $page, bool $enabled): void
    {
        $config = $this->createMock(ApplepayConfig::class);
        $config->expects($this->once())
            ->method('isButtonEnabledForPage')
            ->with($page)
            ->willReturn($enabled);

        $block = new Applepay(
            $this->createMock(Context::class),
            $this->createMock(Cart::class),
            $this->createMock(CompositeConfigProvider::class),
            $config,
            $this->createMock(Account::class)
        );

        $this->assertSame($enabled, $block->canShowButton($page));
    }
}
