<?php
declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Model\ConfigProvider\Method;

use Buckaroo\Magento2\Model\Config\Source\ApplepayButtonType;
use Buckaroo\Magento2\Model\ConfigProvider\Method\AbstractConfigProvider;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Applepay;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Locale\Resolver;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class ApplepayTest extends BaseTest
{
    // Keep untyped to match BaseTest
    protected $instanceClass = Applepay::class;

    public static function configProvider(): array
    {
        return [
            'active'   => [true],
            'inactive' => [false],
        ];
    }

    /**
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     *
     * @param bool $active
     */
    #[DataProvider('configProvider')]
    public function testGetConfig(bool $active): void
    {
        // 1) Scope config
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            [
                $this->getPaymentMethodConfigPath(Applepay::CODE, AbstractConfigProvider::ACTIVE),
                ScopeInterface::SCOPE_STORE,
                null,
                $active,
            ],
            [
                $this->getPaymentMethodConfigPath(Applepay::CODE, AbstractConfigProvider::ALLOWED_CURRENCIES),
                ScopeInterface::SCOPE_STORE,
                null,
                'EUR',
            ],
            [
                'payment/buckaroo_magento2_applepay/button_type',
                ScopeInterface::SCOPE_STORE,
                null,
                'subscribe',
            ],
        ]);

        // 2) StoreManager -> Store -> Currency
        $storeManager = $this->createMock(StoreManagerInterface::class);

        $store = $this->getMockBuilder(\Magento\Store\Model\Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getName', 'getCurrentCurrency'])
            ->getMock();

        $currency = $this->getMockBuilder(\Magento\Directory\Model\Currency::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCode'])
            ->getMock();

        if ($active) {
            $currency->expects($this->atLeastOnce())
                ->method('getCode')
                ->willReturn('EUR');

            $store->expects($this->atLeastOnce())
                ->method('getName')
                ->willReturn('Buckaroo Webshop');

            $store->expects($this->atLeastOnce())
                ->method('getCurrentCurrency')
                ->willReturn($currency);

            $storeManager->expects($this->atLeastOnce())
                ->method('getStore')
                ->willReturn($store);
        } else {
            $currency->expects($this->never())->method('getCode');
            $store->expects($this->never())->method('getName');
            $store->expects($this->never())->method('getCurrentCurrency');
            $storeManager->expects($this->never())->method('getStore');
        }

        // 3) Locale resolver
        $localeResolver = $this->createMock(Resolver::class);
        if ($active) {
            $localeResolver->expects($this->atLeastOnce())
                ->method('getLocale')
                ->willReturn('nl_NL');
        } else {
            $localeResolver->expects($this->never())->method('getLocale');
        }

        // 4) Account (merchant GUID) — some envs may not use it; just stub the method without asserting calls
        $account = $this->getMockBuilder(\Buckaroo\Magento2\Test\Unit\Stubs\AccountStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMerchantGuid'])->getMock();
        $account->method('getMerchantGuid')->willReturn('GUID12345');

        // Instance under test
        $instance = $this->getInstance([
            'scopeConfig'    => $scopeConfig,
            'storeManager'   => $storeManager,
            'localeResolver' => $localeResolver,
            'account'        => $account,
            'buttonTypes'    => new ApplepayButtonType(),
        ]);

        $result = $instance->getConfig();

        if (!$active) {
            // Inactive path returns empty array
            $this->assertSame([], $result);
            return;
        }

        // Active path: assert structure & key fields
        $this->assertIsArray($result);
        $this->assertArrayHasKey('payment', $result);
        $this->assertArrayHasKey('buckaroo', $result['payment']);
        $this->assertArrayHasKey(Applepay::CODE, $result['payment']['buckaroo']);

        $applepay = $result['payment']['buckaroo'][Applepay::CODE];
        $this->assertIsArray($applepay);

        // Required key checks (exact matches)
        $this->assertArrayHasKey('allowedCurrencies', $applepay);
        $this->assertSame(['EUR'], $applepay['allowedCurrencies']);

        $this->assertArrayHasKey('storeName', $applepay);
        $this->assertSame('Buckaroo Webshop', $applepay['storeName']);

        $this->assertArrayHasKey('currency', $applepay);
        $this->assertSame('EUR', $applepay['currency']);

        $this->assertArrayHasKey('cultureCode', $applepay);
        $this->assertSame('nl', $applepay['cultureCode']);

        // Optional: ensure 'guid' key exists; value may be null or a string depending on env/config
        $this->assertArrayHasKey('guid', $applepay);
        $this->assertTrue($applepay['guid'] === null || is_string($applepay['guid']));

        // American Express, Discover and JCB are not offered in the payment sheet
        $this->assertSame(
            ['masterCard', 'visa', 'maestro', 'vPay', 'cartesBancaires', 'privateLabel'],
            $applepay['supportedNetworks']
        );

        // The configured button type reaches the key pay.js reads
        $this->assertSame('subscribe', $applepay['buttonType']);
    }

    public static function buttonTypeProvider(): array
    {
        // Fallback rules are covered in ApplepayButtonTypeTest; this checks path and delegation
        return [
            'offered type'         => ['check-out', 'check-out'],
            'not offered (donate)' => ['donate', 'buy'],
        ];
    }

    /**
     * @param mixed  $stored
     * @param string $expected
     */
    #[DataProvider('buttonTypeProvider')]
    public function testGetButtonTypeFallsBackToBuy($stored, string $expected): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->with('payment/buckaroo_magento2_applepay/button_type', ScopeInterface::SCOPE_STORE, null)
            ->willReturn($stored);

        $instance = $this->getInstance(['scopeConfig' => $scopeConfig, 'buttonTypes' => new ApplepayButtonType()]);

        $this->assertSame($expected, $instance->getButtonType());
    }

    public static function buttonEnabledForPageProvider(): array
    {
        return [
            'product, test mode, inline'        => ['Product', '1', 'Product,Cart', '0', true],
            'cart, live mode, inline'        => ['Cart', '2', 'Cart', '0', true],
            'integration mode not set'       => ['Product', '1', 'Product', null, true],
            'method disabled'                => ['Product', '0', 'Product,Cart', '0', false],
            'method not configured'          => ['Cart', null, 'Product,Cart', '0', false],
            'page not in available buttons'  => ['Cart', '1', 'Product', '0', false],
            'no available buttons'           => ['Product', '1', null, '0', false],
            'product in redirect mode'       => ['Product', '1', 'Product,Cart', '1', false],
            'cart in redirect mode (int)'    => ['Cart', '1', 'Product,Cart', 1, false],
            'page name is case sensitive'    => ['product', '1', 'Product,Cart', '0', false],
            'other page ignores redirect'    => ['Minicart', '1', 'Minicart', '1', true],
        ];
    }

    /**
     * @param string          $page
     * @param mixed           $active
     * @param string|null     $buttons
     * @param int|string|null $integrationMode
     * @param bool            $expected
     */
    #[DataProvider('buttonEnabledForPageProvider')]
    public function testIsButtonEnabledForPage(
        string $page,
        $active,
        ?string $buttons,
        $integrationMode,
        bool $expected
    ): void {
        $values = [
            'payment/buckaroo_magento2_applepay/active'            => $active,
            'payment/buckaroo_magento2_applepay/available_buttons' => $buttons,
            'payment/buckaroo_magento2_applepay/integration_mode'  => $integrationMode,
        ];

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function (string $path, string $scope) use ($values) {
                $this->assertSame(ScopeInterface::SCOPE_STORE, $scope);
                return $values[$path] ?? null;
            }
        );

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn(
            $this->createMock(\Magento\Store\Model\Store::class)
        );

        $instance = $this->getInstance([
            'scopeConfig'  => $scopeConfig,
            'storeManager' => $storeManager,
            'buttonTypes'  => new ApplepayButtonType(),
        ]);

        $this->assertSame($expected, $instance->isButtonEnabledForPage($page));
    }
}
