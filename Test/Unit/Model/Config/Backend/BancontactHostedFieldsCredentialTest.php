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

use Buckaroo\Magento2\Model\Config\Backend\BancontactHostedFieldsCredential;
use Buckaroo\Magento2\Model\Config\HostedFieldsScopeConfig;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * A Bancontact Hosted Fields credential cannot be emptied while Bancontact Hosted Fields is on for the scope.
 */
class BancontactHostedFieldsCredentialTest extends BaseTest
{
    private const PREFIX = 'payment/buckaroo_magento2_mrcash/';
    private const ACTIVE_PATH = self::PREFIX . 'hosted_fields';
    private const ERROR_MESSAGE = 'Enter the Buckaroo Hosted Fields Client ID and Client Secret, or let them inherit'
        . ' from the parent scope, while Bancontact Hosted Fields is enabled for this scope.';

    protected $instanceClass = BancontactHostedFieldsCredential::class;

    /**
     * @var ScopeConfigInterface|MockObject
     */
    private $scopeConfig;

    /**
     * @var StoreManagerInterface|MockObject
     */
    private $storeManager;

    /**
     * @var EncryptorInterface|MockObject
     */
    private $encryptor;

    public function setUp(): void
    {
        parent::setUp();

        $this->scopeConfig = $this->getMockForAbstractClass(ScopeConfigInterface::class);
        $this->storeManager = $this->getMockForAbstractClass(StoreManagerInterface::class);
        $this->encryptor = $this->getMockForAbstractClass(EncryptorInterface::class);
    }

    /**
     * @param string     $value
     * @param array|null $fieldsetData
     * @param string     $scope
     * @param int        $scopeId
     * @param string     $scopeCode
     *
     * @return BancontactHostedFieldsCredential
     */
    private function createInstance(
        string $value,
        ?array $fieldsetData,
        string $scope = 'websites',
        int $scopeId = 1,
        string $scopeCode = ''
    ) {
        $instance = $this->getInstance([
            'config'             => $this->scopeConfig,
            'encryptor'          => $this->encryptor,
            'hostedFieldsConfig' => new HostedFieldsScopeConfig($this->scopeConfig, $this->storeManager, self::PREFIX),
        ]);

        $instance->setValue($value);
        $instance->setScope($scope);
        $instance->setScopeId($scopeId);
        $instance->setScopeCode($scopeCode);

        if ($fieldsetData !== null) {
            $instance->setData('fieldset_data', $fieldsetData);
        }

        return $instance;
    }

    /**
     * Form data of a save where Hosted Fields is inherited and the credential is overridden on this scope
     *
     * @param string|null $credential
     *
     * @return array
     */
    private static function inheritedModeForm(?string $credential): array
    {
        return [
            'hosted_fields'               => null,
            'hosted_fields_client_id'     => $credential,
            'hosted_fields_client_secret' => 'secret',
        ];
    }

    public static function enabledModeProvider(): array
    {
        return [
            'yes' => ['1'],
        ];
    }

    public static function emptyValueProvider(): array
    {
        return [
            'empty'           => [''],
            'whitespace only' => ['   '],
        ];
    }

    public static function rejectedProvider(): array
    {
        $cases = [];
        foreach (self::enabledModeProvider() as $modeName => [$mode]) {
            foreach (self::emptyValueProvider() as $name => [$value]) {
                $cases[$modeName . ', ' . $name] = [$mode, $value];
            }
        }

        return $cases;
    }

