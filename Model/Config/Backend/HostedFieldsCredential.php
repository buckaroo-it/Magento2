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
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Phrase;
use Magento\Framework\Registry;

/**
 * Backend model for the Hosted Fields Client ID and Client Secret fields.
 *
 * Rejects saving a credential as empty on a scope that inherits Hosted Fields as on from a parent scope: the
 * "Enable Credit and Debit Cards (Hosted Fields)" mode as Test or Live, or the setting a subclass names in ACTIVE_FIELD.
 * When that setting is saved on the same scope, HostedFieldsActive validates the credentials instead.
 */
class HostedFieldsCredential extends Encrypted
{
    /**
     * Setting in the same group that turns Hosted Fields on
     */
    protected const ACTIVE_FIELD = 'active';

    /**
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
     * Validate that the credential is not emptied while the inherited mode is Test or Live
     *
     * @throws LocalizedException
     *
     * @return void
     */
    public function beforeSave()
    {
        if (!$this->hostedFieldsConfig->hasValue($this->getValue()) && $this->isInheritedModeEnabled()) {
            throw new LocalizedException($this->getMissingCredentialMessage());
        }

        parent::beforeSave();
    }

    /**
     * Error shown when a credential is emptied while the inherited Hosted Fields setting is on
     *
     * @return Phrase
     */
    protected function getMissingCredentialMessage(): Phrase
    {
        return __('Enter the Buckaroo Hosted Fields Client ID and Client Secret, or let them inherit from the parent scope, while Credit and Debit Cards (Hosted Fields) is set to Test or Live for this scope.');
    }

    /**
     * Whether the Hosted Fields setting this scope inherits, or runs with when saved outside the form, is on
     *
     * @return bool
     */
    private function isInheritedModeEnabled(): bool
    {
        $fieldsetData = $this->getData('fieldset_data');

        if (is_array($fieldsetData) && array_key_exists(static::ACTIVE_FIELD, $fieldsetData)) {
            // The mode is saved on this scope, so HostedFieldsActive validates the credentials.
            if ($fieldsetData[static::ACTIVE_FIELD] !== null) {
                return false;
            }

            // "Use Default / Use Website" is checked for the mode: it inherits from the parent scope.
            $mode = $this->hostedFieldsConfig->getParentScopeValue(
                static::ACTIVE_FIELD,
                $this->getScope(),
                (int)$this->getScopeId()
            );
        } else {
            // Not part of the submitted form (e.g. saved from CLI): use the mode this scope resolves to.
            $mode = $this->hostedFieldsConfig->getScopeValue(
                static::ACTIVE_FIELD,
                $this->getScope(),
                $this->getScopeCode(),
                $this->getScopeId()
            );
        }

        // Off (and No, for a Yes/No setting) is stored as 0; Test, Live and Yes turn Hosted Fields on.
        return (int)$mode !== Enablemode::ENABLE_OFF;
    }
}
