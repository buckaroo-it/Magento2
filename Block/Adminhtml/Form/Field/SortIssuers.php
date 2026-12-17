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

namespace Buckaroo\Magento2\Block\Adminhtml\Form\Field;

use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Model\ConfigProvider\Method\ConfigProviderInterface;
use Buckaroo\Magento2\Model\ConfigProvider\Factory as ConfigProviderFactory;
use Buckaroo\Magento2\Service\Config\AdminConfigScope;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\Element\AbstractElement;

class SortIssuers extends Field
{
    /**
     * Template path
     *
     * @var string
     */
    protected $_template = 'Buckaroo_Magento2::form/field/sort_issuers.phtml';

    /**
     * @var array
     */
    protected $configuration = [];

    /**
     * @var array
     */
    protected $issuers = [];

    /**
     * @var ConfigProviderFactory
     */
    protected $configProviderFactory;

    /**
     * @var ?ConfigProviderInterface
     */
    protected $configProvider = null;

    /**
     * @var AdminConfigScope
     */
    private $adminConfigScope;

    /**
     * Config path of the allowed cards field next to the sort field
     *
     * @var string|null
     */
    private $allowedConfigPath = null;

    /**
     * @param Context               $context
     * @param ConfigProviderFactory $configProviderFactory
     * @param array                 $data
     * @param AdminConfigScope|null $adminConfigScope
     */
    public function __construct(
        Context $context,
        ConfigProviderFactory $configProviderFactory,
        array $data = [],
        ?AdminConfigScope $adminConfigScope = null
    ) {
        $this->configProviderFactory = $configProviderFactory;
        $this->adminConfigScope = $adminConfigScope
            ?? ObjectManager::getInstance()->get(AdminConfigScope::class);
        parent::__construct($context, $data);
    }

    /**
     * Return element html
     *
     * @param AbstractElement $element
     *
     * @throws Exception
     *
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element)
    {
        $this->configuration = [];
        $this->issuers = [];
        $this->allowedConfigPath = null;
        $this->configuration['name'] = $element->getName();
        // Already read at the scope being edited, including what it inherits
        $this->configuration['value'] = (string)$element->getData('value');
        $this->configuration['ccInherit'] = str_replace('value', 'inherit', $element->getName());
        $this->configuration['selector'] = $this->getSelector($element->getName());
        $fieldConfig = $element->getData('field_config');
        $configPath = $fieldConfig['config_path'] ?? null;

        if ($configPath) {
            $pathParts = explode('/', $configPath);

            // The group ID should be the second element in the array
            $groupId = $pathParts[1] ?? null;
            $providerType = str_replace('buckaroo_magento2_', '', $groupId);
            $this->configuration['providerType'] = $providerType;

            $this->configProvider = $this->configProviderFactory->get($providerType);
            $this->allowedConfigPath = $this->getSelector($configPath);
        }

        return $this->_toHtml();
    }

    /**
     * Return the issuers provided by the config provider.
     *
     * @return array
     */
    public function getIssuers(): array
    {
        if (!empty($this->issuers)) {
            return $this->issuers;
        }

        if ($this->configProvider && method_exists($this->configProvider, 'getAllIssuers')) {
            $this->issuers = $this->configProvider->getAllIssuers(
                $this->adminConfigScope->getStoreId(),
                $this->getAllowedCodesOfEditedScope()
            );
        }

        return $this->issuers;
    }

    /**
     * The cards allowed at the scope being edited (default, website or store view), including what it inherits
     *
     * @return string|null Null when the allowed cards field is unknown
     */
    private function getAllowedCodesOfEditedScope(): ?string
    {
        if ($this->allowedConfigPath === null) {
            return null;
        }

        [$scopeType, $scopeId] = $this->adminConfigScope->getScope();

        return (string)$this->_scopeConfig->getValue($this->allowedConfigPath, $scopeType, $scopeId);
    }

    /**
     * Return the formatted, sorted issuers from the config provider.
     *
     * @return array
     */
    public function getSortedIssuers(): array
    {
        if (!empty($this->issuers)) {
            return $this->issuers;
        }

        if ($this->configProvider && method_exists($this->configProvider, 'formatIssuers')) {
            return $this->configProvider->formatIssuers($this->adminConfigScope->getStoreId());
        }

        return [];
    }

    /**
     * Return the sorted issuer codes as a comma-separated string.
     *
     * @return string
     */
    public function getSortedIssuerCodes()
    {
        // The element's value is the sort order of the scope being edited
        $sortedIssuerCodes = $this->configuration['value'] ?? '';
        if ($sortedIssuerCodes === '__EMPTY__') {
            $sortedIssuerCodes = '';
        }

        if ($sortedIssuerCodes === '') {
            $sortedIssuerCodes = implode(',', array_column($this->getIssuers(), 'code'));
        }

        return $sortedIssuerCodes;
    }

    /**
     * Build the allowed-issuers element name or config path from the sorted-issuers one.
     *
     * @param string $elementName
     *
     * @return string
     */
    private function getSelector($elementName)
    {
        $selector = str_replace('sorted_issuers', 'allowed_issuers', $elementName);
        $selector = str_replace('sorted_giftcards', 'allowed_giftcards', $selector);

        return $selector;
    }

    /**
     * Return the configuration for the given element name, or the full configuration.
     *
     * @param string $elementName
     *
     * @return mixed
     */
    public function getConfiguration($elementName = '')
    {
        return $this->configuration[$elementName] ?? $this->configuration;
    }
}
