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

use Buckaroo\Magento2\Model\Config\Backend\BancontactHostedFields;
use Buckaroo\Magento2\Model\Config\HostedFieldsScopeConfig;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Bancontact Hosted Fields can only be switched on with its own Client ID and Client Secret.
 */
class BancontactHostedFieldsTest extends BaseTest
{
    private const PREFIX = 'payment/buckaroo_magento2_mrcash/';
    private const ERROR_MESSAGE = 'Enter the Buckaroo Hosted Fields Client ID and Client Secret before enabling'
        . ' Bancontact Hosted Fields.';

    protected $instanceClass = BancontactHostedFields::class;

    /**
     * @var ScopeConfigInterface|MockObject
     */
    private $scopeConfig;

    public function setUp(): void
    {
        parent::setUp();

        $this->scopeConfig = $this->getMockForAbstractClass(ScopeConfigInterface::class);
    }

    /**
     * @param string|int $value
     * @param array|null $fieldsetData
     * @param string     $scope
     * @param int        $scopeId
     *
     * @return BancontactHostedFields
     */
    private function createInstance($value, ?array $fieldsetData, string $scope = 'default', int $scopeId = 0)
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

        if ($fieldsetData !== null) {
            $instance->setData('fieldset_data', $fieldsetData);
        }

        return $instance;
    }

    public static function emptyCredentialsProvider(): array
    {
        return [
            'both empty'      => ['', ''],
            'client id empty' => ['', 'secret'],
            'secret empty'    => ['client-id', ''],
            'whitespace only' => ['   ', 'secret'],
        ];
    }

    #[DataProvider('emptyCredentialsProvider')]
    public function testEnablingWithoutCredentialsIsRejected(string $clientId, string $secret): void
    {
        $instance = $this->createInstance('1', [
            'hosted_fields'               => '1',
            'hosted_fields_client_id'     => $clientId,
            'hosted_fields_client_secret' => $secret,
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    public function testDisabledWithoutCredentialsIsAccepted(): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance('0', [
            'hosted_fields'               => '0',
            'hosted_fields_client_id'     => '',
            'hosted_fields_client_secret' => '',
        ]);

        $this->assertSame($instance, $instance->beforeSave());
    }

    public static function filledCredentialsProvider(): array
    {
        return [
            'entered' => ['client-id', 'secret'],
            'kept'    => ['******', '******'],
        ];
    }

    #[DataProvider('filledCredentialsProvider')]
    public function testEnablingWithCredentialsIsAccepted(string $clientId, string $secret): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance('1', [
            'hosted_fields'               => '1',
            'hosted_fields_client_id'     => $clientId,
            'hosted_fields_client_secret' => $secret,
        ]);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * Inherited ("Use Default") credentials are read from Bancontact's own parent scope settings.
     */
    public function testInheritedBancontactCredentialsAreAccepted(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::PREFIX . 'hosted_fields_client_id', 'default', null, 'encrypted-id'],
            [self::PREFIX . 'hosted_fields_client_secret', 'default', null, 'encrypted-secret'],
        ]);

        $instance = $this->createInstance('1', [
            'hosted_fields'               => '1',
            'hosted_fields_client_id'     => null,
            'hosted_fields_client_secret' => null,
        ], 'websites', 1);

        $this->assertSame($instance, $instance->beforeSave());
    }

    public function testInheritedCredentialsMissingAtTheParentAreRejected(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        $instance = $this->createInstance('1', [
            'hosted_fields'               => '1',
            'hosted_fields_client_id'     => null,
            'hosted_fields_client_secret' => null,
        ], 'websites', 1);

        $this->expectException(LocalizedException::class);
        $instance->beforeSave();
    }

    /**
     * Saved outside the admin form (e.g. from the CLI): the stored Bancontact credentials of the scope count.
     */
    public function testStoredCredentialsCountWithoutAForm(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::PREFIX . 'hosted_fields_client_id', 'default', null, 'encrypted-id'],
            [self::PREFIX . 'hosted_fields_client_secret', 'default', null, ''],
        ]);

        $this->expectException(LocalizedException::class);
        $this->createInstance(1, null)->beforeSave();
    }
}
