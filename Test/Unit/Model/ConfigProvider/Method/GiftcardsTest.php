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

namespace Buckaroo\Magento2\Test\Unit\Model\ConfigProvider\Method;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Buckaroo\Magento2\Test\BaseTest;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Giftcards;

class GiftcardsTest extends BaseTest
{
    protected $instanceClass = Giftcards::class;
    /**
     * Test that the config returns the right values
     */
    public function testGetConfig()
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)
            ->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            // Make the giftcards method active
            [
                $this->getPaymentMethodConfigPath(Giftcards::CODE, 'active'),
                ScopeInterface::SCOPE_STORE,
                null,
                1
            ],
            // Set allowed currencies
            [
                $this->getPaymentMethodConfigPath(Giftcards::CODE, 'allowed_currencies'),
                ScopeInterface::SCOPE_STORE,
                null,
                'EUR'
            ]
        ]);

        // Mock Giftcard Collection
        $giftcardCollectionMock = $this->createMock(\Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection::class);
        $giftcardCollectionMock->method('getIterator')->willReturn(new \ArrayIterator([]));

        // Mock Giftcard Collection Factory
        $giftcardCollectionFactoryMock = $this->createMock(\Buckaroo\Magento2\Model\ResourceModel\Giftcard\CollectionFactory::class);
        $giftcardCollectionFactoryMock->method('create')->willReturn($giftcardCollectionMock);

        // Mock Store Manager
        $storeMock = $this->createMock(\Magento\Store\Model\Store::class);
        $storeMock->method('getBaseUrl')->willReturn('https://example.com/media/');
        $storeManagerMock = $this->createMock(\Magento\Store\Model\StoreManagerInterface::class);
        $storeManagerMock->method('getStore')->willReturn($storeMock);

        // Mock Giftcards Source
        $giftcardsSourceMock = $this->createMock(\Buckaroo\Magento2\Model\Config\Source\Giftcards::class);
        $giftcardsSourceMock->method('toOptionArray')->willReturn([]);

        $instance = $this->getInstance([
            'scopeConfig' => $scopeConfigMock,
            'storeManager' => $storeManagerMock,
            'giftcardCollectionFactory' => $giftcardCollectionFactoryMock,
            'giftcardsSource' => $giftcardsSourceMock
        ]);
        $result = $instance->getConfig();

        $this->assertArrayHasKey('payment', $result);
        $this->assertArrayHasKey('buckaroo', $result['payment']);
        $this->assertArrayHasKey('buckaroo_magento2_giftcards', $result['payment']['buckaroo']);
        $this->assertArrayHasKey('paymentFeeLabel', $result['payment']['buckaroo']['buckaroo_magento2_giftcards']);
        $this->assertArrayHasKey('allowedCurrencies', $result['payment']['buckaroo']['buckaroo_magento2_giftcards']);
    }

    /**
     * Check that the payment fee is return as a false boolean when we have a false-ish value.
     */
    public function testGetPaymentFee()
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)
            ->getMock();
        $scopeConfigMock->method('getValue')
            ->with('payment/buckaroo_magento2_giftcards/active', ScopeInterface::SCOPE_STORE)
            ->willReturn(false);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock]);
        $result = $instance->getConfig();

        $this->assertEmpty($result);
    }

    /**
     * The advanced export setting lives under buckaroo_magento2/account, not under the method's payment path.
     */
    public function testHasAdvancedExportGiftcardsReadsTheAccountSettingForTheStore()
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)
            ->getMock();
        $scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with(Giftcards::XPATH_ACCOUNT_ADVANCED_EXPORT_GIFTCARDS, ScopeInterface::SCOPE_STORE, 2)
            ->willReturn('1');

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock]);

        $this->assertTrue($instance->hasAdvancedExportGiftcards(2));
    }

    public function testGetAllIssuersUsesTheGivenAllowedCardsInsteadOfTheStoreSetting()
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with($this->getPaymentMethodConfigPath(Giftcards::CODE, 'allowed_giftcards'), ScopeInterface::SCOPE_STORE, 2)
            ->willReturn('boekenbon');

        $giftcardMock = new \Magento\Framework\DataObject();
        $giftcardCollectionMock = $this->createMock(\Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection::class);
        $giftcardCollectionMock->method('getFirstItem')->willReturn($giftcardMock);
        $giftcardCollectionFactoryMock = $this->createMock(
            \Buckaroo\Magento2\Model\ResourceModel\Giftcard\CollectionFactory::class
        );
        $giftcardCollectionFactoryMock->method('create')->willReturn($giftcardCollectionMock);

        $giftcardsSourceMock = $this->createMock(\Buckaroo\Magento2\Model\Config\Source\Giftcards::class);
        $giftcardsSourceMock->method('toOptionArray')->willReturn([
            ['value' => 'boekenbon', 'label' => 'Boekenbon'],
            ['value' => 'fashioncheque', 'label' => 'Fashioncheque'],
        ]);

        $assetRepoMock = $this->createMock(\Magento\Framework\View\Asset\Repository::class);
        $assetRepoMock->method('getUrl')->willReturnArgument(0);

        $instance = $this->getInstance([
            'scopeConfig' => $scopeConfigMock,
            'assetRepo' => $assetRepoMock,
            'giftcardCollectionFactory' => $giftcardCollectionFactoryMock,
            'giftcardsSource' => $giftcardsSourceMock
        ]);

        $this->assertSame(['fashioncheque'], array_keys($instance->getAllIssuers(2, 'fashioncheque')));
        $this->assertSame(['boekenbon'], array_keys($instance->getAllIssuers(2)));
    }
}

