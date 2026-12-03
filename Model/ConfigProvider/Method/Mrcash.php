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

namespace Buckaroo\Magento2\Model\ConfigProvider\Method;

use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Helper\PaymentFee;
use Buckaroo\Magento2\Model\ConfigProvider\AllowedCurrencies;
use Buckaroo\Magento2\Service\LogoService;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\ScopeInterface;

class Mrcash extends AbstractConfigProvider
{
    public const CODE = 'buckaroo_magento2_mrcash';

    /**
     * Card details are entered in the checkout through Buckaroo Hosted Fields
     */
    public const XPATH_MRCASH_HOSTED_FIELDS = 'hosted_fields';

    /**
     * Bancontact Hosted Fields credentials (encrypted)
     */
    public const XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID = 'hosted_fields_client_id';
    public const XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET = 'hosted_fields_client_secret';

    /**
     * Bancontact Hosted Fields placeholders and styling
     */
    public const XPATH_MRCASH_PLACEHOLDER_CARDHOLDER_NAME = 'placeholder_cardholder_name';
    public const XPATH_MRCASH_PLACEHOLDER_CARD_NUMBER = 'placeholder_card_number';
    public const XPATH_MRCASH_PLACEHOLDER_EXPIRY_DATE = 'placeholder_expiry_date';
    public const XPATH_MRCASH_FIELD_TEXT_COLOR = 'field_text_color';
    public const XPATH_MRCASH_FIELD_BACKGROUND_COLOR = 'field_background_color';
    public const XPATH_MRCASH_FIELD_BORDER_COLOR = 'field_border_color';
    public const XPATH_MRCASH_FIELD_PLACEHOLDER_COLOR = 'field_placeholder_color';
    public const XPATH_MRCASH_FIELD_FONT_SIZE = 'field_font_size';
    public const XPATH_MRCASH_FIELD_FONT_FAMILY = 'field_font_family';
    public const XPATH_MRCASH_FIELD_BORDER_RADIUS = 'field_border_radius';

    /**
     * Value the optional color pickers store for "Use no color" / "Use no border"
     */
    private const NO_COLOR = '__EMPTY__';

    /**
     * Shoppers can choose to pay by scanning a Bancontact QR code on a store page
     */
    public const XPATH_MRCASH_QR_CODE = 'qr_code';

    /**
     * Hosted Fields service for Bancontact; the SDK does not combine it with card issuers
     */
    public const HOSTED_FIELDS_SERVICE = 'BancontactMrCash';

    /**
     * Checkout mode values stored in the payment's client_side_mode
     */
    public const CHECKOUT_MODE_HOSTED_FIELDS = 'cc';
    public const CHECKOUT_MODE_QR_CODE = 'mobile';

    public const MRCASH_REDIRECT_URL = '/buckaroo/mrcash/pay';
    public const XPATH_MRCASH_PAYMENT_FEE              = 'payment/buckaroo_magento2_mrcash/payment_fee';

    /**
     * @var FormKey
     */
    private $formKey;

    /**
     * @var UrlInterface
     */
    private $urlBuilder;

    /**
     * @param Repository           $assetRepo
     * @param ScopeConfigInterface $scopeConfig
     * @param AllowedCurrencies    $allowedCurrencies
     * @param PaymentFee           $paymentFeeHelper
     * @param LogoService          $logoService
     * @param FormKey              $formKey
     * @param UrlInterface         $urlBuilder
     */
    public function __construct(
        Repository $assetRepo,
        ScopeConfigInterface $scopeConfig,
        AllowedCurrencies $allowedCurrencies,
        PaymentFee $paymentFeeHelper,
        LogoService $logoService,
        FormKey $formKey,
        UrlInterface $urlBuilder
    ) {
        parent::__construct($assetRepo, $scopeConfig, $allowedCurrencies, $paymentFeeHelper, $logoService);

        $this->formKey = $formKey;
        $this->urlBuilder = $urlBuilder;
    }

    /**
     * @inheritdoc
     *
     * @throws Exception
     * @throws LocalizedException
     */
    public function getConfig(): array
    {
        if (!$this->getActive()) {
            return [];
        }

        $useHostedFields = $this->isHostedFieldsEnabled();

        $config = [
            'useHostedFields' => $useHostedFields,
            'useQrCode'       => $this->isQrCodeEnabled(),
            // On the store's own base URL: a store may not live at the host root
            'redirecturl'     => $this->urlBuilder->getUrl('buckaroo/mrcash/pay') . '?form_key=' . $this->getFormKey(),
        ];

        if ($useHostedFields) {
            $config['placeholders'] = $this->getHostedFieldsPlaceholders();
            $config['styling'] = $this->getHostedFieldsStyling();
        }

        return $this->fullConfig($config);
    }

