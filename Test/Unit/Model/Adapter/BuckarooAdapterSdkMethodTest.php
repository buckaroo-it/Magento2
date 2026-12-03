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

namespace Buckaroo\Magento2\Test\Unit\Model\Adapter;

use Buckaroo\BuckarooClient;
use Buckaroo\Config\DefaultConfig;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ConfigProvider\Factory as ConfigProviderFactory;
use Buckaroo\Magento2\Model\ConfigProvider\Method\AbstractConfigProvider;
use Buckaroo\Magento2\Model\PaymentMethodCodeResolver;
use Buckaroo\Magento2\Service\TransactionOperationValidator;
use Buckaroo\PaymentMethods\PaymentFacade;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Locale\Resolver;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A request may name the SDK method to send it with; the key never reaches the request itself.
 *
 * The adapter has to be built with mocks of all its constructor dependencies, and PHPMD reads the
 * anonymous subclass's parameter as an unused local variable.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 */
class BuckarooAdapterSdkMethodTest extends TestCase
{
    public function testOverrideIsUsedAndStripped(): void
    {
        $data = ['sessionId' => 'token', BuckarooAdapter::SDK_METHOD_KEY => 'creditcard'];

        $this->assertSame('creditcard', $this->extract('mrcash', $data));
        $this->assertSame(['sessionId' => 'token'], $data);
    }

    public function testMethodsOwnSdkMethodIsUsedWithoutOverride(): void
    {
        $data = ['amountDebit' => 10.0];

        $this->assertSame('bancontactmrcash', $this->extract('mrcash', $data));
        $this->assertSame(['amountDebit' => 10.0], $data);
    }

    public function testEmptyOverrideFallsBackAndIsStripped(): void
    {
        $data = [BuckarooAdapter::SDK_METHOD_KEY => ''];

        $this->assertSame('bancontactmrcash', $this->extract('mrcash', $data));
        $this->assertSame([], $data);
    }

    /**
     * @param string $method
     * @param array  $data
     *
     * @return string
     */
    private function extract(string $method, array &$data): string
    {
        $adapter = (new \ReflectionClass(BuckarooAdapter::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(BuckarooAdapter::class, 'mapPaymentMethods'))
            ->setValue($adapter, ['mrcash' => 'bancontactmrcash']);

        $extract = new \ReflectionMethod(BuckarooAdapter::class, 'extractSdkMethod');

        return $extract->invokeArgs($adapter, [$method, &$data]);
    }

    /**
     * execute() sends the request through the overriding SDK method, with Bancontact's own configuration,
     * and the override key never reaches the request.
     */
    public function testExecuteSendsThroughTheOverridingSdkMethod(): void
    {
        $response = $this->createStub(TransactionResponse::class);
        $data = ['orderStoreId' => 1, 'name' => 'bancontactmrcash', 'sessionId' => 'token'];

        $facade = $this->getMockBuilder(PaymentFacade::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__call'])
            ->getMock();
        $facade->expects($this->once())->method('__call')->with('payWithToken', [$data])->willReturn($response);

        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->once())->method('method')->with('creditcard')->willReturn($facade);

        $adapter = $this->createExecutableAdapter($client);

        $this->assertSame(
            $response,
            $adapter->execute('payWithToken', 'mrcash', $data + [BuckarooAdapter::SDK_METHOD_KEY => 'creditcard'])
        );
        $this->assertInstanceOf(DefaultConfig::class, $adapter->createdWith);
        $this->assertFalse(
            $adapter->createdWith->isLiveMode(),
            'Bancontact is in test mode, so the request must be too'
        );
    }

    public function testExecuteWithoutOverrideUsesTheMethodsOwnSdkMethod(): void
    {
        $data = ['orderStoreId' => 1, 'saveToken' => true];

        $facade = $this->getMockBuilder(PaymentFacade::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__call'])
            ->getMock();
        $facade->expects($this->once())->method('__call')->with('pay', [$data])
            ->willReturn($this->createStub(TransactionResponse::class));

        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->once())->method('method')->with('bancontactmrcash')->willReturn($facade);

        $this->createExecutableAdapter($client)->execute('pay', 'mrcash', $data);
    }

    /**
     * Adapter for store 1 with the account on and Bancontact in test mode, using the given SDK client.
     *
     * The configuration the client is created with is kept in the adapter's createdWith.
     *
     * @param BuckarooClient $client
     *
     * @return BuckarooAdapter
     */
    private function createExecutableAdapter(BuckarooClient $client): BuckarooAdapter
    {
        $account = $this->createMock(Account::class);
        $account->method('getActive')->willReturn('1');
        $account->method('getMerchantKey')->willReturn('merchant');
        $account->method('getSecretKey')->willReturn('secret');
        $account->method('getHttpTimeout')->willReturn(30);
        $account->method('getHttpConnectTimeout')->willReturn(10);

        $bancontact = $this->createMock(AbstractConfigProvider::class);
        $bancontact->method('getActive')->willReturn('1');

        $factory = $this->createMock(ConfigProviderFactory::class);
        $factory->method('get')->willReturnCallback(
            static fn(string $type) => $type === 'account' ? $account : ($type === 'mrcash' ? $bancontact : null)
        );

        $resolver = $this->createMock(PaymentMethodCodeResolver::class);
        $resolver->method('resolve')->willReturnCallback(static fn(string $code) => 'buckaroo_magento2_' . $code);

        $encryptor = $this->createMock(Encryptor::class);
        $encryptor->method('decrypt')->willReturnArgument(0);

        $locale = $this->createMock(Resolver::class);
        $locale->method('emulate')->willReturn('nl_BE');

        $metadata = $this->createMock(ProductMetadataInterface::class);
        $metadata->method('getName')->willReturn('Magento');
        $metadata->method('getEdition')->willReturn('Community');
        $metadata->method('getVersion')->willReturn('2.4.8');

        $adapter = new class(
            $factory,
            $encryptor,
            $this->createMock(BuckarooLoggerInterface::class),
            $metadata,
            $locale,
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(TransactionOperationValidator::class),
            $resolver,
            ['mrcash' => 'bancontactmrcash']
        ) extends BuckarooAdapter {
            /** @var BuckarooClient */
            public $sdkClient;

            /** @var DefaultConfig|null */
            public $createdWith;

            protected function createSdkClient(DefaultConfig $config): BuckarooClient
            {
                $this->createdWith = $config;

                return $this->sdkClient;
            }
        };
        $adapter->sdkClient = $client;

        return $adapter;
    }
}
