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
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * A Bancontact Hosted Fields credential cannot be emptied while Bancontact Hosted Fields is on for the scope
 *
 * When the Hosted Fields setting is saved on the same scope, BancontactHostedFields checks the credentials. This
 * covers the scope that inherits Hosted Fields = Yes, and a save outside the admin form.
 */
class BancontactHostedFieldsCredential extends Encrypted
{
    private const HOSTED_FIELDS_FIELD = 'hosted_fields';

    /**
     * Reads the Bancontact settings (BancontactHostedFieldsScopeConfig in di.xml)
     *
     * @var HostedFieldsScopeConfig
     */
    private HostedFieldsScopeConfig $hostedFieldsConfig;

    /**
     * @param Context                 $context
     * @param Registry                $registry
     * @param ScopeConfigInterface    $config
     * @param TypeListInterface       $cacheTypeList
     * @param EncryptorInterface      $encryptor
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
        EncryptorInterface $encryptor,
        HostedFieldsScopeConfig $hostedFieldsConfig,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->hostedFieldsConfig = $hostedFieldsConfig;
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $encryptor,
            $resource,
            $resourceCollection,
            $data
        );
    }

    /**
     * Refuse an empty credential while the Hosted Fields setting this scope inherits or runs with is on
     *
     * @throws LocalizedException
     *
     * @return void
     */
    public function beforeSave()
    {
        if (!$this->hostedFieldsConfig->hasValue($this->getValue()) && $this->isInheritedHostedFieldsEnabled()) {
            throw new LocalizedException(
                __('Enter the Buckaroo Hosted Fields Client ID and Client Secret, or let them inherit from the parent scope, while Bancontact Hosted Fields is enabled for this scope.')
            );
        }

        parent::beforeSave();
    }

    /**
     * Whether the Hosted Fields setting this scope inherits, or runs with when saved outside the form, is on
     *
     * @return bool
     */
    private function isInheritedHostedFieldsEnabled(): bool
    {
        $fieldsetData = $this->getData('fieldset_data');

        if (is_array($fieldsetData) && array_key_exists(self::HOSTED_FIELDS_FIELD, $fieldsetData)) {
            // The setting is saved on this scope, so BancontactHostedFields checks the credentials.
            if ($fieldsetData[self::HOSTED_FIELDS_FIELD] !== null) {
                return false;
            }

            // "Use Default / Use Website" is checked for the setting: it inherits from the parent scope.
            $enabled = $this->hostedFieldsConfig->getParentScopeValue(
                self::HOSTED_FIELDS_FIELD,
                $this->getScope(),
                (int)$this->getScopeId()
            );
        } else {
            // Not part of the submitted form (e.g. saved from CLI or an import): use what this scope resolves to.
            $enabled = $this->hostedFieldsConfig->getScopeValue(
                self::HOSTED_FIELDS_FIELD,
                $this->getScope(),
                $this->getScopeCode(),
                $this->getScopeId()
            );
        }

        return (int)$enabled === 1;
    }
}
