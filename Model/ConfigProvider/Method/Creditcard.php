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

use Magento\Store\Model\ScopeInterface;

class Creditcard extends AbstractConfigProvider
{
    public const CODE = 'buckaroo_magento2_creditcard';

    /**
     * Creditcard service codes.
     */
    private const CREDITCARD_SERVICE_CODE_MASTERCARD    = 'mastercard';
    private const CREDITCARD_SERVICE_CODE_VISA          = 'visa';
    private const CREDITCARD_SERVICE_CODE_AMEX          = 'amex';
    private const CREDITCARD_SERVICE_CODE_MAESTRO       = 'maestro';
    private const CREDITCARD_SERVICE_CODE_VPAY          = 'vpay';
    private const CREDITCARD_SERVICE_CODE_VISAELECTRON  = 'visaelectron';
    private const CREDITCARD_SERVICE_CODE_CARTEBLEUE    = 'cartebleuevisa';
    private const CREDITCARD_SERVICE_CODE_CARTEBANCAIRE = 'cartebancaire';
    private const CREDITCARD_SERVICE_CODE_DANKORT       = 'dankort';
    private const CREDITCARD_SERVICE_CODE_NEXI          = 'nexi';
    private const CREDITCARD_SERVICE_CODE_POSTEPAY      = 'postepay';

    public const XPATH_CREDITCARD_MASTERCARD_UNSECURE_HOLD = 'mastercard_unsecure_hold';
    public const XPATH_CREDITCARD_VISA_UNSECURE_HOLD       = 'visa_unsecure_hold';
    public const XPATH_CREDITCARD_MAESTRO_UNSECURE_HOLD    = 'maestro_unsecure_hold';
    public const XPATH_CREDITCARD_DANKORT_UNSECURE_HOLD    = 'dankort_unsecure_hold';

    public const XPATH_CREDITCARD_ALLOWED_CREDITCARDS = 'payment/buckaroo_magento2_creditcard/allowed_issuers';
    public const XPATH_SORTED_ISSUERS                 = 'sorted_issuers';
    public const XPATH_CREDITCARD_GROUP_CREDITCARD    = 'group_creditcards';
    public const XPATH_SELECTION_TYPE                 = 'selection_type';
    public const XPATH_PAYMENT_FLOW                   = 'payment_action';
    public const DEFAULT_SORT_VALUE                   = '99';
    public const XPATH_CREDITCARD_PAYMENT_FEE          = 'payment/buckaroo_magento2_creditcard/payment_fee';

    /** @var array[] */
    protected $issuers = [
        [
            'name' => 'American Express',
            'code' => self::CREDITCARD_SERVICE_CODE_AMEX,
            'sort' => 0
        ],
        [
            'name' => 'Carte Bancaire',
            'code' => self::CREDITCARD_SERVICE_CODE_CARTEBANCAIRE,
            'sort' => 0
        ],
        [
            'name' => 'Carte Bleue',
            'code' => self::CREDITCARD_SERVICE_CODE_CARTEBLEUE,
            'sort' => 0
        ],
        [
            'name' => 'Dankort',
            'code' => self::CREDITCARD_SERVICE_CODE_DANKORT,
            'sort' => 0
        ],
        [
            'name' => 'Maestro',
            'code' => self::CREDITCARD_SERVICE_CODE_MAESTRO,
            'sort' => 0
        ],
        [
            'name' => 'MasterCard',
            'code' => self::CREDITCARD_SERVICE_CODE_MASTERCARD,
            'sort' => 0
        ],
        [
            'name' => 'Nexi',
            'code' => self::CREDITCARD_SERVICE_CODE_NEXI,
            'sort' => 0
        ],
        [
            'name' => 'PostePay',
            'code' => self::CREDITCARD_SERVICE_CODE_POSTEPAY,
            'sort' => 0
        ],
        [
            'name' => 'VISA',
            'code' => self::CREDITCARD_SERVICE_CODE_VISA,
            'sort' => 0
        ],
        [
            'name' => 'VISA Electron',
            'code' => self::CREDITCARD_SERVICE_CODE_VISAELECTRON,
            'sort' => 0
        ],
        [
            'name' => 'VPay',
            'code' => self::CREDITCARD_SERVICE_CODE_VPAY,
            'sort' => 0
        ],
    ];

    /**
     * @inheritdoc
     */
    public function getConfig(): array
    {
        if (!$this->getActive()) {
            return [];
        }

        return $this->fullConfig([
            'cards'             => $this->formatIssuers(),
            'groupCreditcards'  => $this->isGroupCreditcards(),
            'selectionType'     => $this->getSelectionType(),
            'paymentFlow'       => $this->getPaymentFlow(),
        ]);
    }

    /**
     * Return the configured credit card issuers.
     *
     * @return array
     */
    public function getIssuers(): array
    {
        return $this->issuers;
    }

    /**
     * Get all available issuers filtered by allowed selection
     *
     * @param null|int|string $store        Store whose allowed cards apply; defaults to the current store
     * @param string|null     $allowedCodes Comma-separated allowed cards to use instead of the store's
     *
     * @return array
     */
    public function getAllIssuers($store = null, ?string $allowedCodes = null): array
    {
        $allowedCodes = $allowedCodes ?? $this->getAllowedCreditcards($store);

        if (empty($allowedCodes)) {
            return [];
        }

        $allowedCodesArray = explode(',', $allowedCodes);

        // Convert allowed codes to lowercase for case-insensitive comparison
        $allowedLowercase = array_map('strtolower', $allowedCodesArray);

        $allIssuers = [];

        foreach ($this->getIssuers() as $issuer) {
            // Compare with case-insensitive logic
            if (in_array(strtolower($issuer['code']), $allowedLowercase)) {
                $allIssuers[$issuer['code']] = [
                    'name' => $issuer['name'],
                    'code' => $issuer['code'],
                    'img' => $this->getImageUrl($issuer['code'])
                ];
            }
        }

        return $allIssuers;
    }

