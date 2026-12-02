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
use Buckaroo\Magento2\Test\BaseTest;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Mrcash;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Creditcards;
use \Magento\Framework\App\Config\ScopeConfigInterface;

class MrcashTest extends BaseTest
{
    protected $instanceClass = Mrcash::class;

    public static function getConfigProvider()
    {
        return [
            'active' => [
                true,
                [
                    'payment' => [
                        'buckaroo' => [
                            'buckaroo_magento2_mrcash' => [
                                'paymentFeeLabel' => 'Fee',
                                'allowedCurrencies' => ['EUR'],
                                'useHostedFields' => false,
                                'useQrCode' => false,
                                'redirecturl' => '/buckaroo/mrcash/pay?form_key=test_form_key'
                            ]
                        ]
                    ]
                ]
            ],
            'inactive' => [
                false,
                []
            ]
        ];
    }

    /**
     * @param $active
     * @param $expected
     *
     */
    #[DataProvider('getConfigProvider')]
    public function testGetConfig($active, $expected)
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)
            ->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            // Set active state
            [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, AbstractConfigProvider::ACTIVE),
                ScopeInterface::SCOPE_STORE,
                null,
                ($active ? 1 : 0)
            ],
            // Set allowed currencies
            [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, AbstractConfigProvider::ALLOWED_CURRENCIES),
                ScopeInterface::SCOPE_STORE,
                null,
                'EUR'
            ],
            // Hosted Fields and QR code are off
            [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, Mrcash::XPATH_MRCASH_HOSTED_FIELDS),
                ScopeInterface::SCOPE_STORE,
                null,
                0
            ],
            [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, Mrcash::XPATH_MRCASH_QR_CODE),
                ScopeInterface::SCOPE_STORE,
                null,
                0
            ]
        ]);

        $paymentFeeMock = $this->getFakeMock(PaymentFee::class)->onlyMethods(['getBuckarooPaymentFeeLabel'])->getMock();
        if ($active) {
            $paymentFeeMock->expects($this->once())->method('getBuckarooPaymentFeeLabel');
        } else {
            $paymentFeeMock->expects($this->never())->method('getBuckarooPaymentFeeLabel');
        }

        // Mock FormKey
        $formKeyMock = $this->createMock(\Magento\Framework\Data\Form\FormKey::class);
        $formKeyMock->method('getFormKey')->willReturn('test_form_key');

        // Built on the store's own base URL, not the host root
        $urlBuilderMock = $this->createMock(\Magento\Framework\UrlInterface::class);
        $urlBuilderMock->method('getUrl')->with('buckaroo/mrcash/pay')
            ->willReturn('https://shop.test/be_nl/buckaroo/mrcash/pay/');

        $instance = $this->getInstance([
            'scopeConfig' => $scopeConfigMock,
            'paymentFeeHelper' => $paymentFeeMock,
            'formKey' => $formKeyMock,
            'urlBuilder' => $urlBuilderMock
        ]);
        $result = $instance->getConfig();

        if ($active) {
            $this->assertArrayHasKey('payment', $result);
            $this->assertArrayHasKey('buckaroo', $result['payment']);
            $this->assertArrayHasKey('buckaroo_magento2_mrcash', $result['payment']['buckaroo']);
            $config = $result['payment']['buckaroo']['buckaroo_magento2_mrcash'];
            $this->assertFalse($config['useHostedFields']);
            $this->assertFalse($config['useQrCode']);
            $this->assertArrayNotHasKey('useClientSide', $config);
            $this->assertArrayNotHasKey('placeholders', $config);
            $this->assertArrayNotHasKey('styling', $config);
            $this->assertArrayHasKey('redirecturl', $config);
            $this->assertSame('https://shop.test/be_nl/buckaroo/mrcash/pay/?form_key=test_form_key', $config['redirecturl']);
        } else {
            $this->assertEquals($expected, $result);
        }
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
                $this->getPaymentMethodConfigPath(Mrcash::CODE, AbstractConfigProvider::PAYMENT_FEE),
                ScopeInterface::SCOPE_STORE
            )
            ->willReturn($value);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock]);
        $result = $instance->getPaymentFee();

        $this->assertEquals($expected, $result);
    }

    /**
     * @param int  $setting
     * @param bool $hasCredentials
     * @param bool $expected
     */
    #[DataProvider('hostedFieldsEnabledProvider')]
    public function testHostedFieldsNeedTheSettingAndTheCredentials(int $setting, bool $hasCredentials, bool $expected)
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, Mrcash::XPATH_MRCASH_HOSTED_FIELDS),
                ScopeInterface::SCOPE_STORE,
                3,
                $setting
            ],
        ]);

        $creditcards = $this->createMock(Creditcards::class);
        $creditcards->method('hasHostedFieldsCredentials')->with(3)->willReturn($hasCredentials);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock, 'creditcardsConfig' => $creditcards]);

        $this->assertSame($expected, $instance->isHostedFieldsEnabled(3));
    }

    public static function hostedFieldsEnabledProvider(): array
    {
        return [
            'enabled with credentials'    => [1, true, true],
            'enabled without credentials' => [1, false, false],
            'disabled'                    => [0, true, false],
        ];
    }

    /**
     * @param int  $setting
     * @param bool $expected
     */
    #[DataProvider('qrCodeProvider')]
    public function testQrCodeFollowsItsSetting(int $setting, bool $expected)
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, Mrcash::XPATH_MRCASH_QR_CODE),
                ScopeInterface::SCOPE_STORE,
                2,
                $setting
            ],
        ]);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfigMock]);

        $this->assertSame($expected, $instance->isQrCodeEnabled(2));
    }

    public static function qrCodeProvider(): array
    {
        return [
            'enabled'  => [1, true],
            'disabled' => [0, false],
        ];
    }

    /**
     * With Hosted Fields on, the checkout gets the Credit and Debit Card placeholders and styling,
     * except for the card number: that one shows a Bancontact card number.
     */
    public function testHostedFieldsConfigSharesTheCardSettings()
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap([
            [$this->getPaymentMethodConfigPath(Mrcash::CODE, AbstractConfigProvider::ACTIVE), ScopeInterface::SCOPE_STORE, null, 1],
            [$this->getPaymentMethodConfigPath(Mrcash::CODE, Mrcash::XPATH_MRCASH_HOSTED_FIELDS), ScopeInterface::SCOPE_STORE, null, 1],
            [$this->getPaymentMethodConfigPath(Mrcash::CODE, Mrcash::XPATH_MRCASH_QR_CODE), ScopeInterface::SCOPE_STORE, null, 1],
        ]);

        $styling = ['textColor' => '#111111', 'borderRadius' => '2px'];
        $creditcards = $this->createMock(Creditcards::class);
        $creditcards->method('hasHostedFieldsCredentials')->willReturn(true);
        $creditcards->method('getHostedFieldsStyling')->willReturn($styling);
        $creditcards->method('getPlaceholderCardholderName')->willReturn('Name');
        $creditcards->method('getPlaceholderExpiryDate')->willReturn('MM/YY');

        $urlBuilderMock = $this->createMock(\Magento\Framework\UrlInterface::class);
        $urlBuilderMock->method('getUrl')->willReturn('https://shop.test/buckaroo/mrcash/pay/');
        $formKeyMock = $this->createMock(\Magento\Framework\Data\Form\FormKey::class);
        $formKeyMock->method('getFormKey')->willReturn('key');

        $instance = $this->getInstance([
            'scopeConfig' => $scopeConfigMock,
            'creditcardsConfig' => $creditcards,
            'urlBuilder' => $urlBuilderMock,
            'formKey' => $formKeyMock,
            'paymentFeeHelper' => $this->getFakeMock(PaymentFee::class)->getMock(),
        ]);

        $config = $instance->getConfig()['payment']['buckaroo']['buckaroo_magento2_mrcash'];

        $this->assertTrue($config['useHostedFields']);
        $this->assertTrue($config['useQrCode']);
        $this->assertSame($styling, $config['styling']);
        $this->assertSame(
            ['cardholderName' => 'Name', 'cardNumber' => '6703 xxxx xxxx xxxx', 'expiryDate' => 'MM/YY'],
            $config['placeholders']
        );
    }
}
