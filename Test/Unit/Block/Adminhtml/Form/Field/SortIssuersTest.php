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

namespace Buckaroo\Magento2\Test\Unit\Block\Adminhtml\Form\Field;

use Buckaroo\Magento2\Block\Adminhtml\Form\Field\SortIssuers;
use Buckaroo\Magento2\Model\ConfigProvider\Factory as ConfigProviderFactory;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Creditcard;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Giftcards;
use Buckaroo\Magento2\Service\Config\AdminConfigScope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Form\Element\AbstractElement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SortIssuersTest extends TestCase
{
    /**
     * @var ConfigProviderFactory|MockObject
     */
    private $configProviderFactory;

    /**
     * @var AdminConfigScope|MockObject
     */
    private $adminConfigScope;

    /**
     * @var ScopeConfigInterface|MockObject
     */
    private $scopeConfig;

    /**
     * @var SortIssuers|MockObject
     */
    private $block;

    protected function setUp(): void
    {
        $this->configProviderFactory = $this->createMock(ConfigProviderFactory::class);
        $this->adminConfigScope = $this->createMock(AdminConfigScope::class);
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);

        $this->block = $this->getMockBuilder(SortIssuers::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['_toHtml'])
            ->getMock();
        $this->block->method('_toHtml')->willReturn('');

        $this->setProperty(SortIssuers::class, 'configProviderFactory', $this->configProviderFactory);
        $this->setProperty(SortIssuers::class, 'adminConfigScope', $this->adminConfigScope);
        $this->setProperty(\Magento\Framework\View\Element\AbstractBlock::class, '_scopeConfig', $this->scopeConfig);
    }

    private function setProperty(string $class, string $name, $value): void
    {
        $property = new \ReflectionProperty($class, $name);
        $property->setAccessible(true);
        $property->setValue($this->block, $value);
    }

    private function render(string $elementName, ?string $configPath, string $value = ''): void
    {
        $element = $this->createMock(AbstractElement::class);
        $element->method('getName')->willReturn($elementName);
        $element->method('getData')->willReturnCallback(function ($key) use ($configPath, $value) {
            if ($key === 'field_config') {
                return $configPath === null ? [] : ['config_path' => $configPath];
            }

            return $key === 'value' ? $value : null;
        });

        $method = new \ReflectionMethod(SortIssuers::class, '_getElementHtml');
        $method->setAccessible(true);
        $method->invoke($this->block, $element);
    }

    public static function editedScopeProvider(): array
    {
        return [
            'default config' => ['default', 0, null],
            'website'        => ['websites', 1, 1],
            'store view'     => ['stores', 2, 2],
        ];
    }

    #[DataProvider('editedScopeProvider')]
    public function testListsTheCardsAllowedAtTheEditedScope(string $scopeType, int $scopeId, ?int $storeId): void
    {
        $issuers = ['amex' => ['code' => 'amex', 'name' => 'American Express', 'img' => 'amex.svg']];
        $provider = $this->createMock(Creditcard::class);
        $provider->expects($this->once())
            ->method('getAllIssuers')
            ->with($storeId, 'amex,visa')
            ->willReturn($issuers);
        $this->configProviderFactory->method('get')->with('creditcard')->willReturn($provider);

        $this->adminConfigScope->method('getScope')->willReturn([$scopeType, $scopeId]);
        $this->adminConfigScope->method('getStoreId')->willReturn($storeId);
        $this->scopeConfig->expects($this->once())
            ->method('getValue')
            ->with('payment/buckaroo_magento2_creditcard/allowed_issuers', $scopeType, $scopeId)
            ->willReturn('amex,visa');

        $this->render(
            'groups[buckaroo_magento2_creditcard][fields][sorted_issuers][value]',
            'payment/buckaroo_magento2_creditcard/sorted_issuers'
        );

        $this->assertSame($issuers, $this->block->getIssuers());
        $this->assertSame('amex', $this->block->getSortedIssuerCodes());
        $this->assertSame(
            'groups[buckaroo_magento2_creditcard][fields][allowed_issuers][value]',
            $this->block->getConfiguration('selector')
        );
    }

    public function testReadsTheAllowedGiftcardsPathForTheGiftcardSort(): void
    {
        $provider = $this->createMock(Giftcards::class);
        $provider->expects($this->once())
            ->method('getAllIssuers')
            ->with(null, '')
            ->willReturn([]);
        $this->configProviderFactory->method('get')->with('giftcards')->willReturn($provider);

        $this->adminConfigScope->method('getScope')->willReturn(['default', 0]);
        $this->scopeConfig->expects($this->once())
            ->method('getValue')
            ->with('payment/buckaroo_magento2_giftcards/allowed_giftcards', 'default', 0)
            ->willReturn(null);

        $this->render(
            'groups[buckaroo_magento2_giftcards][fields][sorted_giftcards][value]',
            'payment/buckaroo_magento2_giftcards/sorted_giftcards',
            'boekenbon'
        );

        $this->assertSame([], $this->block->getIssuers());
        $this->assertSame('boekenbon', $this->block->getSortedIssuerCodes());
    }

    public function testListsNothingWithoutAConfigPath(): void
    {
        $this->configProviderFactory->expects($this->never())->method('get');
        $this->scopeConfig->expects($this->never())->method('getValue');

        $this->render('groups[x][fields][sorted_issuers][value]', null);

        $this->assertSame([], $this->block->getIssuers());
    }
}
