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

class Mrcash extends AbstractConfigProvider
{
    public const CODE = 'buckaroo_magento2_mrcash';

    public const XPATH_MRCASH_HOSTED_FIELDS = 'hosted_fields';
    public const XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID = 'hosted_fields_client_id';
    public const XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET = 'hosted_fields_client_secret';
    public const XPATH_MRCASH_QR_CODE = 'qr_code';

    public const MRCASH_REDIRECT_URL = '/buckaroo/mrcash/pay';
    public const XPATH_MRCASH_PAYMENT_FEE              = 'payment/buckaroo_magento2_mrcash/payment_fee';

    /**
     * Hosted Fields service of Bancontact; it cannot be combined with the credit card services
     */
    public const HOSTED_FIELDS_SERVICE = 'BancontactMrCash';

    /**
     * Hosted Fields placeholder settings, keyed by the name the checkout reads them with
     */
    private const HOSTED_FIELDS_PLACEHOLDERS = [
        'cardholderName' => 'placeholder_cardholder_name',
        'cardNumber'     => 'placeholder_card_number',
        'expiryDate'     => 'placeholder_expiry_date',
    ];

    /**
     * Hosted Fields styling settings, keyed by the name the checkout reads them with
     */
    private const HOSTED_FIELDS_STYLING = [
        'textColor'        => 'field_text_color',
        'backgroundColor'  => 'field_background_color',
        'borderColor'      => 'field_border_color',
        'placeholderColor' => 'field_placeholder_color',
        'fontSize'         => 'field_font_size',
        'fontFamily'       => 'field_font_family',
        'borderRadius'     => 'field_border_radius',
    ];

    /**
     * Value the optional color pickers save for "Use no color" / "Use no border"
     */
    private const NO_COLOR = '__EMPTY__';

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

        return $this->fullConfig([
            'hostedFields' => $this->isHostedFieldsEnabled(),
            'qrCode'       => $this->isQrCodeEnabled(),
            'placeholders' => $this->getHostedFieldsPlaceholders(),
            'styling'      => $this->getHostedFieldsStyling(),
            // On the store's own base URL: a store may not live at the host root
            'redirecturl'  => $this->urlBuilder->getUrl('buckaroo/mrcash/pay') . '?form_key=' . $this->getFormKey(),
        ]);
    }

    /**
     * Whether the Bancontact card details are entered in the checkout through Buckaroo Hosted Fields
     *
     * @param null|int|string $store
     *
     * @return bool
     */
    public function isHostedFieldsEnabled($store = null): bool
    {
        return (bool)$this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS, $store);
    }

    /**
     * Whether the checkout offers to pay with a Bancontact QR code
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
     * Get the encrypted Bancontact Hosted Fields client id
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getHostedFieldsClientId($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID, $store);
    }

    /**
     * Get the encrypted Bancontact Hosted Fields client secret
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getHostedFieldsClientSecret($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET, $store);
    }

    /**
     * Get the Hosted Fields services a token may be used for: only Bancontact, while it is active with Hosted Fields
     *
     * @return string[]
     */
    public function getSupportedServices(): array
    {
        return $this->getActive() && $this->isHostedFieldsEnabled() ? [self::HOSTED_FIELDS_SERVICE] : [];
    }

    /**
     * Get the Hosted Fields placeholder texts; an empty text leaves the checkout default
     *
     * @param null|int|string $store
     *
     * @return array<string, string>
     */
    public function getHostedFieldsPlaceholders($store = null): array
    {
        return $this->getMethodConfigValues(self::HOSTED_FIELDS_PLACEHOLDERS, $store);
    }

    /**
     * Get the Hosted Fields styling; an empty value leaves the checkout default
     *
     * @param null|int|string $store
     *
     * @return array<string, string>
     */
    public function getHostedFieldsStyling($store = null): array
    {
        $styling = $this->getMethodConfigValues(self::HOSTED_FIELDS_STYLING, $store);

        if ($styling['backgroundColor'] === self::NO_COLOR) {
            $styling['backgroundColor'] = 'transparent';
        }

        if ($styling['borderColor'] === self::NO_COLOR) {
            $styling['borderColor'] = '';
        }

        return $styling;
    }

    /**
     * Read several settings of this payment method as strings, keyed like the given setting names
     *
     * @param array           $fields
     * @param null|int|string $store
     *
     * @return array<string, string>
     */
    private function getMethodConfigValues(array $fields, $store): array
    {
        $values = [];
        foreach ($fields as $key => $field) {
            $values[$key] = trim((string)$this->getMethodConfigValue($field, $store));
        }

        return $values;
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
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $paymentFee ?: 0;
    }
}
