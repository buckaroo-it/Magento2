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
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class BancontactHostedFieldsCredentialTest extends BaseTest
{
    private const PREFIX = 'payment/buckaroo_magento2_mrcash/';
    private const ERROR_MESSAGE = 'Enter the Buckaroo Hosted Fields Client ID and Client Secret, or let them inherit'
        . ' from the parent scope, while Hosted Fields are enabled for Bancontact on this scope.';

    protected $instanceClass = BancontactHostedFieldsCredential::class;

    /**
     * @var ScopeConfigInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $scopeConfig;

    public function setUp(): void
    {
        parent::setUp();

        $this->scopeConfig = $this->getMockForAbstractClass(ScopeConfigInterface::class);
    }

    public function testEmptiedWhileHostedFieldsAreInheritedAsYesIsRejected(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturnMap([[self::PREFIX . 'hosted_fields', 'default', null, '1']]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR_MESSAGE);

        $this->createInstance(['hosted_fields' => null])->beforeSave();
    }

    public function testEmptiedWhileHostedFieldsAreInheritedAsNoIsAccepted(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturnMap([[self::PREFIX . 'hosted_fields', 'default', null, '0']]);

        $instance = $this->createInstance(['hosted_fields' => null]);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    public static function savedOnThisScopeProvider(): array
    {
        return [
            'saved as Yes' => ['1'],
            'saved as No' => ['0'],
        ];
    }

    /**
     * The setting saved on the same scope is validated by BancontactHostedFieldsActive instead
     */
    #[DataProvider('savedOnThisScopeProvider')]
    public function testEmptiedWhileHostedFieldsAreSavedOnThisScopeIsLeftToTheSetting(string $hostedFields): void
    {
        $this->scopeConfig->expects($this->never())->method('getValue');

        $instance = $this->createInstance(['hosted_fields' => $hostedFields]);
        $instance->beforeSave();

        $this->assertSame('', $instance->getValue());
    }

    /**
     * @param array $fieldsetData
     *
     * @return BancontactHostedFieldsCredential
     */
    private function createInstance(array $fieldsetData)
    {
        $instance = $this->getInstance([
            'config'             => $this->scopeConfig,
            'encryptor'          => $this->getMockForAbstractClass(EncryptorInterface::class),
            'hostedFieldsConfig' => new HostedFieldsScopeConfig(
                $this->scopeConfig,
                $this->getMockForAbstractClass(StoreManagerInterface::class),
                self::PREFIX
            ),
        ]);

        $instance->setValue('');
        $instance->setScope('websites');
        $instance->setScopeId(1);
        $instance->setData('fieldset_data', $fieldsetData);

        return $instance;
    }
}
