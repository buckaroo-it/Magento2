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
 * Client Side may be saved in the database or kept in app/etc/config.php or env.php (pipeline deployments). A value
 * in those files wins over the database, as it does at runtime. The files are never written: the QR code setting is
 * saved in the database, and the old Client Side entry in a file is left unused.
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
     * @param WebsiteRepositoryInterface $websiteRepository
     * @param StoreRepositoryInterface   $storeRepository
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        DeploymentConfig $deploymentConfig,
        WebsiteRepositoryInterface $websiteRepository,
        StoreRepositoryInterface $storeRepository
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->deploymentConfig = $deploymentConfig;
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

        // Scopes that already have a QR code setting, in the database or in the files.
        $alreadySet = $this->getFileValues(self::NEW_PATH);
        foreach ($connection->fetchAll(
            $connection->select()->from($configTable, ['scope', 'scope_id'])->where('path = ?', self::NEW_PATH)
        ) as $row) {
            $alreadySet[$row['scope'] . '/' . (int)$row['scope_id']] = true;
        }

        // Client Side per scope: the database value, overridden by a value in the files.
        $clientSide = [];
        foreach ($connection->fetchAll(
            $connection->select()->from($configTable, ['scope', 'scope_id', 'value'])->where('path = ?', self::OLD_PATH)
        ) as $row) {
            $clientSide[$row['scope'] . '/' . (int)$row['scope_id']] = $row['value'];
        }
        $clientSide = $this->getFileValues(self::OLD_PATH) + $clientSide;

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
     * Values of a config path in app/etc/config.php and env.php, keyed by "scope/scope id"
     *
     * Websites and store views are keyed by code there; unknown codes are skipped.
     *
     * @param string $path
     *
     * @return array<string, mixed>
     */
    private function getFileValues(string $path): array
    {
        $values = [];

        $default = $this->deploymentConfig->get('system/' . self::SCOPE_DEFAULT . '/' . $path);
        if ($default !== null) {
            $values[self::SCOPE_DEFAULT . '/0'] = $default;
        }

        foreach ([self::SCOPE_WEBSITES, self::SCOPE_STORES] as $scope) {
            $scopes = $this->deploymentConfig->get('system/' . $scope);
            if (!is_array($scopes)) {
                continue;
            }

            foreach (array_keys($scopes) as $code) {
                $value = $this->deploymentConfig->get('system/' . $scope . '/' . $code . '/' . $path);
                $scopeId = $value === null ? null : $this->getScopeId($scope, (string)$code);
                if ($scopeId !== null) {
                    $values[$scope . '/' . $scopeId] = $value;
                }
            }
        }

        return $values;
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
