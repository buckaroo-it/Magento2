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

namespace Buckaroo\Magento2\Test\Unit\Model\Config\Backend;

use Buckaroo\Magento2\Model\Config\Backend\BancontactHostedFieldsActive;
use Buckaroo\Magento2\Model\Config\HostedFieldsScopeConfig;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class BancontactHostedFieldsActiveTest extends BaseTest
{
    private const PREFIX = 'payment/buckaroo_magento2_mrcash/';
    private const ERROR_MESSAGE = 'Enter the Buckaroo Hosted Fields Client ID and Client Secret before enabling'
        . ' Hosted Fields for Bancontact.';

    protected $instanceClass = BancontactHostedFieldsActive::class;

    /**
     * @var ScopeConfigInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $scopeConfig;

    public function setUp(): void
    {
        parent::setUp();

        $this->scopeConfig = $this->getMockForAbstractClass(ScopeConfigInterface::class);
    }

    public function testYesWithEmptyCredentialsIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $this->createInstance('1', ['hosted_fields_client_id' => '', 'hosted_fields_client_secret' => ''])->beforeSave();
    }

    public function testNoWithEmptyCredentialsIsAccepted(): void
    {
        $instance = $this->createInstance('0', ['hosted_fields_client_id' => '', 'hosted_fields_client_secret' => '']);

        $this->assertSame($instance, $instance->beforeSave());
    }

    public function testYesWithFilledCredentialsIsAccepted(): void
    {
        $instance = $this->createInstance('1', ['hosted_fields_client_id' => 'id', 'hosted_fields_client_secret' => '******']);

        $this->assertSame($instance, $instance->beforeSave());
    }

    public function testCredentialsInheritedFromDefaultAreReadFromTheBancontactSettings(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::PREFIX . 'hosted_fields_client_id', 'default', null, 'enc-id'],
            [self::PREFIX . 'hosted_fields_client_secret', 'default', null, 'enc-secret'],
        ]);

        $instance = $this->createInstance(
            '1',
            ['hosted_fields_client_id' => null, 'hosted_fields_client_secret' => null],
            'websites',
            1
        );

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * @param string $value
     * @param array  $fieldsetData
     * @param string $scope
     * @param int    $scopeId
     *
     * @return BancontactHostedFieldsActive
     */
    private function createInstance(string $value, array $fieldsetData, string $scope = 'default', int $scopeId = 0)
    {
        $instance = $this->getInstance([
            'config'             => $this->scopeConfig,
            'hostedFieldsConfig' => new HostedFieldsScopeConfig(
                $this->scopeConfig,
                $this->getMockForAbstractClass(StoreManagerInterface::class),
                self::PREFIX
            ),
        ]);

        $instance->setValue($value);
        $instance->setScope($scope);
        $instance->setScopeId($scopeId);
        $instance->setData('fieldset_data', $fieldsetData);

        return $instance;
    }
}
