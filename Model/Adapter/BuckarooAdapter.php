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

namespace Buckaroo\Magento2\Model\Adapter;

use Buckaroo\BuckarooClient;
use Buckaroo\Config\Config;
use Buckaroo\Config\DefaultConfig;
use Buckaroo\Handlers\Reply\ReplyHandler;
use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Framework\Phrase;
use Buckaroo\Magento2\Gateway\Request\CreditManagement\BuilderComposite;
use Buckaroo\Magento2\Gateway\Request\CultureDataBuilder;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Config\Source\Enablemode;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ConfigProvider\Factory as ConfigProviderFactory;
use Buckaroo\Magento2\Model\ConfigProvider\Method\AbstractConfigProvider;
use Buckaroo\Magento2\Model\PaymentMethodCodeResolver;
use Buckaroo\Magento2\Service\Software\Data;
use Buckaroo\Magento2\Service\TransactionOperationValidator;
use Buckaroo\PaymentMethods\CreditManagement\CreditManagement;
use Buckaroo\Transaction\Client as SdkTransactionClient;
use Buckaroo\Transaction\Request\Request as SdkRequest;
use Buckaroo\Transaction\Response\Response as SdkResponse;
use Buckaroo\Transaction\Response\TransactionResponse;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Locale\Resolver;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class BuckarooAdapter implements ResetAfterRequestInterface
{
    /** Total and connect timeout (seconds) for status lookups after a lost answer */
    private const LOOKUP_TIMEOUTS = [6, 3];

    /**
     * @var BuckarooClient
     */
    protected $buckaroo;

    /**
     * Environment (test or live) of the client set up last, null before any request
     *
     * @var string|null
     */
    private ?string $lastClientMode = null;

    /**
     * @var Encryptor
     */
    protected $encryptor;

    /**
     * @var BuckarooLoggerInterface
     */
    protected $logger;

    /**
     * @var array|null
     */
    private $mapPaymentMethods;

    /**
     * @var ConfigProviderFactory
     */
    private $configProviderFactory;

    /**
     * @var ProductMetadataInterface
     */
    private $productMetadata;

    /**
     * @var Resolver
     */
    private $localeResolver;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var TransactionOperationValidator
     */
    private $transactionOperationValidator;

    /**
     * @var PaymentMethodCodeResolver
     */
    private $paymentMethodCodeResolver;

    /**
     * @param ConfigProviderFactory         $configProviderFactory
     * @param Encryptor                     $encryptor
     * @param BuckarooLoggerInterface       $logger
     * @param ProductMetadataInterface      $productMetadata
     * @param Resolver                      $localeResolver
     * @param StoreManagerInterface         $storeManager
     * @param TransactionOperationValidator $transactionOperationValidator
     * @param PaymentMethodCodeResolver     $paymentMethodCodeResolver
     * @param array|null                    $mapPaymentMethods
     */
    public function __construct(
        ConfigProviderFactory $configProviderFactory,
        Encryptor $encryptor,
        BuckarooLoggerInterface $logger,
        ProductMetadataInterface $productMetadata,
        Resolver $localeResolver,
        StoreManagerInterface $storeManager,
        TransactionOperationValidator $transactionOperationValidator,
        PaymentMethodCodeResolver $paymentMethodCodeResolver,
        ?array $mapPaymentMethods = null
    ) {
        $this->mapPaymentMethods = $mapPaymentMethods;
        $this->logger = $logger;
        $this->configProviderFactory = $configProviderFactory;
        $this->encryptor = $encryptor;
        $this->productMetadata = $productMetadata;
        $this->localeResolver = $localeResolver;
        $this->storeManager = $storeManager;
        $this->transactionOperationValidator = $transactionOperationValidator;
        $this->paymentMethodCodeResolver = $paymentMethodCodeResolver;
    }

    /**
     * Execute request using Buckaroo SDK
     *
     * @param string      $action
     * @param string      $method    Payment method the account, mode and store settings are read for
     * @param array       $data
     * @param string|null $sdkMethod SDK payment method to send the request with, when the method's own one
     *                               lacks the action; defaults to the SDK method mapped to $method
     *
     * @throws \Throwable
     *
     * @return TransactionResponse
     */
    public function execute(string $action, string $method, array $data, ?string $sdkMethod = null): TransactionResponse
    {
        $orderStoreId = null;

        if (isset($data['orderStoreId'])) {
            $orderStoreId = (int)$data['orderStoreId'];

            $this->logger->addDebug(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - Using orderStoreId from data: %s | method: %s | action: %s',
                __METHOD__,
                __LINE__,
                $orderStoreId,
                $method,
                $action
            ));
        } else {
            $this->logger->addWarning(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - orderStoreId NOT in data (action: %s, method: %s). Will use current store context.',
                __METHOD__,
                __LINE__,
                $action,
                $method
            ));
        }

        // Determine if this is a post-transaction operation that should skip active payment method check
        $skipActiveCheck = $this->transactionOperationValidator->shouldSkipActiveCheck($action, $data);

        // Extract original transaction mode if available (for post-transaction operations)
        $originalTransactionWasTest = $data[AddInTestModeMessage::PAYMENT_IN_TEST_MODE] ?? null;

        // Extract the billing-country-based culture (set by CultureDataBuilder) so the SDK client
        // sends the correct "Culture" header. Strip it so it never reaches the request body.
        $cultureOverride = null;
        if (isset($data[CultureDataBuilder::CULTURE_KEY])) {
            $cultureOverride = (string)$data[CultureDataBuilder::CULTURE_KEY];
            unset($data[CultureDataBuilder::CULTURE_KEY]);
        }

        $this->setClientSdk($method, $orderStoreId, $skipActiveCheck, $originalTransactionWasTest, $cultureOverride);
        $payment = $this->buckaroo->method($sdkMethod ?? $this->getMethodName($method));

        try {
            if ($this->isCreditManagementOfType($data, BuilderComposite::TYPE_ORDER)) {
                $payment = $payment->combine($this->getCreditManagementBody($data));
            }

            if ($this->isCreditManagementOfType($data, BuilderComposite::TYPE_REFUND)) {
                $this->createCreditNote($data);
            }

            if ($this->isCreditManagementOfType($data, BuilderComposite::TYPE_VOID)) {
                return $this->createCreditNote($data, BuilderComposite::TYPE_VOID);
            }

            if (isset($data['serviceVersion'])) {
                $payment->setServiceVersion($data['serviceVersion']);
                unset($data['serviceVersion']);
            }

            return $payment->{$action}($data);
        } catch (\Throwable $th) {
            $this->logger->addError(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - Execute request using Buckaroo SDK | [ERROR]: %s',
                __METHOD__,
                __LINE__,
                $th->getMessage()
            ));

            throw $th;
        }
    }

    /**
     * Set Client SDK base on account configuration and payment method configuration
     *
     * @param string      $paymentMethod
     * @param int|null    $orderStoreId                Store ID from the order (for refund/capture operations)
     * @param bool        $skipActiveCheck
     * @param bool|null   $originalTransactionWasTest  Whether original transaction was in test mode
     * @param string|null $cultureOverride             Culture code derived from the order billing country
     * @param array|null  $timeouts                    [total, connect] in seconds, instead of the configured ones
     * @throws \Exception
     * @return void
     */
    private function setClientSdk(
        $paymentMethod = '',
        ?int $orderStoreId = null,
        bool $skipActiveCheck = false,
        ?bool $originalTransactionWasTest = null,
        ?string $cultureOverride = null,
        ?array $timeouts = null
    ): void {
        /** @var Account $configProviderAccount */
        $configProviderAccount = $this->configProviderFactory->get('account');

        $storeId = $orderStoreId ?? $this->storeManager->getStore()->getId();

        if ($orderStoreId !== null) {
            $this->logger->addDebug(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - Checking payment method active status in order store ID: %s (paymentMethod: %s)',
                __METHOD__,
                __LINE__,
                $storeId,
                $paymentMethod
            ));
        }

        $accountMode = $configProviderAccount->getActive($storeId);
        $clientMode = $this->getClientMode($accountMode, $storeId, $paymentMethod, $skipActiveCheck, $originalTransactionWasTest);
        $this->lastClientMode = $clientMode;

        // Prefer the order billing-country culture; fall back to the order store's locale.
        $culture = $cultureOverride ?? str_replace('_', '-', $this->getStoreLocale($orderStoreId));

        $this->buckaroo = new BuckarooClient(new DefaultConfig(
            $this->encryptor->decrypt($configProviderAccount->getMerchantKey($storeId)),
            $this->encryptor->decrypt($configProviderAccount->getSecretKey($storeId)),
            $clientMode,
            null, // currency
            null, // returnURL
            null, // returnURLCancel
            null, // pushURL
            $this->productMetadata->getName() . ' - ' . $this->productMetadata->getEdition(),
            $this->productMetadata->getVersion(),
            'Buckaroo',
            'Magento2',
            Data::BUCKAROO_VERSION,
            $culture,
            null, // channel
            null, // logger: the SDK falls back to its own DefaultLogger
            $timeouts[0] ?? $configProviderAccount->getHttpTimeout($storeId),
            $timeouts[1] ?? $configProviderAccount->getHttpConnectTimeout($storeId)
        ));
    }

    /**
     * Whether the request sent last went to the test environment, or null when none was sent
     *
     * A lookup after a lost answer must search the environment the request went to.
     *
     * @return bool|null
     */
    public function lastRequestWasTest(): ?bool
    {
        return $this->lastClientMode === null ? null : $this->lastClientMode === Config::TEST_MODE;
    }

    /**
     * Every transaction Buckaroo has for an invoice number: [['key' => ..., 'status' => int], ...]
     *
     * Used after a request whose answer was lost, so it runs with short timeouts.
     *
     * @param string    $method
     * @param int|null  $orderStoreId
     * @param string    $invoice
     * @param bool|null $originalTransactionWasTest
     *
     * @throws \Throwable
     *
     * @return array
     */
    public function getTransactionsByInvoice(
        string $method,
        ?int $orderStoreId,
        string $invoice,
        ?bool $originalTransactionWasTest = null
    ): array {
        $this->setClientSdk($method, $orderStoreId, true, $originalTransactionWasTest, null, self::LOOKUP_TIMEOUTS);

        $client = new class($this->buckaroo->client()->config()) extends SdkTransactionClient {
            /**
             * Transactions of the invoices in the request
             *
             * @param SdkRequest $request
             *
             * @return SdkResponse
             */
            public function statuses(SdkRequest $request): SdkResponse
            {
                return $this->call(
                    'POST',
                    SdkResponse::class,
                    $request,
                    $this->getEndpoint('json/Transaction/Statuses')
                );
            }
        };

        $request = new SdkRequest();
        $request['Transactions'] = [['Invoice' => $invoice]];

        $transactions = [];
        foreach ((array)($client->statuses($request)->toArray()['Transactions'] ?? []) as $transaction) {
            if (!empty($transaction['Key'])) {
                $transactions[] = [
                    'key'    => (string)$transaction['Key'],
                    'status' => (int)($transaction['Status']['Code']['Code'] ?? 0),
                ];
            }
        }

        return $transactions;
    }

    /**
     * Full status of one transaction, shaped like the answer to the request that created it
     *
     * @param string    $method
     * @param int|null  $orderStoreId
     * @param string    $transactionKey
     * @param bool|null $originalTransactionWasTest
     *
     * @throws \Throwable
     *
     * @return TransactionResponse
     */
    public function getTransactionStatus(
        string $method,
        ?int $orderStoreId,
        string $transactionKey,
        ?bool $originalTransactionWasTest = null
    ): TransactionResponse {
        $this->setClientSdk($method, $orderStoreId, true, $originalTransactionWasTest, null, self::LOOKUP_TIMEOUTS);

        return $this->buckaroo->transaction($transactionKey)->status();
    }

    /**
     * Confirms the validity of the provided merchant key and secret key using the Buckaroo SDK.
     *
     * @param string $merchantKey The merchant key to validate.
     * @param string $secretKey   The secret key to validate.
     *
     * @throws \Exception
     *
     * @return bool Returns true if the credentials are valid, false otherwise.
     */
    public function confirmCredential(string $merchantKey, string $secretKey): bool
    {
        $this->buckaroo = new BuckarooClient(new DefaultConfig(
            $merchantKey,
            $secretKey,
            null, // mode
            null, // currency
            null, // returnURL
            null, // returnURLCancel
            null, // pushURL
            null, // platformName
            null, // platformVersion
            null, // moduleSupplier
            null, // moduleName
            null, // moduleVersion
            null, // culture
            null, // channel
            null, // Disable SDK logging - SDK handles null gracefully
            null, // timeout
            null  // connectTimeout
        ));
        return $this->buckaroo->confirmCredential();
    }

    /**
     * Locale of the order's store, or the current one when the request names no store
     *
     * @param int|null $orderStoreId
     *
     * @return string
     */
    private function getStoreLocale(?int $orderStoreId): string
    {
        if ($orderStoreId === null) {
            return (string)$this->localeResolver->getLocale();
        }

        $locale = $this->localeResolver->emulate($orderStoreId);
        $this->localeResolver->revert();

        return (string)($locale ?: $this->localeResolver->getLocale());
    }

    /**
     * Get client mode base on account mode and payment method mode
     *
     * @param int|string $accountMode
     * @param int|string $storeId
     * @param string     $paymentMethod
     * @param bool       $skipActiveCheck              Skip the payment method active check. Used for post-transaction operations
     * @param bool|null  $originalTransactionWasTest   Whether the original transaction was in test mode (from payment additional_information)
     *
     * @throws Exception
     *
     * @return string
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private function getClientMode(
        $accountMode,
        $storeId,
        string $paymentMethod = '',
        bool $skipActiveCheck = false,
        ?bool $originalTransactionWasTest = null
    ): string {
        if ($accountMode == 0) {
            throw new Exception(__('The Buckaroo Module is OFF'));
        }

        $clientMode = Config::LIVE_MODE;

        // For post-transaction operations, use stored transaction mode if available
        if ($skipActiveCheck && $originalTransactionWasTest !== null) {
            $clientMode = $originalTransactionWasTest ? Config::TEST_MODE : Config::LIVE_MODE;

            $this->logger->addDebug(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - Post-transaction operation: Using stored transaction mode "%s" for %s in store ID: %s',
                __METHOD__,
                __LINE__,
                $clientMode,
                $paymentMethod,
                $storeId
            ));

            return $clientMode;
        }

        if ($paymentMethod) {
            /** @var  AbstractConfigProvider $configProviderPaymentMethod */
            $configProviderPaymentMethod = $this->configProviderFactory->get(
                $this->resolveConfigProviderType($paymentMethod)
            );
            $isActivePaymentMethod = $configProviderPaymentMethod->getActive($storeId);

            // Only validate if payment method is active when NOT skipping active check
            if (!$skipActiveCheck && $isActivePaymentMethod == Enablemode::ENABLE_OFF) {
                $this->logger->addError(sprintf(
                    '[SDK] | [Adapter] | [%s:%s] - Payment method %s is not active in store ID: %s. ' .
                    'Ensure payment method is enabled in the store where the order was placed.',
                    __METHOD__,
                    __LINE__,
                    $paymentMethod,
                    $storeId
                ));
                throw new Exception(__(
                    'Payment method %1 is not active in store ID %2. Enable it in Stores > Configuration for this store view.',
                    $paymentMethod,
                    $storeId
                ));
            }

            // Check and preserve TEST mode setting from current configuration
            // This handles cases where stored mode is not available (old orders)
            if ($isActivePaymentMethod == Enablemode::ENABLE_TEST) {
                $clientMode = Config::TEST_MODE;
            }
        }

        return $clientMode;
    }

    /**
     * Config provider type for the payment method code a request carries.
     *
     * A request can carry the Buckaroo service code instead of the Magento method code, for example
     * the stored actual payment method of a PayPerEmail order paid with Bancontact
     * ("bancontactmrcash") or a card order ("visa"). The config providers are keyed by method code.
     *
     * @param string $paymentMethod
     *
     * @return string
     */
    private function resolveConfigProviderType(string $paymentMethod): string
    {
        $methodCode = $this->paymentMethodCodeResolver->resolve($paymentMethod);

        return $methodCode === null ? $paymentMethod : str_replace('buckaroo_magento2_', '', $methodCode);
    }

    /**
     * Get the payment method name from SDK
     *
     * @param string $method
     *
     * @return string
     */
    protected function getMethodName(string $method): string
    {
        return $this->mapPaymentMethods[$method] ?? $method;
    }

    /**
     * Check if we have credit management information of type
     *
     * @param array  $data
     * @param string $type
     *
     * @return bool
     */
    protected function isCreditManagementOfType(array $data, string $type): bool
    {
        return isset($data[$type]) &&
            is_array($data[$type]) &&
            count($data[$type]) > 0;
    }

    /**
     * Get credit management body
     *
     * @param array $data
     *
     * @return TransactionResponse|CreditManagement
     */
    protected function getCreditManagementBody(array $data)
    {
        return $this->buckaroo->method('credit_management')
            ->manually()
            ->createCombinedInvoice(
                $data[BuilderComposite::TYPE_ORDER]
            );
    }

    /**
     * Get credit note body
     *
     * @param array  $data
     * @param string $type
     *
     * @return TransactionResponse
     */
    protected function createCreditNote(array $data, string $type = BuilderComposite::TYPE_REFUND): TransactionResponse
    {
        return $this->buckaroo->method('credit_management')
            ->createCreditNote(
                $data[$type]
            );
    }

    /**
     * Get ideal issuers
     *
     * @throws \Throwable
     *
     * @return array
     */
    public function getIdealIssuers(): array
    {
        try {
            $this->setClientSdk();
            return $this->buckaroo->method('ideal')->issuers();
        } catch (\Throwable $th) {
            $this->logger->addError(sprintf(
                '[SDK] | [Adapter] | [%s:%s] - Get ideal issuers | [ERROR]: %s',
                __METHOD__,
                __LINE__,
                $th->getMessage()
            ));
            return [];
        }
    }

    /**
     * Validate request
     *
     * The store id must be the store of the order the push belongs to. The push endpoint is a REST
     * route carrying no store code, so the ambient store is the default store view of the default
     * website — validating against its keys would use the wrong secret on a multi-store install.
     *
     * @param mixed    $postData
     * @param mixed    $authHeader
     * @param mixed    $uri
     * @param int|null $storeId    Order store id for per-store secret resolution; null = current store
     *
     * @throws Exception
     *
     * @return bool
     */
    public function validate($postData, $authHeader = null, $uri = null, ?int $storeId = null): bool
    {
        try {
            $this->setClientSdk('', $storeId);
            $replyHandler = new ReplyHandler($this->buckaroo->client()->config(), $postData, $authHeader, $uri);
            $replyHandler->validate();
            return $replyHandler->isValid();
        } catch (\Buckaroo\Exceptions\BuckarooException $e) {
            throw new Exception(new Phrase($e->getMessage()), $e, $e->getCode());
        }
    }

    /**
     * Forget the previous request's data (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->buckaroo = null;
        $this->lastClientMode = null;
    }
}
