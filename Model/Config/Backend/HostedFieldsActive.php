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

use Buckaroo\Magento2\Model\Config\HostedFieldsScopeConfig;
use Buckaroo\Magento2\Model\Config\Source\Enablemode;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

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

    /**
     * @var HostedFieldsScopeConfig
     */
    private HostedFieldsScopeConfig $hostedFieldsConfig;

    /**
     * @param Context                 $context
     * @param Registry                $registry
     * @param ScopeConfigInterface    $config
     * @param TypeListInterface       $cacheTypeList
     * @param HostedFieldsScopeConfig $hostedFieldsConfig
     * @param AbstractResource|null   $resource
     * @param AbstractDb|null         $resourceCollection
     * @param array                   $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        HostedFieldsScopeConfig $hostedFieldsConfig,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->hostedFieldsConfig = $hostedFieldsConfig;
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
            return $this->hostedFieldsConfig->hasValue(
                $this->hostedFieldsConfig->getScopeValue($field, $this->getScope(), $this->getScopeCode(), $this->getScopeId())
            );
        }

        $value = $fieldsetData[$field];

        // "Use Default / Use Website" is checked: the field posts no value and inherits from the parent scope.
        if ($value === null) {
            return $this->hostedFieldsConfig->hasValue(
                $this->hostedFieldsConfig->getParentScopeValue($field, $this->getScope(), (int)$this->getScopeId())
            );
        }

        // An obscured value ("******") means the already saved value is kept, so it is filled.
        return $this->hostedFieldsConfig->hasValue($value);
    }
}
