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
     * Bancontact's own Hosted Fields credentials (encrypted); empty means those of Credit and Debit Cards
     */
    public const XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID = 'hosted_fields_client_id';
    public const XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET = 'hosted_fields_client_secret';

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

    public const CARD_NUMBER_PLACEHOLDER = '6703 xxxx xxxx xxxx';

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
     * @var Creditcards
     */
    private $creditcardsConfig;

    /**
     * @param Repository           $assetRepo
     * @param ScopeConfigInterface $scopeConfig
     * @param AllowedCurrencies    $allowedCurrencies
     * @param PaymentFee           $paymentFeeHelper
     * @param LogoService          $logoService
     * @param FormKey              $formKey
     * @param UrlInterface         $urlBuilder
     * @param Creditcards          $creditcardsConfig
     */
    public function __construct(
        Repository $assetRepo,
        ScopeConfigInterface $scopeConfig,
        AllowedCurrencies $allowedCurrencies,
        PaymentFee $paymentFeeHelper,
        LogoService $logoService,
        FormKey $formKey,
        UrlInterface $urlBuilder,
        Creditcards $creditcardsConfig
    ) {
        parent::__construct($assetRepo, $scopeConfig, $allowedCurrencies, $paymentFeeHelper, $logoService);

        $this->formKey = $formKey;
        $this->urlBuilder = $urlBuilder;
        $this->creditcardsConfig = $creditcardsConfig;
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
            $config['styling'] = $this->creditcardsConfig->getHostedFieldsStyling();
        }

        return $this->fullConfig($config);
    }

    /**
     * Hosted Fields are used when enabled for Bancontact and Hosted Fields credentials are set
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
     * Encrypted Hosted Fields credentials for Bancontact
     *
     * Bancontact's own Client ID and Client Secret when both are set, otherwise those of Credit and
     * Debit Cards when both are set there. A pair is never mixed across the two methods.
     *
     * @param null|int|string|\Magento\Store\Api\Data\StoreInterface $store
     *
     * @return array{client_id: string, client_secret: string}|null
     */
    public function getHostedFieldsCredentials($store = null): ?array
    {
        $own = $this->credentialPair(
            $this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_ID, $store),
            $this->getMethodConfigValue(self::XPATH_MRCASH_HOSTED_FIELDS_CLIENT_SECRET, $store)
        );

        return $own ?? $this->credentialPair(
            $this->creditcardsConfig->getHostedFieldsClientId($store),
            $this->creditcardsConfig->getHostedFieldsClientSecret($store)
        );
    }

    /**
     * A credential pair, or null unless both values are set
     *
     * @param mixed $clientId
     * @param mixed $clientSecret
     *
     * @return array{client_id: string, client_secret: string}|null
     */
    private function credentialPair($clientId, $clientSecret): ?array
    {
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
     * The cardholder name and expiry date share the Credit and Debit Card placeholders. The card
     * number placeholder there shows a credit card number, so Bancontact shows its own.
     *
     * @return array<string, string>
     */
    private function getHostedFieldsPlaceholders(): array
    {
        return [
            'cardholderName' => $this->creditcardsConfig->getPlaceholderCardholderName(),
            'cardNumber'     => self::CARD_NUMBER_PLACEHOLDER,
            'expiryDate'     => $this->creditcardsConfig->getPlaceholderExpiryDate(),
        ];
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
