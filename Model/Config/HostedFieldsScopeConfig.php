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

namespace Buckaroo\Magento2\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Reads the Hosted Fields settings of a payment method for the scope a config save runs on and for its parent scope
 *
 * Reads the Credit and Debit Cards settings unless another payment method's config path prefix is injected.
 */
class HostedFieldsScopeConfig
{
    public const CONFIG_PATH_PREFIX = 'payment/buckaroo_magento2_creditcards/';

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var string
     */
    private string $configPathPrefix;

    /**
     * @param ScopeConfigInterface  $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param string                $configPathPrefix
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        string $configPathPrefix = self::CONFIG_PATH_PREFIX
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
        $this->configPathPrefix = $configPathPrefix;
    }

    /**
     * Read a Hosted Fields setting for the given scope
     *
     * @param string          $field
     * @param string|null     $scope
     * @param int|string|null $scopeCode
     *
     * @return mixed
     */
    public function getValue(string $field, ?string $scope, $scopeCode)
    {
        return $this->scopeConfig->getValue(
            $this->configPathPrefix . $field,
            $scope ?: ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            $scopeCode
        );
    }

    /**
     * Read the value a Hosted Fields setting resolves to on the scope a config save runs on
     *
     * @param string          $field
     * @param string|null     $scope
     * @param int|string|null $scopeCode
     * @param int|string|null $scopeId
     *
     * @return mixed
     */
    public function getScopeValue(string $field, ?string $scope, $scopeCode, $scopeId)
    {
        if (!$scope || $scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT) {
            return $this->getValue($field, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null);
        }

        return $this->getValue($field, $scope, $scopeCode ?: (int)$scopeId);
    }

    /**
     * Get the value a Hosted Fields setting inherits from the scope above the given one
     *
     * @param string      $field
     * @param string|null $scope
     * @param int|null    $scopeId
     *
     * @return mixed
     */
    public function getParentScopeValue(string $field, ?string $scope, ?int $scopeId)
    {
        if ($scope === ScopeInterface::SCOPE_STORES) {
            $websiteId = (int)$this->storeManager->getStore((int)$scopeId)->getWebsiteId();
            return $this->getValue($field, ScopeInterface::SCOPE_WEBSITES, $websiteId);
        }

        if ($scope === ScopeInterface::SCOPE_WEBSITES) {
            return $this->getValue($field, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null);
        }

        return null;
    }

    /**
     * Check whether a config value is non-empty after trimming
     *
     * @param mixed $value
     *
     * @return bool
     */
    public function hasValue($value): bool
    {
        return is_scalar($value) && trim((string)$value) !== '';
    }
}
