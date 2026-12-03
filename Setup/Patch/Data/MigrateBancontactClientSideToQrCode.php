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

namespace Buckaroo\Magento2\Setup\Patch\Data;

use Magento\Config\App\Config\Source\EnvironmentConfigSource;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;

/**
 * Keep the Bancontact QR code available where the Client Side setting offered it.
 *
 * The Bancontact Client Side setting showed both a card form and a QR code option in the checkout. The card form is
 * replaced by Hosted Fields and the QR code got its own setting, so every Client Side value moves, per scope, to the
 * QR code setting, unless that scope already has one. Hosted Fields stays off: it needs its own credentials, so a
 * merchant switches it on knowingly.
 *
 * Client Side may be saved in the database, kept in app/etc/config.php or env.php, or set through CONFIG__...
 * environment variables (pipeline and cloud deployments). As at runtime, an environment variable wins over the files
 * and the files win over the database. Files and variables are never written: the QR code setting is saved in the
 * database, and an old Client Side entry there is left unused.
 */
class MigrateBancontactClientSideToQrCode implements DataPatchInterface
{
    public const OLD_PATH = 'payment/buckaroo_magento2_mrcash/client_side';
    public const NEW_PATH = 'payment/buckaroo_magento2_mrcash/qr_code';

    private const SCOPE_DEFAULT = 'default';
    private const SCOPE_WEBSITES = 'websites';
    private const SCOPE_STORES = 'stores';

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    /**
     * @var EnvironmentConfigSource
     */
    private $environmentConfig;

    /**
     * @var WebsiteRepositoryInterface
     */
    private $websiteRepository;

    /**
     * @var StoreRepositoryInterface
     */
    private $storeRepository;

    /**
     * @param ModuleDataSetupInterface   $moduleDataSetup
     * @param DeploymentConfig           $deploymentConfig
     * @param EnvironmentConfigSource    $environmentConfig
     * @param WebsiteRepositoryInterface $websiteRepository
     * @param StoreRepositoryInterface   $storeRepository
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        DeploymentConfig $deploymentConfig,
        EnvironmentConfigSource $environmentConfig,
        WebsiteRepositoryInterface $websiteRepository,
        StoreRepositoryInterface $storeRepository
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->deploymentConfig = $deploymentConfig;
        $this->environmentConfig = $environmentConfig;
        $this->websiteRepository = $websiteRepository;
        $this->storeRepository = $storeRepository;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $this->moduleDataSetup->startSetup();

        $connection = $this->moduleDataSetup->getConnection();
        $configTable = $this->moduleDataSetup->getTable('core_config_data');

        $deployed = $this->getDeployedConfig();

        // Scopes that already have a QR code setting, in the database, the files or the environment.
        $alreadySet = $this->getDeployedValues($deployed, self::NEW_PATH);
        foreach ($connection->fetchAll(
            $connection->select()->from($configTable, ['scope', 'scope_id'])->where('path = ?', self::NEW_PATH)
        ) as $row) {
            $alreadySet[$row['scope'] . '/' . (int)$row['scope_id']] = true;
        }

        // Client Side per scope: the database value, overridden by the files and the environment.
        $clientSide = [];
        foreach ($connection->fetchAll(
            $connection->select()->from($configTable, ['scope', 'scope_id', 'value'])->where('path = ?', self::OLD_PATH)
        ) as $row) {
            $clientSide[$row['scope'] . '/' . (int)$row['scope_id']] = $row['value'];
        }
        $clientSide = $this->getDeployedValues($deployed, self::OLD_PATH) + $clientSide;

        $newRows = [];
        foreach ($clientSide as $scopeKey => $value) {
            if (isset($alreadySet[$scopeKey])) {
                continue;
            }

            [$scope, $scopeId] = explode('/', (string)$scopeKey);
            $newRows[] = [
                'scope'    => $scope,
                'scope_id' => (int)$scopeId,
                'path'     => self::NEW_PATH,
                'value'    => $value === null ? null : (string)$value,
            ];
        }

        if ($newRows) {
            $connection->insertMultiple($configTable, $newRows);
        }
        $connection->delete($configTable, ['path = ?' => self::OLD_PATH]);

        $this->moduleDataSetup->endSetup();

        return $this;
    }

    /**
     * System config from app/etc/config.php and env.php, overridden by CONFIG__... environment variables
     *
     * @return array
     */
    private function getDeployedConfig(): array
    {
        $files = $this->deploymentConfig->get('system');
        $environment = $this->environmentConfig->get();

        return array_replace_recursive(
            is_array($files) ? $files : [],
            is_array($environment) ? $environment : []
        );
    }

    /**
     * Values of a config path in the deployed config, keyed by "scope/scope id"
     *
     * Websites and store views are keyed by code there; unknown codes are skipped.
     *
     * @param array  $deployed
     * @param string $path
     *
     * @return array<string, mixed>
     */
    private function getDeployedValues(array $deployed, string $path): array
    {
        $values = [];

        $default = $this->getPathValue($deployed[self::SCOPE_DEFAULT] ?? null, $path);
        if ($default !== null) {
            $values[self::SCOPE_DEFAULT . '/0'] = $default;
        }

        foreach ([self::SCOPE_WEBSITES, self::SCOPE_STORES] as $scope) {
            foreach ((array)($deployed[$scope] ?? []) as $code => $config) {
                $value = $this->getPathValue($config, $path);
                $scopeId = $value === null ? null : $this->getScopeId($scope, (string)$code);
                if ($scopeId !== null) {
                    $values[$scope . '/' . $scopeId] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * Value of a slash-separated path in a nested config array
     *
     * @param mixed  $config
     * @param string $path
     *
     * @return mixed
     */
    private function getPathValue($config, string $path)
    {
        foreach (explode('/', $path) as $key) {
            if (!is_array($config) || !array_key_exists($key, $config)) {
                return null;
            }
            $config = $config[$key];
        }

        return $config;
    }

    /**
     * Id of a website or store view by its code
     *
     * @param string $scope
     * @param string $code
     *
     * @return int|null
     */
    private function getScopeId(string $scope, string $code): ?int
    {
        try {
            $entity = $scope === self::SCOPE_WEBSITES
                ? $this->websiteRepository->get($code)
                : $this->storeRepository->get($code);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        return (int)$entity->getId();
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
