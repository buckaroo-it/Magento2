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

namespace Buckaroo\Magento2\Model\Config\Backend;

use Buckaroo\Magento2\Model\Config\Source\Enablemode;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Backend model for the "Enable Credit and Debit Cards (Hosted Fields)" field.
 *
 * Rejects saving the mode as Test or Live while the Hosted Fields Client ID or Client Secret is empty
 * for the scope being saved. Masked (already saved) values and values inherited from a parent scope count as filled.
 */
class HostedFieldsActive extends Value
{
    public const CREDENTIAL_FIELDS = [
        'hosted_fields_client_id',
        'hosted_fields_client_secret',
    ];

    private const CONFIG_PATH_PREFIX = 'payment/buckaroo_magento2_creditcards/';

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @param Context               $context
     * @param Registry              $registry
     * @param ScopeConfigInterface  $config
     * @param TypeListInterface     $cacheTypeList
     * @param StoreManagerInterface $storeManager
     * @param AbstractResource|null $resource
     * @param AbstractDb|null       $resourceCollection
     * @param array                 $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        StoreManagerInterface $storeManager,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->storeManager = $storeManager;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Validate that the Hosted Fields credentials are filled when the method is enabled
     *
     * @throws LocalizedException
     *
     * @return $this
     */
    public function beforeSave()
    {
        $mode = (int)$this->getValue();

        if (in_array($mode, [Enablemode::ENABLE_TEST, Enablemode::ENABLE_LIVE], true)) {
            foreach (self::CREDENTIAL_FIELDS as $field) {
                if (!$this->isCredentialFilled($field)) {
                    throw new LocalizedException(
                        __('Enter the Buckaroo Hosted Fields Client ID and Client Secret before setting Credit and Debit Cards (Hosted Fields) to Test or Live.')
                    );
                }
            }
        }

        return parent::beforeSave();
    }

    /**
     * Check whether a credential resolves to a non-empty value for the scope being saved
     *
     * @param string $field
     *
     * @return bool
     */
    private function isCredentialFilled(string $field): bool
    {
        $fieldsetData = $this->getData('fieldset_data');

        // Not part of the submitted form (e.g. saved from CLI): use the stored value for this scope.
        if (!is_array($fieldsetData) || !array_key_exists($field, $fieldsetData)) {
            return $this->hasValue($this->getStoredValue($field, $this->getScope(), $this->getScopeIdentifier()));
        }

        $value = $fieldsetData[$field];

        // "Use Default / Use Website" is checked: the field posts no value and inherits from the parent scope.
        if ($value === null) {
            return $this->hasValue($this->getParentScopeValue($field));
        }

        // An obscured value ("******") means the already saved value is kept, so it is filled.
        return $this->hasValue($value);
    }

    /**
     * Get the value a field inherits from the scope above the one being saved
     *
     * @param string $field
     *
     * @return mixed
     */
    private function getParentScopeValue(string $field)
    {
        $scope = $this->getScope();

        if ($scope === ScopeInterface::SCOPE_STORES) {
            $websiteId = (int)$this->storeManager->getStore((int)$this->getScopeId())->getWebsiteId();
            return $this->getStoredValue($field, ScopeInterface::SCOPE_WEBSITES, $websiteId);
        }

        if ($scope === ScopeInterface::SCOPE_WEBSITES) {
            return $this->getStoredValue($field, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null);
        }

        return null;
    }

    /**
     * Read a credential from config for the given scope
     *
     * @param string          $field
     * @param string|null     $scope
     * @param int|string|null $scopeCode
     *
     * @return mixed
     */
    private function getStoredValue(string $field, ?string $scope, $scopeCode)
    {
        return $this->_config->getValue(
            self::CONFIG_PATH_PREFIX . $field,
            $scope ?: ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            $scopeCode
        );
    }

    /**
     * Get the identifier of the scope being saved
     *
     * @return int|string|null
     */
    private function getScopeIdentifier()
    {
        if ($this->getScope() === ScopeConfigInterface::SCOPE_TYPE_DEFAULT || !$this->getScope()) {
            return null;
        }

        return $this->getScopeCode() ?: (int)$this->getScopeId();
    }

    /**
     * Check whether a config value is non-empty after trimming
     *
     * @param mixed $value
     *
     * @return bool
     */
    private function hasValue($value): bool
    {
        return is_scalar($value) && trim((string)$value) !== '';
    }
}
