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

use Buckaroo\Magento2\Model\Config\Backend\HostedFieldsActive;
use Buckaroo\Magento2\Model\Config\HostedFieldsScopeConfig;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class HostedFieldsActiveTest extends BaseTest
{
    private const CLIENT_ID_PATH = 'payment/buckaroo_magento2_creditcards/hosted_fields_client_id';
    private const CLIENT_SECRET_PATH = 'payment/buckaroo_magento2_creditcards/hosted_fields_client_secret';
    private const ERROR_MESSAGE = 'Enter the Buckaroo Hosted Fields Client ID and Client Secret before setting'
        . ' Credit and Debit Cards (Hosted Fields) to Test or Live.';

    protected $instanceClass = HostedFieldsActive::class;

    /**
     * @var ScopeConfigInterface|MockObject
     */
    private $scopeConfig;

    /**
     * @var StoreManagerInterface|MockObject
     */
    private $storeManager;

    public function setUp(): void
    {
        parent::setUp();

        $this->scopeConfig = $this->getMockForAbstractClass(ScopeConfigInterface::class);
        $this->storeManager = $this->getMockForAbstractClass(StoreManagerInterface::class);
    }

    /**
     * @param string|int $mode
     * @param array|null $fieldsetData
     * @param string     $scope
     * @param int        $scopeId
     *
     * @return HostedFieldsActive
     */
    private function createInstance($mode, ?array $fieldsetData, string $scope = 'default', int $scopeId = 0)
    {
        $instance = $this->getInstance([
            'config'             => $this->scopeConfig,
            'hostedFieldsConfig' => new HostedFieldsScopeConfig($this->scopeConfig, $this->storeManager),
        ]);

        $instance->setValue($mode);
        $instance->setScope($scope);
        $instance->setScopeId($scopeId);

        if ($fieldsetData !== null) {
            $instance->setData('fieldset_data', $fieldsetData);
        }

        return $instance;
    }

    public static function enabledModeProvider(): array
    {
        return [
            'test' => ['1'],
            'live' => ['2'],
        ];
    }

    public static function emptyCredentialsProvider(): array
    {
        return [
            'both empty'        => ['', ''],
            'client id empty'   => ['', 'secret'],
            'secret empty'      => ['client-id', ''],
            'whitespace only'   => ['   ', 'secret'],
        ];
    }

    public static function rejectedProvider(): array
    {
        $cases = [];
        foreach (self::enabledModeProvider() as $modeName => [$mode]) {
            foreach (self::emptyCredentialsProvider() as $name => [$clientId, $secret]) {
                $cases[$modeName . ', ' . $name] = [$mode, $clientId, $secret];
            }
        }

        return $cases;
    }

    /**
     * Test and Live with an empty Client ID or Client Secret in the submitted form are rejected.
     */
    #[DataProvider('rejectedProvider')]
    public function testEnabledWithEmptyCredentialsIsRejected(string $mode, string $clientId, string $secret): void
    {
        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => $clientId,
            'hosted_fields_client_secret' => $secret,
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    public static function offModeProvider(): array
    {
        return [
            'string zero' => ['0'],
            'int zero'    => [0],
            'empty'       => [''],
        ];
    }

    /**
     * Off with empty credentials is accepted.
     *
     * @param string|int $mode
     */
    #[DataProvider('offModeProvider')]
    public function testOffWithEmptyCredentialsIsAccepted($mode): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => '',
            'hosted_fields_client_secret' => '',
        ]);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * Test and Live with filled credentials are accepted.
     */
    #[DataProvider('enabledModeProvider')]
    public function testEnabledWithFilledCredentialsIsAccepted(string $mode): void
    {
        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => 'client-id',
            'hosted_fields_client_secret' => 'secret',
        ]);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * Previously saved credentials are posted as an obscured value and count as filled.
     */
    #[DataProvider('enabledModeProvider')]
    public function testEnabledWithMaskedCredentialsIsAccepted(string $mode): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => '******',
            'hosted_fields_client_secret' => '******',
        ]);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * On website scope, credentials inherited from default scope count as filled.
     */
    #[DataProvider('enabledModeProvider')]
    public function testWebsiteScopeWithCredentialsInheritedFromDefaultIsAccepted(string $mode): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::CLIENT_ID_PATH, 'default', null, 'encrypted-id'],
            [self::CLIENT_SECRET_PATH, 'default', null, 'encrypted-secret'],
        ]);

        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => null,
            'hosted_fields_client_secret' => null,
        ], 'websites', 1);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * On store view scope, credentials inherited from the store's website count as filled.
     */
    #[DataProvider('enabledModeProvider')]
    public function testStoreScopeWithCredentialsInheritedFromWebsiteIsAccepted(string $mode): void
    {
        $store = $this->getMockForAbstractClass(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(3);
        $this->storeManager->method('getStore')->with(5)->willReturn($store);

        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::CLIENT_ID_PATH, 'websites', 3, 'encrypted-id'],
            [self::CLIENT_SECRET_PATH, 'websites', 3, 'encrypted-secret'],
        ]);

        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => null,
            'hosted_fields_client_secret' => null,
        ], 'stores', 5);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * Inheriting from a parent scope that has no credentials is rejected.
     */
    #[DataProvider('enabledModeProvider')]
    public function testWebsiteScopeInheritingEmptyCredentialsIsRejected(string $mode): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::CLIENT_ID_PATH, 'default', null, 'encrypted-id'],
            [self::CLIENT_SECRET_PATH, 'default', null, null],
        ]);

        $instance = $this->createInstance($mode, [
            'active'                      => $mode,
            'hosted_fields_client_id'     => null,
            'hosted_fields_client_secret' => null,
        ], 'websites', 1);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    /**
     * When the credentials are not part of the save (e.g. config:set), the stored values for the scope are used.
     */
    public function testStoredCredentialsAreUsedWhenNotSubmitted(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::CLIENT_ID_PATH, 'default', null, 'encrypted-id'],
            [self::CLIENT_SECRET_PATH, 'default', null, 'encrypted-secret'],
        ]);

        $instance = $this->createInstance('2', null);

        $this->assertSame($instance, $instance->beforeSave());
    }

    /**
     * When the credentials are not part of the save and nothing is stored, the save is rejected.
     */
    public function testMissingStoredCredentialsAreRejectedWhenNotSubmitted(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        $instance = $this->createInstance('1', null);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }
}