    /**
     * Hosted Fields are used when enabled for Bancontact and its Hosted Fields credentials are set
     *
     * Without credentials the fields cannot load, so Bancontact keeps the standard redirect.
     *
     * @param null|int|string|\Magento\Store\Api\Data\StoreInterface $store
     *
     * @return bool
     */
    public function isHostedFieldsEnabled($store = null): bool
    {
        return (bool)$this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS, $store)
            && $this->getHostedFieldsCredentials($store) !== null;
    }

    /**
     * Encrypted Bancontact Hosted Fields credentials, or null unless both are set
     *
     * @param null|int|string|\Magento\Store\Api\Data\StoreInterface $store
     *
     * @return array{client_id: string, client_secret: string}|null
     */
    public function getHostedFieldsCredentials($store = null): ?array
    {
        $clientId = $this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID, $store);
        $clientSecret = $this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET, $store);

        if (empty($clientId) || empty($clientSecret)) {
            return null;
        }

        return ['client_id' => (string)$clientId, 'client_secret' => (string)$clientSecret];
    }

    /**
     * Whether shoppers may choose to pay by scanning a Bancontact QR code in the store
     *
     * @param null|int|string $store
     *
     * @return bool
     */
    public function isQrCodeEnabled($store = null): bool
    {
        return (bool)$this->getMethodConfigValue(self::XPATH_MRCASH_QR_CODE, $store);
    }

    /**
     * Placeholders of the Bancontact Hosted Fields; Bancontact cards have no CVC
     *
     * @param null|int|string $store
     *
     * @return array<string, string>
     */
    public function getHostedFieldsPlaceholders($store = null): array
    {
        return [
            'cardholderName' => $this->getSetting(self::XPATH_MRCASH_PLACEHOLDER_CARDHOLDER_NAME, $store, 'John Doe'),
            'cardNumber'     => $this->getSetting(self::XPATH_MRCASH_PLACEHOLDER_CARD_NUMBER, $store, '6703 xxxx xxxx xxxx'),
            'expiryDate'     => $this->getSetting(self::XPATH_MRCASH_PLACEHOLDER_EXPIRY_DATE, $store, 'MM / YY'),
        ];
    }

    /**
     * Styling of the Bancontact Hosted Fields
     *
     * "Use no color" gives a transparent background and "Use no border" no border color.
     *
     * @param null|int|string $store
     *
     * @return array<string, string>
     */
    public function getHostedFieldsStyling($store = null): array
    {
        $backgroundColor = (string)$this->getMethodConfigValue(self::XPATH_MRCASH_FIELD_BACKGROUND_COLOR, $store);
        $borderColor = (string)$this->getMethodConfigValue(self::XPATH_MRCASH_FIELD_BORDER_COLOR, $store);

        if ($backgroundColor === self::NO_COLOR) {
            $backgroundColor = 'transparent';
        }

        return [
            'textColor'        => $this->getSetting(self::XPATH_MRCASH_FIELD_TEXT_COLOR, $store, '#333333'),
            'backgroundColor'  => $backgroundColor !== '' ? $backgroundColor : '#fefefe',
            'borderColor'      => $borderColor === self::NO_COLOR ? '' : $borderColor,
            'placeholderColor' => $this->getSetting(self::XPATH_MRCASH_FIELD_PLACEHOLDER_COLOR, $store, '#888888'),
            'fontSize'         => $this->getSetting(self::XPATH_MRCASH_FIELD_FONT_SIZE, $store, '14px'),
            'fontFamily'       => $this->getSetting(
                self::XPATH_MRCASH_FIELD_FONT_FAMILY,
                $store,
                'Open Sans, Helvetica Neue, Helvetica, Arial, sans-serif'
            ),
            'borderRadius'     => $this->getSetting(self::XPATH_MRCASH_FIELD_BORDER_RADIUS, $store, '5px'),
        ];
    }

    /**
     * A Bancontact setting, or the default when it is empty
     *
     * @param string          $field
     * @param null|int|string $store
     * @param string          $default
     *
     * @return string
     */
    private function getSetting(string $field, $store, string $default): string
    {
        $value = (string)$this->getMethodConfigValue($field, $store);

        return $value !== '' ? $value : $default;
    }

    /**
     * Get Magento Form Key
     *
     * @throws LocalizedException
     *
     * @return string
     */
    private function getFormKey(): string
    {
        return $this->formKey->getFormKey();
    }

    /**
     * Get the configured payment fee for this payment method.
     *
     * @param null|int $storeId
     *
     * @return float
     */
    public function getPaymentFee($storeId = null)
    {
        $paymentFee = $this->scopeConfig->getValue(
            self::XPATH_MRCASH_PAYMENT_FEE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $paymentFee ?: 0;
    }
}
