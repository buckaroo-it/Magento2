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
     * @param array $values
     * @param bool  $expected
     */
    #[DataProvider('hostedFieldsEnabledProvider')]
    public function testHostedFieldsNeedTheSettingAndBothCredentials(array $values, bool $expected)
    {
        $this->assertSame($expected, $this->createSettingsInstance($values, 3)->isHostedFieldsEnabled(3));
    }

    public static function hostedFieldsEnabledProvider(): array
    {
        $credentials = ['hosted_fields_client_id' => 'enc-id', 'hosted_fields_client_secret' => 'enc-secret'];

        return [
            'enabled with credentials' => [['hosted_fields' => 1] + $credentials, true],
            'enabled without id'       => [['hosted_fields' => 1, 'hosted_fields_client_secret' => 'enc-secret'], false],
            'enabled without secret'   => [['hosted_fields' => 1, 'hosted_fields_client_id' => 'enc-id'], false],
            'disabled'                 => [['hosted_fields' => 0] + $credentials, false],
        ];
    }

    public function testHostedFieldsCredentialsAreBancontactsOwn()
    {
        $instance = $this->createSettingsInstance(
            ['hosted_fields_client_id' => 'enc-id', 'hosted_fields_client_secret' => 'enc-secret'],
            3
        );

        $this->assertSame(
            ['client_id' => 'enc-id', 'client_secret' => 'enc-secret'],
            $instance->getHostedFieldsCredentials(3)
        );
        $this->assertNull($this->createSettingsInstance([], 3)->getHostedFieldsCredentials(3));
    }

    /**
     * @param int  $setting
     * @param bool $expected
     */
    #[DataProvider('qrCodeProvider')]
    public function testQrCodeFollowsItsSetting(int $setting, bool $expected)
    {
        $this->assertSame($expected, $this->createSettingsInstance(['qr_code' => $setting], 2)->isQrCodeEnabled(2));
    }

    public static function qrCodeProvider(): array
    {
        return [
            'enabled'  => [1, true],
            'disabled' => [0, false],
        ];
    }

    public function testPlaceholdersAndStylingAreBancontactsOwnSettings()
    {
        $instance = $this->createSettingsInstance([
            'placeholder_cardholder_name' => 'Name',
            'placeholder_card_number'     => '6703 0000',
            'placeholder_expiry_date'     => 'MM/YY',
            'field_text_color'            => '#010101',
            'field_background_color'      => '__EMPTY__',
            'field_border_color'          => '__EMPTY__',
            'field_placeholder_color'     => '#030303',
            'field_font_size'             => '16px',
            'field_font_family'           => 'Arial',
            'field_border_radius'         => '3px',
        ], 4);

        $this->assertSame(
            ['cardholderName' => 'Name', 'cardNumber' => '6703 0000', 'expiryDate' => 'MM/YY'],
            $instance->getHostedFieldsPlaceholders(4)
        );
        $this->assertSame(
            [
                'textColor'        => '#010101',
                'backgroundColor'  => 'transparent',
                'borderColor'      => '',
                'placeholderColor' => '#030303',
                'fontSize'         => '16px',
                'fontFamily'       => 'Arial',
                'borderRadius'     => '3px',
            ],
            $instance->getHostedFieldsStyling(4)
        );
    }

    public function testEmptyPlaceholdersAndStylingFallBackToTheDefaults()
    {
        $instance = $this->createSettingsInstance(['field_border_color' => '#020202'], 4);

        $this->assertSame(
            ['cardholderName' => 'John Doe', 'cardNumber' => '6703 xxxx xxxx xxxx', 'expiryDate' => 'MM / YY'],
            $instance->getHostedFieldsPlaceholders(4)
        );
        $this->assertSame(
            [
                'textColor'        => '#333333',
                'backgroundColor'  => '#fefefe',
                'borderColor'      => '#020202',
                'placeholderColor' => '#888888',
                'fontSize'         => '14px',
                'fontFamily'       => 'Open Sans, Helvetica Neue, Helvetica, Arial, sans-serif',
                'borderRadius'     => '5px',
            ],
            $instance->getHostedFieldsStyling(4)
        );
    }

    public function testCheckoutConfigCarriesTheHostedFieldsSettingsOnlyWhenEnabled()
    {
        $settings = [
            'active'                      => 1,
            'hosted_fields'               => 1,
            'hosted_fields_client_id'     => 'enc-id',
            'hosted_fields_client_secret' => 'enc-secret',
            'qr_code'                     => 1,
            'placeholder_card_number'     => '6703 0000',
            'field_text_color'            => '#010101',
        ];

        $config = $this->checkoutConfig($settings);
        $this->assertTrue($config['useHostedFields']);
        $this->assertTrue($config['useQrCode']);
        $this->assertSame('6703 0000', $config['placeholders']['cardNumber']);
        $this->assertSame('#010101', $config['styling']['textColor']);
        $this->assertArrayNotHasKey('hosted_fields_client_id', $config);

        $config = $this->checkoutConfig(['hosted_fields' => 0] + $settings);
        $this->assertFalse($config['useHostedFields']);
        $this->assertArrayNotHasKey('placeholders', $config);
        $this->assertArrayNotHasKey('styling', $config);
    }

    /**
     * @param array $settings
     *
     * @return array
     */
    private function checkoutConfig(array $settings): array
    {
        $urlBuilderMock = $this->createMock(\Magento\Framework\UrlInterface::class);
        $urlBuilderMock->method('getUrl')->willReturn('https://shop.test/buckaroo/mrcash/pay/');
        $formKeyMock = $this->createMock(\Magento\Framework\Data\Form\FormKey::class);
        $formKeyMock->method('getFormKey')->willReturn('key');

        $instance = $this->createSettingsInstance($settings, null, [
            'urlBuilder'       => $urlBuilderMock,
            'formKey'          => $formKeyMock,
            'paymentFeeHelper' => $this->getFakeMock(PaymentFee::class)->getMock(),
        ]);

        return $instance->getConfig()['payment']['buckaroo']['buckaroo_magento2_mrcash'];
    }

    /**
     * Bancontact settings read for one store; every other setting is empty.
     *
     * @param array    $values   field => value
     * @param int|null $store
     * @param array    $args     more constructor arguments
     *
     * @return Mrcash
     */
    private function createSettingsInstance(array $values, ?int $store, array $args = []): Mrcash
    {
        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnCallback(
            function (...$args) use ($values, $store) {
                [$path, , $scopeCode] = $args + [null, null, null];
                $prefix = 'payment/' . Mrcash::CODE . '/';
                if ($scopeCode !== $store || strpos((string)$path, $prefix) !== 0) {
                    return null;
                }

                return $values[substr($path, strlen($prefix))] ?? null;
            }
        );

        return $this->getInstance(['scopeConfig' => $scopeConfigMock] + $args);
    }
}
