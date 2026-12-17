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
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Give the Bank Transfer payment instruction email its own setting.
 *
 * Both "Send Payment Instruction Email" and "Send Order Confirmation Email" used to be stored in
 * payment/buckaroo_magento2_transfer/order_email, so one always overwrote the other on save.
 * The payment instruction email now has its own path. This patch copies the stored order_email
 * value of every scope to that path, so each shop keeps sending exactly the emails it sends today.
 * A value locked in app/etc (config:set --lock-env or --lock-config) or in a CONFIG__ environment
 * variable overrides the stored one, so that value is copied instead for its scope.
 */
class MigrateTransferPaymentInstructionEmail implements DataPatchInterface
{
    public const OLD_PATH = 'payment/buckaroo_magento2_transfer/order_email';
    public const NEW_PATH = 'payment/buckaroo_magento2_transfer/payment_instruction_email';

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
    private $environmentConfigSource;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param DeploymentConfig         $deploymentConfig
     * @param EnvironmentConfigSource  $environmentConfigSource
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        DeploymentConfig $deploymentConfig,
        EnvironmentConfigSource $environmentConfigSource
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->deploymentConfig = $deploymentConfig;
        $this->environmentConfigSource = $environmentConfigSource;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $this->moduleDataSetup->startSetup();

        $connection = $this->moduleDataSetup->getConnection();
        $configTable = $this->moduleDataSetup->getTable('core_config_data');

        $currentRows = $connection->fetchAll(
            $connection->select()
                ->from($configTable, ['scope', 'scope_id', 'value'])
                ->where('path = ?', self::OLD_PATH)
        );

        $alreadySet = [];
        foreach ($connection->fetchAll(
            $connection->select()
                ->from($configTable, ['scope', 'scope_id'])
                ->where('path = ?', self::NEW_PATH)
        ) as $row) {
            $alreadySet[$row['scope'] . '/' . (int)$row['scope_id']] = true;
        }

        $values = [];
        foreach ($currentRows as $row) {
            $values[$row['scope'] . '/' . (int)$row['scope_id']] = [$row['scope'], (int)$row['scope_id'], $row['value']];
        }
        // A value locked in app/etc or the environment wins over the stored one, as it does when the setting is read
        foreach ($this->getLockedValues($connection) as $key => $value) {
            $values[$key] = $value;
        }

        $newRows = [];
        foreach ($values as $key => [$scope, $scopeId, $value]) {
            if (isset($alreadySet[$key])) {
                continue;
            }
            $newRows[] = [
                'scope'    => $scope,
                'scope_id' => $scopeId,
                'path'     => self::NEW_PATH,
                'value'    => $value,
            ];
        }

        if ($newRows) {
            $connection->insertMultiple($configTable, $newRows);
        }

        $this->moduleDataSetup->endSetup();

        return $this;
    }

    /**
     * The order_email values locked in app/etc/env.php, app/etc/config.php or CONFIG__ environment
     * variables, keyed by "scope/scope_id". An environment variable wins over app/etc, as it does
     * when the setting is read.
     *
     * @param AdapterInterface $connection
     *
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    private function getLockedValues(AdapterInterface $connection): array
    {
        $system = $this->getLockedConfig();
        if (!$system) {
            return [];
        }

        $values = [];
        $default = $this->readOrderEmail($system['default'] ?? null);
        if ($default !== null) {
            $values['default/0'] = ['default', 0, $default];
        }

        $scopeTables = [
            'websites' => ['store_website', 'website_id'],
            'stores'   => ['store', 'store_id'],
        ];
        foreach ($scopeTables as $scope => [$table, $idColumn]) {
            if (empty($system[$scope]) || !is_array($system[$scope])) {
                continue;
            }
            // app/etc and the environment name websites and store views by code
            $idsByCode = $connection->fetchPairs(
                $connection->select()->from($this->moduleDataSetup->getTable($table), ['code', $idColumn])
            );
            foreach ($system[$scope] as $code => $scopeConfig) {
                $value = $this->readOrderEmail($scopeConfig);
                if ($value === null || !isset($idsByCode[$code])) {
                    continue;
                }
                $scopeId = (int)$idsByCode[$code];
                $values[$scope . '/' . $scopeId] = [$scope, $scopeId, $value];
            }
        }

        return $values;
    }

    /**
     * The "system" config locked in app/etc, with the CONFIG__ environment variables applied over it
     *
     * @return array
     */
    private function getLockedConfig(): array
    {
        $system = $this->deploymentConfig->get('system');
        $system = is_array($system) ? $system : [];
        $environment = $this->environmentConfigSource->get();

        return is_array($environment) && $environment ? array_replace_recursive($system, $environment) : $system;
    }

    /**
     * The order_email value in one scope's app/etc config, or null when it is not set there
     *
     * @param mixed $scopeConfig
     *
     * @return string|null
     */
    private function readOrderEmail($scopeConfig): ?string
    {
        $value = $scopeConfig;
        foreach (explode('/', self::OLD_PATH) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string)$value : null;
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
