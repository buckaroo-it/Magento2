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
            'active' => [true],
            'inactive' => [false],
        ];
    }

    /**
     * @param bool $active
     */
    #[DataProvider('getConfigProvider')]
    public function testGetConfig(bool $active)
    {
        $instance = $this->getInstanceWithConfig([
            AbstractConfigProvider::ACTIVE => $active ? 1 : 0,
            AbstractConfigProvider::ALLOWED_CURRENCIES => 'EUR',
            Mrcash::XPATH_MRCASH_HOSTED_FIELDS => '1',
            Mrcash::XPATH_MRCASH_QR_CODE => '1',
            'placeholder_card_number' => ' 6703 xxxx xxxx xxxx ',
            'field_text_color' => '#111111',
        ]);
        $result = $instance->getConfig();

        if (!$active) {
            $this->assertSame([], $result);
            return;
        }

        $config = $result['payment']['buckaroo']['buckaroo_magento2_mrcash'];
        $this->assertTrue($config['hostedFields']);
        $this->assertTrue($config['qrCode']);
        $this->assertSame('6703 xxxx xxxx xxxx', $config['placeholders']['cardNumber']);
        $this->assertSame('', $config['placeholders']['cardholderName']);
        $this->assertArrayNotHasKey('cvc', $config['placeholders']);
        $this->assertSame('#111111', $config['styling']['textColor']);
        $this->assertSame(
            ['textColor', 'backgroundColor', 'borderColor', 'placeholderColor', 'fontSize', 'fontFamily', 'borderRadius'],
            array_keys($config['styling'])
        );
        $this->assertArrayNotHasKey('useClientSide', $config);
        $this->assertSame('https://shop.test/be_nl/buckaroo/mrcash/pay/?form_key=test_form_key', $config['redirecturl']);
    }

    public function testHostedFieldsAndQrCodeAreOffWhenNotConfigured()
    {
        $instance = $this->getInstanceWithConfig([]);

        $this->assertFalse($instance->isHostedFieldsEnabled());
        $this->assertFalse($instance->isQrCodeEnabled());
    }

    public static function noColorProvider(): array
    {
        return [
            'colors set' => ['#000000', '#ffffff', '#000000', '#ffffff'],
            'no background color, no border' => ['__EMPTY__', '__EMPTY__', 'transparent', ''],
        ];
    }

    #[DataProvider('noColorProvider')]
    public function testHostedFieldsStylingTranslatesTheNoColorChoice(
        string $background,
        string $border,
        string $expectedBackground,
        string $expectedBorder
    ) {
        $styling = $this->getInstanceWithConfig([
            'field_background_color' => $background,
            'field_border_color' => $border,
        ])->getHostedFieldsStyling();

        $this->assertSame($expectedBackground, $styling['backgroundColor']);
        $this->assertSame($expectedBorder, $styling['borderColor']);
    }

    public static function supportedServicesProvider(): array
    {
        return [
            'active with hosted fields' => [1, '1', [Mrcash::HOSTED_FIELDS_SERVICE]],
            'active without hosted fields' => [1, '0', []],
            'inactive with hosted fields' => [0, '1', []],
        ];
    }

    #[DataProvider('supportedServicesProvider')]
    public function testSupportedServicesOnlyServeAnActiveBancontactWithHostedFields(
        int $active,
        string $hostedFields,
        array $expected
    ) {
        $instance = $this->getInstanceWithConfig([
            AbstractConfigProvider::ACTIVE => $active,
            Mrcash::XPATH_MRCASH_HOSTED_FIELDS => $hostedFields,
        ]);

        $this->assertSame($expected, $instance->getSupportedServices());
    }

    public function testHostedFieldsCredentialsAreReadFromTheBancontactSettings()
    {
        $instance = $this->getInstanceWithConfig([
            Mrcash::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID => 'enc-id',
            Mrcash::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET => 'enc-secret',
        ]);

        $this->assertSame('enc-id', $instance->getHostedFieldsClientId());
        $this->assertSame('enc-secret', $instance->getHostedFieldsClientSecret());
    }

    /**
     * @param array<string, mixed> $settings Bancontact settings keyed by field
     *
     * @return Mrcash
     */
    private function getInstanceWithConfig(array $settings): Mrcash
    {
        $valueMap = [];
        foreach ($settings as $field => $value) {
            $valueMap[] = [
                $this->getPaymentMethodConfigPath(Mrcash::CODE, $field),
                ScopeInterface::SCOPE_STORE,
                null,
                $value
            ];
        }

        $scopeConfigMock = $this->getFakeMock(ScopeConfigInterface::class)->getMock();
        $scopeConfigMock->method('getValue')->willReturnMap($valueMap);

        $formKeyMock = $this->createMock(\Magento\Framework\Data\Form\FormKey::class);
        $formKeyMock->method('getFormKey')->willReturn('test_form_key');

        // Built on the store's own base URL, not the host root
        $urlBuilderMock = $this->createMock(\Magento\Framework\UrlInterface::class);
        $urlBuilderMock->method('getUrl')->with('buckaroo/mrcash/pay')
            ->willReturn('https://shop.test/be_nl/buckaroo/mrcash/pay/');

        return $this->getInstance([
            'scopeConfig' => $scopeConfigMock,
            'paymentFeeHelper' => $this->getFakeMock(PaymentFee::class)->getMock(),
            'formKey' => $formKeyMock,
            'urlBuilder' => $urlBuilderMock
        ]);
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
}
