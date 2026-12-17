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

namespace Buckaroo\Magento2\Model\ConfigProvider\Method;

use Buckaroo\Magento2\Helper\PaymentFee;
use Buckaroo\Magento2\Model\Config\Source\ApplepayButtonType;
use Buckaroo\Magento2\Model\ConfigProvider\AllowedCurrencies;
use Buckaroo\Magento2\Service\LogoService;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Locale\Resolver;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Applepay extends AbstractConfigProvider
{
    public const CODE = 'buckaroo_magento2_applepay';

    public const XPATH_APPLEPAY_ACTIVE                            = 'active';
    public const XPATH_APPLEPAY_AVAILABLE_BUTTONS                 = 'available_buttons';
    public const XPATH_APPLEPAY_BUTTON_STYLE                      = 'button_style';
    public const XPATH_APPLEPAY_BUTTON_TYPE                       = 'button_type';
    public const XPATH_APPLEPAY_INTEGRATION_MODE                  = 'integration_mode';
    public const XPATH_APPLEPAY_DONT_ASK_BILLING_INFO_IN_CHECKOUT = 'dont_ask_billing_info_in_checkout';
    public const XPATH_ACCOUNT_MERCHANT_GUID                      = 'merchant_guid';

    /**
     * Card networks offered in the Apple Pay payment sheet.
     *
     * Buckaroo does not process American Express, Discover or JCB through Apple Pay.
     */
    public const SUPPORTED_NETWORKS = ['masterCard', 'visa', 'maestro', 'vPay', 'cartesBancaires', 'privateLabel'];

    /**
     * @var array
     */
    protected $allowedCurrencies = [
        'EUR',
        'GBP'
    ];

    /**
     * @var Resolver
     */
    private $localeResolver;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ApplepayButtonType
     */
    private $buttonTypes;

    /**
     * @param Repository            $assetRepo
     * @param ScopeConfigInterface  $scopeConfig
     * @param AllowedCurrencies     $allowedCurrencies
     * @param PaymentFee            $paymentFeeHelper
     * @param LogoService           $logoService
     * @param StoreManagerInterface $storeManager
     * @param Resolver              $localeResolver
     * @param ApplepayButtonType    $buttonTypes
     */
    public function __construct(
        Repository $assetRepo,
        ScopeConfigInterface $scopeConfig,
        AllowedCurrencies $allowedCurrencies,
        PaymentFee $paymentFeeHelper,
        LogoService $logoService,
        StoreManagerInterface $storeManager,
        Resolver $localeResolver,
        ApplepayButtonType $buttonTypes
    ) {
        parent::__construct($assetRepo, $scopeConfig, $allowedCurrencies, $paymentFeeHelper, $logoService);

        $this->storeManager = $storeManager;
        $this->localeResolver = $localeResolver;
        $this->buttonTypes = $buttonTypes;
    }

    /**
     * @inheritdoc
     */
    public function getConfig(): array
    {
        if (!$this->getActive()) {
            return [];
        }

        return $this->fullConfig([
            'storeName'                    => $this->getStoreName(),
            'currency'                     => $this->getStoreCurrency(),
            'cultureCode'                  => $this->getCultureCode(),
            'country'                      => $this->getDefaultCountry(),
            'guid'                         => $this->getMerchantGuid(),
            'availableButtons'             => $this->getAvailableButtons(),
            'buttonStyle'                  => $this->getButtonStyle(),
            'buttonType'                   => $this->getButtonType(),
            'dontAskBillingInfoInCheckout' => (int)$this->getDontAskBillingInfoInCheckout(),
            'integrationMode'              => $this->getIntegrationMode(),
            'supportedNetworks'            => self::SUPPORTED_NETWORKS,
        ]);
    }

    /**
     * Get Merchant Guid from Buckaroo Payment Engine
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getMerchantGuid($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_ACCOUNT_MERCHANT_GUID, $store);
    }

    /**
     * Get the list of pages where the Apple Pay button is available
     *
     * @return array
     */
    public function getAvailableButtons(): array
    {
        $availableButtons = $this->getMethodConfigValue(self::XPATH_APPLEPAY_AVAILABLE_BUTTONS);

        if ($availableButtons) {
            $availableButtons = explode(',', (string)$availableButtons);
        } else {
            $availableButtons = [];
        }

        return $availableButtons;
    }

    /**
     * Returns the button style configuration setting for the specified store.
     *
     * @param int|string|Store $store
     *
     * @return mixed
     */
    public function getButtonStyle($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_APPLEPAY_BUTTON_STYLE, $store);
    }

    /**
     * Get the configured Apple Pay button type; unknown or empty values fall back to "buy".
     *
     * @param int|string|Store $store
     *
     * @return string
     */
    public function getButtonType($store = null): string
    {
        return $this->buttonTypes->normalize(
            $this->getMethodConfigValue(self::XPATH_APPLEPAY_BUTTON_TYPE, $store)
        );
    }

    /**
     * Do not ask for billing info in checkout
     *
     * @param int|string|Store $store
     *
     * @return mixed
     */
    public function getDontAskBillingInfoInCheckout($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_APPLEPAY_DONT_ASK_BILLING_INFO_IN_CHECKOUT, $store);
    }

    /**
     * Get the base list of currencies allowed for Apple Pay
     *
     * @return array
     */
    public function getBaseAllowedCurrencies(): array
    {
        return [
            'EUR',
            'USD',
            'GBP',
            'DKK',
            'NOK',
            'SEK',
            'CHF',
            'PLN',
            'HUF',
            'ISK',
            'JPY',
            'NZD',
            'RUB',
            'ZAR',
        ];
    }

    /**
     * Get Store Name
     *
     * @throws NoSuchEntityException
     *
     * @return string
     */
    public function getStoreName(): string
    {
        return $this->storeManager->getStore()->getName();
    }

    /**
     * Get Store Currency
     *
     * @throws LocalizedException
     * @throws NoSuchEntityException
     *
     * @return string
     */
    public function getStoreCurrency(): string
    {
        return $this->storeManager->getStore()->getCurrentCurrency()->getCode();
    }

    /**
     * Get Culture Code
     *
     * @return string
     */
    public function getCultureCode(): string
    {
        $localeCode = $this->localeResolver->getLocale();
        return explode('_', $localeCode)[0];
    }

    /**
     * Get default country
     *
     * @return mixed
     */
    public function getDefaultCountry()
    {
        return $this->scopeConfig->getValue(
            'general/country/default',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Check whether Apple Pay is enabled for the current store
     *
     * @throws NoSuchEntityException
     */
    public function isApplePayEnabled()
    {
        return $this->getMethodConfigValue(self::XPATH_APPLEPAY_ACTIVE, $this->storeManager->getStore());
    }

    /**
     * Check whether the Apple Pay express button is enabled for a page ('Product' or 'Cart')
     *
     * The button needs the method active, the page selected in "Available buttons" and the
     * inline integration mode, because the redirect mode only offers Apple Pay in the checkout.
     *
     * @param string $page
     *
     * @throws NoSuchEntityException
     * @return bool
     */
    public function isButtonEnabledForPage(string $page): bool
    {
        $status = $this->getActive();
        if ($status != 1 && $status != 2) {
            return false;
        }

        if (!in_array($page, $this->getAvailableButtons(), true)) {
            return false;
        }

        if (in_array($page, ['Product', 'Cart'], true)) {
            $integrationMode = $this->getIntegrationMode();
            if ($integrationMode === '1' || $integrationMode === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get Integration Mode (0 = inline, 1 = redirect)
     *
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store Defaults to the current store
     *
     * @throws NoSuchEntityException
     */
    public function getIntegrationMode($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_APPLEPAY_INTEGRATION_MODE, $store ?? $this->storeManager->getStore());
    }
}
