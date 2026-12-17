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

use Buckaroo\Magento2\Model\Config\Backend\HostedFieldsCredential;
use Buckaroo\Magento2\Model\Config\HostedFieldsScopeConfig;
use Buckaroo\Magento2\Test\BaseTest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class HostedFieldsCredentialTest extends BaseTest
{
    private const ACTIVE_PATH = 'payment/buckaroo_magento2_creditcards/active';
    private const ERROR_MESSAGE = 'Enter the Buckaroo Hosted Fields Client ID and Client Secret, or let them inherit'
        . ' from the parent scope, while Credit and Debit Cards (Hosted Fields) is set to Test or Live for this scope.';

    protected $instanceClass = HostedFieldsCredential::class;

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
     * @return HostedFieldsCredential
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
            'hostedFieldsConfig' => new HostedFieldsScopeConfig($this->scopeConfig, $this->storeManager),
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
     * Form data of a save where the mode is inherited and the credential is overridden on this scope
     *
     * @param string|null $credential
     *
     * @return array
     */
    private static function inheritedModeForm(?string $credential): array
    {
        return [
            'active'                      => null,
            'hosted_fields_client_id'     => $credential,
            'hosted_fields_client_secret' => 'secret',
        ];
    }

    public static function enabledModeProvider(): array
    {
        return [
            'test' => ['1'],
            'live' => ['2'],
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
     * Website scope: an empty credential is rejected when the mode is inherited from default scope as Test or Live.
     */
    #[DataProvider('rejectedProvider')]
    public function testWebsiteScopeEmptyCredentialWithInheritedEnabledModeIsRejected(string $mode, string $value): void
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
     * Store view scope: an empty credential is rejected when the mode is inherited from the website as Test or Live.
     */
    #[DataProvider('enabledModeProvider')]
    public function testStoreScopeEmptyCredentialWithInheritedEnabledModeIsRejected(string $mode): void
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
     * An empty credential is accepted when the inherited mode is off.
     */
    #[DataProvider('offModeProvider')]
    public function testEmptyCredentialWithInheritedOffModeIsAccepted(?string $mode): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, 'default', null, $mode],
        ]);

        $instance = $this->createInstance('', self::inheritedModeForm(''));
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * When the mode is saved on the same scope, HostedFieldsActive validates the credentials, so this model accepts.
     */
    #[DataProvider('enabledModeProvider')]
    public function testEmptyCredentialWithModeSavedOnSameScopeIsLeftToTheModeField(string $mode): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $form = self::inheritedModeForm('');
        $form['active'] = $mode;

        $instance = $this->createInstance('', $form);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * Default scope has no parent to inherit the mode from.
     */
    public function testDefaultScopeWithoutModeValueIsAccepted(): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance('', self::inheritedModeForm(''), 'default', 0);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * A filled credential is encrypted and saved when the inherited mode is Test or Live.
     */
    #[DataProvider('enabledModeProvider')]
    public function testFilledCredentialWithInheritedEnabledModeIsEncrypted(string $mode): void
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
    public function testObscuredCredentialWithInheritedEnabledModeIsAccepted(): void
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
     * Saved outside the form (e.g. config:set): the mode the scope resolves to decides.
     *
     * @param int|string|null $expectedCode
     */
    #[DataProvider('cliScopeProvider')]
    public function testCliSaveUsesTheModeOfTheScope(
        string $scope,
        int $scopeId,
        string $scopeCode,
        string $expectedScope,
        $expectedCode
    ): void {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, $expectedScope, $expectedCode, '2'],
        ]);

        $instance = $this->createInstance('', null, $scope, $scopeId, $scopeCode);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $instance->beforeSave();
    }

    /**
     * Saved outside the form with the scope's mode off: an empty credential is accepted.
     */
    public function testCliSaveWithModeOffIsAccepted(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [self::ACTIVE_PATH, 'websites', 1, '0'],
        ]);

        $instance = $this->createInstance('', null);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }
}
