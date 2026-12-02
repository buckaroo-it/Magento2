<?php
// phpcs:ignoreFile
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


use PHPUnit\Framework\Attributes\DataProvider;
use Buckaroo\Magento2\Model\ConfigProvider\Method\AbstractConfigProvider;
use Magento\Store\Model\ScopeInterface;
use Buckaroo\Magento2\Helper\PaymentFee;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Creditcard;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Creditcards;
use Buckaroo\Magento2\Model\ConfigProvider\AllowedCurrencies;
use Buckaroo\Magento2\Service\LogoService;
use Magento\Framework\View\Asset\Repository;
use Buckaroo\Magento2\Test\BaseTest;
use \Magento\Framework\App\Config\ScopeConfigInterface;

class CreditcardsTest extends BaseTest
{
    protected $instanceClass = Creditcards::class;

    public static function getConfigProvider()
    {
        return [
            'active' => [
                [
                    'paymentFeeLabel' => 'Fee',
                    'creditcards' => [],
                    'defaultCardImage' => 'test/image/url',
                    'allowedCurrencies' => ['EUR']
                ]
            ]
        ];
    }

    /**
     * @param $expected
     *
     */
    #[DataProvider('getConfigProvider')]
    public function testGetConfig($expected)
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)
            ->getMock();
        $scopeConfigMock->method('getValue')
            ->willReturnMap([
                [
                    $this->getPaymentMethodConfigPath(Creditcards::CODE, AbstractConfigProvider::ACTIVE),
                    ScopeInterface::SCOPE_STORE,
                    null,
                    1
                ],
                [
                    $this->getPaymentMethodConfigPath(Creditcards::CODE, AbstractConfigProvider::ALLOWED_CURRENCIES),
                    ScopeInterface::SCOPE_STORE,
                    null,
                    'EUR'
                ]
            ]);

        $paymentFeeMock = $this->getFakeMock(PaymentFee::class)->onlyMethods(['getBuckarooPaymentFeeLabel'])->getMock();
        $paymentFeeMock->method('getBuckarooPaymentFeeLabel')->willReturn('Fee');

        $assetRepoMock = $this->getFakeMock(Repository::class)->onlyMethods(['getUrl'])->getMock();
        $assetRepoMock->method('getUrl')->willReturn('test/image/url');

        $allowedCurrenciesMock = $this->getFakeMock(AllowedCurrencies::class)->getMock();
        $logoServiceMock = $this->getFakeMock(LogoService::class)->getMock();

        // Mock storeManager and store
        $storeMock = $this->getFakeMock(\Magento\Store\Model\Store::class)->getMock();
        $storeMock->method('getId')->willReturn(1);
        $storeManagerMock = $this->getFakeMock(\Magento\Store\Model\StoreManagerInterface::class)->getMock();
        $storeManagerMock->method('getStore')->willReturn($storeMock);

        $instance = $this->getInstance([
            'assetRepo' => $assetRepoMock,
            'scopeConfig' => $scopeConfigMock,
            'allowedCurrencies' => $allowedCurrenciesMock,
            'paymentFeeHelper' => $paymentFeeMock,
            'logoService' => $logoServiceMock,
            'storeManager' => $storeManagerMock
        ]);

        $result = $instance->getConfig();

        $this->assertArrayHasKey('payment', $result);
        $this->assertArrayHasKey('buckaroo', $result['payment']);
        $this->assertArrayHasKey('buckaroo_magento2_creditcards', $result['payment']['buckaroo']);
        $config = $result['payment']['buckaroo']['buckaroo_magento2_creditcards'];

        $this->assertIsArray($config);
        $this->assertArrayHasKey('paymentFeeLabel', $config);
        $this->assertSame($expected['paymentFeeLabel'], $config['paymentFeeLabel']);
        $this->assertArrayHasKey('defaultCardImage', $config);
        $this->assertSame($expected['defaultCardImage'], $config['defaultCardImage']);
        $this->assertArrayHasKey('allowedCurrencies', $config);
        $this->assertTrue(in_array('EUR', $config['allowedCurrencies']));
        $this->assertArrayHasKey('creditcards', $config);
        $this->assertArrayHasKey('styling', $config);
        $this->assertSame($instance->getHostedFieldsStyling(), $config['styling']);
        $this->assertIsArray($config['creditcards']);
    }

    public static function getPaymentFeeProvider()
    {
        return [
            'null value' => [
                null,
                false
            ],
            'false value' => [
                false,
                false
            ],
            'empty int value' => [
                0,
                false
            ],
            'empty float value' => [
                0.00,
                false
            ],
            'empty string value' => [
                '',
                false
            ],
            'int value' => [
                '1',
                1
            ],
            'float value' => [
                2.34,
                2.34
            ],
            'string value' => [
                '5.67',
                5.67
            ],
        ];
    }

    /**
     * @param $value
     * @param $expected
     *
     */
    #[DataProvider('getPaymentFeeProvider')]
    public function testGetPaymentFee($value, $expected)
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)
            ->getMock();
        $scopeConfigMock->method('getValue')
            ->with(
                Creditcards::XPATH_CREDITCARDS_PAYMENT_FEE,
                ScopeInterface::SCOPE_STORE
            )
            ->willReturn($value);

        $assetRepoMock = $this->getFakeMock(Repository::class)->getMock();
        $allowedCurrenciesMock = $this->getFakeMock(AllowedCurrencies::class)->getMock();
        $paymentFeeMock = $this->getFakeMock(PaymentFee::class)->getMock();
        $logoServiceMock = $this->getFakeMock(LogoService::class)->getMock();

        $instance = $this->getInstance([
            'assetRepo' => $assetRepoMock,
            'scopeConfig' => $scopeConfigMock,
            'allowedCurrencies' => $allowedCurrenciesMock,
            'paymentFeeHelper' => $paymentFeeMock,
            'logoService' => $logoServiceMock
        ]);

        $result = $instance->getPaymentFee();

        $this->assertEquals($expected, $result);
    }

    /**
     * @param mixed $clientId
     * @param mixed $clientSecret
     * @param bool  $expected
     */
    #[DataProvider('hostedFieldsCredentialsProvider')]
    public function testHostedFieldsCredentialsNeedBothValues($clientId, $clientSecret, bool $expected)
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            [Creditcards::XPATH_CREDITCARDS_HOSTED_FIELDS_CLIENT_ID, ScopeInterface::SCOPE_STORE, 4, $clientId],
            [Creditcards::XPATH_CREDITCARDS_HOSTED_FIELDS_CLIENT_SECRET, ScopeInterface::SCOPE_STORE, 4, $clientSecret],
        ]);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock]);

        $this->assertSame($expected, $instance->hasHostedFieldsCredentials(4));
    }

    public static function hostedFieldsCredentialsProvider(): array
    {
        return [
            'both set'       => ['id', 'secret', true],
            'id missing'     => [null, 'secret', false],
            'secret missing' => ['id', '', false],
        ];
    }

    public function testHostedFieldsStylingIsReadForTheGivenStore()
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            [Creditcards::XPATH_CREDITCARDS_FIELD_TEXT_COLOR, ScopeInterface::SCOPE_STORE, 5, '#010101'],
            [Creditcards::XPATH_CREDITCARDS_FIELD_BACKGROUND_COLOR, ScopeInterface::SCOPE_STORE, 5, '__EMPTY__'],
            [Creditcards::XPATH_CREDITCARDS_FIELD_BORDER_COLOR, ScopeInterface::SCOPE_STORE, 5, '#020202'],
            [Creditcards::XPATH_CREDITCARDS_FIELD_PLACEHOLDER_COLOR, ScopeInterface::SCOPE_STORE, 5, '#030303'],
            [Creditcards::XPATH_CREDITCARDS_FIELD_FONT_SIZE, ScopeInterface::SCOPE_STORE, 5, '16px'],
            [Creditcards::XPATH_CREDITCARDS_FIELD_FONT_FAMILY, ScopeInterface::SCOPE_STORE, 5, 'Arial'],
            [Creditcards::XPATH_CREDITCARDS_FIELD_BORDER_RADIUS, ScopeInterface::SCOPE_STORE, 5, '3px'],
        ]);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock]);

        $this->assertSame(
            [
                'textColor'        => '#010101',
                'backgroundColor'  => 'transparent',
                'borderColor'      => '#020202',
                'placeholderColor' => '#030303',
                'fontSize'         => '16px',
                'fontFamily'       => 'Arial',
                'borderRadius'     => '3px',
            ],
            $instance->getHostedFieldsStyling(5)
        );
    }
}