    /**
     * Website scope: an empty credential is rejected when Hosted Fields = Yes is inherited from default scope.
     */
    #[DataProvider('rejectedProvider')]
    public function testWebsiteScopeEmptyCredentialWithInheritedHostedFieldsIsRejected(string $mode, string $value): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, 'default', null, $mode],
        ]);
        $this->encryptor->expects($this->never())->method('encrypt');

        $instance = $this->createInstance($value, self::inheritedModeForm($value));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    /**
     * Store view scope: an empty credential is rejected when Hosted Fields = Yes is inherited from the website.
     */
    #[DataProvider('enabledModeProvider')]
    public function testStoreScopeEmptyCredentialWithInheritedHostedFieldsIsRejected(string $mode): void
    {
        $store = $this->getMockForAbstractClass(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(3);
        $this->storeManager->method('getStore')->with(5)->willReturn($store);

        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, 'websites', 3, $mode],
        ]);

        $instance = $this->createInstance('', self::inheritedModeForm(''), 'stores', 5);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    public static function offModeProvider(): array
    {
        return [
            'off'     => ['0'],
            'not set' => [null],
        ];
    }

    /**
     * An empty credential is accepted when the inherited Hosted Fields setting is off.
     */
    #[DataProvider('offModeProvider')]
    public function testEmptyCredentialWithInheritedHostedFieldsOffIsAccepted(?string $mode): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, 'default', null, $mode],
        ]);

        $instance = $this->createInstance('', self::inheritedModeForm(''));
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * When Hosted Fields is saved on the same scope, BancontactHostedFields checks the credentials, so this model accepts.
     */
    #[DataProvider('enabledModeProvider')]
    public function testEmptyCredentialWithHostedFieldsSavedOnSameScopeIsLeftToThatField(string $mode): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $form = self::inheritedModeForm('');
        $form['hosted_fields'] = $mode;

        $instance = $this->createInstance('', $form);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * Default scope has no parent to inherit Hosted Fields from.
     */
    public function testDefaultScopeWithoutModeValueIsAccepted(): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance('', self::inheritedModeForm(''), 'default', 0);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * A filled credential is encrypted and saved when Hosted Fields = Yes is inherited.
     */
    #[DataProvider('enabledModeProvider')]
    public function testFilledCredentialWithInheritedHostedFieldsIsEncrypted(string $mode): void
    {
        $this->scopeConfig->method('getValue')->willReturn($mode);
        $this->encryptor->expects($this->once())->method('encrypt')->with('client-id')->willReturn('encrypted');

        $instance = $this->createInstance('client-id', self::inheritedModeForm('client-id'));
        $instance->beforeSave();

        $this->assertSame('encrypted', $instance->getValue());
    }

    /**
     * An obscured value keeps the saved credential, so it counts as filled.
     */
    public function testObscuredCredentialWithInheritedHostedFieldsIsAccepted(): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');
        $this->encryptor->expects($this->never())->method('encrypt');

        $instance = $this->createInstance('******', self::inheritedModeForm('******'));
        $instance->beforeSave();

        $this->assertSame('******', $instance->getValue());
    }

    public static function cliScopeProvider(): array
    {
        return [
            'default'           => ['default', 0, '', 'default', null],
            'website by code'   => ['websites', 1, 'base', 'websites', 'base'],
            'website by id'     => ['websites', 4, '', 'websites', 4],
            'store view by id'  => ['stores', 2, '', 'stores', 2],
        ];
    }

    /**
     * Saved outside the form (e.g. config:set): the Hosted Fields setting the scope resolves to decides.
     *
     * @param int|string|null $expectedCode
     */
    #[DataProvider('cliScopeProvider')]
    public function testCliSaveUsesTheHostedFieldsSettingOfTheScope(
        string $scope,
        int $scopeId,
        string $scopeCode,
        string $expectedScope,
        $expectedCode
    ): void {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, $expectedScope, $expectedCode, '1'],
        ]);

        $instance = $this->createInstance('', null, $scope, $scopeId, $scopeCode);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    /**
     * Saved outside the form with the scope's Hosted Fields off: an empty credential is accepted.
     */
    public function testCliSaveWithHostedFieldsOffIsAccepted(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, 'websites', 1, '0'],
        ]);

        $instance = $this->createInstance('', null);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }
}