    /**
     * Add the active flag to the creditcard list. This is used in the checkout process.
     *
     * @param null|int|string $store Store whose allowed cards apply; defaults to the current store
     *
     * @return array
     */
    public function formatIssuers($store = null): array
    {
        $sorted = $this->getSortedIssuers($store);
        $sorted = $sorted ? explode(',', $sorted) : [];

        if (!empty($sorted)) {
            $sortedPosition = 1;
            foreach ($sorted as $cardCode) {
                $sorted_array[$cardCode] = $sortedPosition++;
            }
        }

        foreach ($this->getIssuers() as $item) {
            $item['sort'] = $sorted_array[$item['code']] ?? self::DEFAULT_SORT_VALUE;
            $item['img'] = $this->getImageUrl($item['code']);
            $allCreditcard[$item['code']] = $item;
        }

        $allowed = explode(',', (string)$this->getAllowedCreditcards($store));
        $cards = [];
        foreach ($allowed as $value) {
            if (isset($allCreditcard[$value])) {
                $cards[] = $allCreditcard[$value];
            }
        }

        usort($cards, function ($cardA, $cardB) {
            return $cardA['sort'] - $cardB['sort'];
        });

        return $cards;
    }

    /**
     * Generate the url to the desired asset.
     *
     * @param string $imgName
     * @param string $extension
     *
     * @return string
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter) The card logos are always SVG; the signature is the parent's
     */
    public function getImageUrl($imgName, string $extension = 'png')
    {
        if ($imgName === 'cartebleuevisa') {
            $imgName = 'cartebleue';
        }

        return parent::getImageUrl("creditcards/{$imgName}", "svg");
    }

    /**
     * Get card name by card code
     *
     * @param string|null $cardType
     * @return string|null
     */
    public function getCardName($cardType): ?string
    {
        if (empty($cardType)) {
            return null;
        }

        foreach ($this->getIssuers() as $card) {
            if (strtolower((string)$card['code']) === strtolower((string)$cardType)) {
                return $card['name'];
            }
        }

        return null;
    }

    /**
     * Get card code by card name
     *
     * @param string|null $cardName
     *
     * @return string|null
     */
    public function getCardCode($cardName): ?string
    {
        if (empty($cardName)) {
            return null;
        }

        foreach ($this->getIssuers() as $card) {
            if (strtolower((string)$card['name']) === strtolower((string)$cardName)) {
                return $card['code'];
            }
        }

        return null;
    }

    /**
     * Retrieve the sorted order of the credit card types to display on the checkout page
     *
     * @param int|string|null $storeId
     *
     * @return ?string
     */
    public function getSortedIssuers($storeId = null): ?string
    {
        $sortedIssuers = $this->getMethodConfigValue(self::XPATH_SORTED_ISSUERS, $storeId);

        // Convert __EMPTY__ placeholder back to empty string
        if ($sortedIssuers === '__EMPTY__') {
            return '';
        }

        return $sortedIssuers;
    }

    /**
     * Get the list with allowed credit cards
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getAllowedCreditcards($store = null)
    {
        return $this->scopeConfig->getValue(
            self::XPATH_CREDITCARD_ALLOWED_CREDITCARDS,
            ScopeInterface::SCOPE_STORE,
            $store
        );
    }

    /**
     * Selection type radio checkbox or drop down
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getSelectionType($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_SELECTION_TYPE, $store);
    }

    /**
     * Get Payment Flow - Order vs Authorize/Capture
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getPaymentFlow($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_PAYMENT_FLOW, $store);
    }

    /**
     * Credit cards are displayed separately in the checkout.
     *
     * @param int|string|null $storeId
     *
     * @return string
     */
    public function isGroupCreditcards($storeId = null): string
    {
        return (bool)$this->getMethodConfigValue(self::XPATH_CREDITCARD_GROUP_CREDITCARD, $storeId);
    }

    /**
     * Hold orders which have no MasterCard SecureCode.
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getMastercardUnsecureHold($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_CREDITCARD_MASTERCARD_UNSECURE_HOLD, $store);
    }

    /**
     * Hold orders which have no Visa SecureCode.
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getVisaUnsecureHold($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_CREDITCARD_VISA_UNSECURE_HOLD, $store);
    }

    /**
     * Hold orders which have no Maestro SecureCode.
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getMaestroUnsecureHold($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_CREDITCARD_MAESTRO_UNSECURE_HOLD, $store);
    }

    /**
     * Get the Dankort unsecure hold setting.
     *
     * @param null|int|string $store
     *
     * @return mixed
     */
    public function getDankortUnsecureHold($store = null)
    {
        return $this->getMethodConfigValue(self::XPATH_CREDITCARD_DANKORT_UNSECURE_HOLD, $store);
    }

    /**
     * Get the configured credit card payment fee.
     *
     * @param int|null $storeId
     *
     * @return float
     */
    public function getPaymentFee($storeId = null)
    {
        $paymentFee = $this->scopeConfig->getValue(
            self::XPATH_CREDITCARD_PAYMENT_FEE,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $paymentFee ?: 0;
    }
}
