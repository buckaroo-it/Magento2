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

namespace Buckaroo\Magento2\Model\Giftcard\Request;

use Buckaroo\Magento2\Helper\StoreId;
use Buckaroo\Magento2\Service\Store\PushUrlBuilder;
use Buckaroo\Magento2\Api\GiftcardRepositoryInterface;
use Buckaroo\Magento2\Exception as BuckarooException;
use Buckaroo\Magento2\Gateway\Http\SDKTransferFactory;
use Buckaroo\Magento2\Helper\Data as HelperData;
use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\Idin\VerificationGuard;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\ConverterException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyFields)
 *
 * @deprecated Inline giftcards are applied by \Buckaroo\Magento2\Model\PartialPayment\ApplyService with
 *             \Buckaroo\Magento2\Model\PartialPayment\Instrument\Giftcard. Kept for code that still uses it
 *             (e.g. Buckaroo Hyvä Checkout up to 2.4.0).
 * @see \Buckaroo\Magento2\Model\PartialPayment\ApplyService
 */
class Giftcard implements GiftcardInterface
{
    /**
     * @var VerificationGuard|null
     */
    private $idinVerificationGuard;

    public const TCS_ACQUIRER = 'tcs';
    public const FASHIONCHEQUE_ACQUIRER = 'fashioncheque';
    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var PushUrlBuilder
     */
    protected $pushUrlBuilder;
    /**
     * @var Account
     */
    protected $configProviderAccount;
    /**
     * @var RequestInterface
     */
    protected $httpRequest;
    /**
     * @var CartInterface
     */
    protected $quote;
    /**
     * @var ClientInterface
     */
    protected $clientInterface;
    /**
     * @var SDKTransferFactory
     */
    protected $transferFactory;
    /**
     * @var PaymentGroupTransaction
     */
    protected $groupTransaction;
    /**
     * @var string
     */
    protected $cardId;
    /**
     * @var string
     */
    protected $cardNumber;
    /**
     * Card pin
     *
     * @var string
     */
    protected $pin;
    /**
     * Service action
     *
     * @var string
     */
    protected $action = 'Pay';
    /**
     * @var array
     */
    protected $cardTypes = [
        self::FASHIONCHEQUE_ACQUIRER => [
            'number' => 'fashionChequeCardNumber',
            'pin'    => 'fashionChequePin',
        ],
        self::TCS_ACQUIRER           => [
            'number' => 'tcsCardnumber',
            'pin'    => 'tcsValidationCode',
        ]
    ];
    /**
     * @var Encryptor $encryptor
     */
    private $encryptor;
    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;
    /**
     * @var UrlInterface
     */
    private $urlBuilder;
    /**
     * @var FormKey
     */
    private $formKey;

    /**
     * @var GiftcardRepositoryInterface
     */
    private $giftcardRepository;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Account $configProviderAccount
     * @param UrlInterface $urlBuilder
     * @param FormKey $formKey
     * @param Encryptor $encryptor
     * @param StoreManagerInterface $storeManager
     * @param SDKTransferFactory $transferFactory
     * @param ClientInterface $clientInterface
     * @param RequestInterface $httpRequest
     * @param PaymentGroupTransaction $groupTransaction
     * @param GiftcardRepositoryInterface $giftcardRepository
     * @param CartRepositoryInterface $cartRepository
     * @param PushUrlBuilder $pushUrlBuilder
     * @param VerificationGuard|null $idinVerificationGuard
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        Account $configProviderAccount,
        UrlInterface $urlBuilder,
        FormKey $formKey,
        Encryptor $encryptor,
        StoreManagerInterface $storeManager,
        SDKTransferFactory $transferFactory,
        ClientInterface $clientInterface,
        RequestInterface $httpRequest,
        PaymentGroupTransaction $groupTransaction,
        GiftcardRepositoryInterface $giftcardRepository,
        CartRepositoryInterface $cartRepository,
        PushUrlBuilder $pushUrlBuilder,
        ?VerificationGuard $idinVerificationGuard = null
    ) {
        $this->pushUrlBuilder = $pushUrlBuilder;
        $this->cartRepository = $cartRepository;
        $this->idinVerificationGuard = $idinVerificationGuard;
        $this->scopeConfig = $scopeConfig;
        $this->configProviderAccount = $configProviderAccount;
        $this->urlBuilder = $urlBuilder;
        $this->formKey = $formKey;
        $this->encryptor = $encryptor;
        $this->storeManager = $storeManager;
        $this->transferFactory = $transferFactory;
        $this->clientInterface = $clientInterface;
        $this->httpRequest = $httpRequest;
        $this->groupTransaction = $groupTransaction;
        $this->giftcardRepository = $giftcardRepository;
    }

    /**
     * Send giftcard request
     *
     * @throws GiftcardException
     *
     * @return mixed
     */
    public function send()
    {
        if ($this->cardId === null) {
            throw new GiftcardException("Giftcard id is required");
        }
        if ($this->cardNumber === null) {
            throw new GiftcardException("Giftcard number is required");
        }
        if ($this->pin === null) {
            throw new GiftcardException("Giftcard pin is required");
        }
        if ($this->quote === null) {
            throw new GiftcardException("Quote is required");
        }
        if (!$this->isAllowedGiftcard($this->cardId)) {
            throw new GiftcardException("Giftcard is not allowed");
        }

        try {
            $this->getIdinVerificationGuard()->assertVerified($this->quote);
        } catch (LocalizedException $e) {
            throw new GiftcardException($e->getMessage(), 0, $e);
        }

        $transferO = $this->transferFactory->create(
            $this->getBody()
        );

        try {
            $response = $this->clientInterface->placeRequest($transferO);
            return $response['object'] ?? [];
        } catch (ClientException $e) {
            throw new GiftcardException($e->getMessage());
        } catch (ConverterException $e) {
            throw new GiftcardException($e->getMessage());
        }
    }

    /**
     * Whether the merchant allows this giftcard in the quote's store
     *
     * @param string $cardId
     *
     * @return bool
     */
    private function isAllowedGiftcard(string $cardId): bool
    {
        $allowed = (string)$this->scopeConfig->getValue(
            'payment/buckaroo_magento2_giftcards/allowed_giftcards',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $this->quote->getStoreId()
        );

        return in_array($cardId, array_map('trim', explode(',', $allowed)), true);
    }

    /**
     * Get Request Body
     *
     * @throws \Exception
     *
     * @return array
     */
    protected function getBody()
    {
        $incrementId = $this->getIncrementId();
        $originalTransactionKey = $this->groupTransaction->getGroupTransactionOriginalTransactionKey(
            $incrementId,
            (int)$this->quote->getId()
        );
        if ($originalTransactionKey !== null) {
            $this->action = 'PayRemainder';
        }

        $ip = $this->getIp($this->getStoreId());
        $body = [
            "currency"                          => $this->getCurrency(),
            'amountDebit'                       => $this->getAmount(),
            "invoice"                           => $incrementId,
            "order"                             => $incrementId,
            "returnURL"                         => $this->getReturnUrl(),
            "returnURLCancel"                   => $this->getReturnUrl(),
            "returnURLError"                    => $this->getReturnUrl(),
            "returnURLReject"                   => $this->getReturnUrl(),
            "pushURL"                           => $this->pushUrlBuilder->getPushUrl($this->getStoreId()),
            'clientIP'                          => [
                'address' => $ip !== false ? $ip : 'unknown',
                'type'    => strpos($ip, ':') === false ? '0' : '1',
            ],
            "email" => $this->getCustomerEmail(),
            $this->getParameterNameCardNumber() => $this->cardNumber,
            $this->getParameterNameCardPin()    => $this->pin,
            "name"                              => $this->cardId
        ];
        if ($originalTransactionKey !== null) {
            $body['originalTransactionKey'] = $originalTransactionKey;
        }
        $body['payment_method'] = 'giftcards';
        $body['orderStoreId'] = (int)$this->quote->getStoreId();

        return $body;
    }

    /**
     * Get order increment id
     *
     * @throws \Exception
     *
     * @return string
     */
    public function getIncrementId()
    {
        /**@var Quote */
        $quote = $this->quote;
        $previousOrderId = $quote->getReservedOrderId();
        $quote->reserveOrderId();
        if ($previousOrderId === null) {
            // Checks the new number: it is replaced when an order already has it
            $quote->reserveOrderId();
        }
        if ($quote->getReservedOrderId() !== $previousOrderId) {
            $this->cartRepository->save($quote);
        }
        return $quote->getReservedOrderId();
    }

    /**
     * Get client IP
     *
     * @param null|int|string $store
     *
     * @throws BuckarooException
     *
     * @return false|string
     */
    protected function getIp($store)
    {
        if (!$this->httpRequest instanceof RequestInterface) {
            throw new BuckarooException(
                __("Required parameter `httpRequest` must be instance of Magento\Framework\App\RequestInterface")
            );
        }

        $ipHeaders = $this->configProviderAccount->getIpHeader($store);

        $headers = [];
        if ($ipHeaders) {
            $ipHeaders = explode(',', strtoupper($ipHeaders));
            foreach ($ipHeaders as $ipHeader) {
                $headers[] = 'HTTP_' . str_replace('-', '_', $ipHeader);
            }
        }

        $remoteAddress = new RemoteAddress(
            $this->httpRequest,
            $headers
        );

        return $remoteAddress->getRemoteAddress();
    }

    /**
     * Get Currency for giftcard
     *
     * @return string|null
     */
    protected function getCurrency(): ?string
    {
        $currency = $this->quote->getCurrency();
        if ($currency !== null) {
            return $currency->getQuoteCurrencyCode();
        }

        return null;
    }

    /**
     * Get quote grand total
     *
     * @return float
     */
    protected function getAmount(): float
    {
        /** @var Quote $quote */
        $quote = $this->quote;
        return $quote->getGrandTotal();
    }

    /**
     * Get return url
     *
     * @throws LocalizedException
     *
     * @return string
     */
    protected function getReturnUrl(): string
    {
        return $this->urlBuilder->getRouteUrl(
            'buckaroo/redirect/process',
            ['_scope' => $this->getStoreId()]
        ) . '?form_key=' . $this->formKey->getFormKey();
    }

    /**
     * Determine parameter name for Card number
     *
     * @return string
     */
    protected function getParameterNameCardNumber(): string
    {
        if ($this->getAcquirer() !== null) {
            return $this->cardTypes[$this->getAcquirer()]['number'];
        }

        if (isset($this->cardTypes[$this->cardId])) {
            return $this->cardTypes[$this->cardId]['number'];
        }

        if ($this->isCustom()) {
            return 'intersolveCardnumber';
        }

        return 'cardNumber';
    }

    /**
     * Check if is custom giftcard
     *
     * @return bool
     */
    protected function isCustom(): bool
    {
        return stristr($this->cardId, 'customgiftcard') === false;
    }

    /**
     * Determine parameter name for Pin
     *
     * @return string
     */
    protected function getParameterNameCardPin(): string
    {
        if ($this->getAcquirer() !== null) {
            return $this->cardTypes[$this->getAcquirer()]['pin'];
        }

        if (isset($this->cardTypes[$this->cardId])) {
            return $this->cardTypes[$this->cardId]['pin'];
        }

        if ($this->isCustom()) {
            return 'intersolvePIN';
        }

        return 'pin';
    }

    /**
     * Set card number
     *
     * @param string $cardNumber
     *
     * @return GiftcardInterface
     */
    public function setCardNumber(string $cardNumber): GiftcardInterface
    {
        $this->cardNumber = trim(preg_replace('/([\s-]+)/', '', $cardNumber));
        return $this;
    }

    /**
     * Set card pin
     *
     * @param string $pin
     *
     * @return GiftcardInterface
     */
    public function setPin(string $pin): GiftcardInterface
    {
        $this->pin = trim($pin);
        return $this;
    }

    /**
     * Set card type
     *
     * @param string $cardId
     *
     * @return GiftcardInterface
     */
    public function setCardId(string $cardId): GiftcardInterface
    {
        $this->cardId = $cardId;
        return $this;
    }

    /**
     * Set quote
     *
     * @param CartInterface $quote
     *
     * @return GiftcardInterface
     */
    public function setQuote(CartInterface $quote): GiftcardInterface
    {
        $this->quote = $quote;
        return $this;
    }

    /**
     * Get customer email
     *
     * @return string
     */
    private function getCustomerEmail()
    {
        if ($this->quote === null) {
            return '';
        }

        $billingAddress = $this->quote->getBillingAddress();
        if ($billingAddress && $billingAddress->getEmail()) {
            return $billingAddress->getEmail();
        }

        $customer = $this->quote->getCustomer();
        if ($customer && $customer->getEmail()) {
            return $customer->getEmail();
        }

        if ($this->quote->getCustomerEmail()) {
            return $this->quote->getCustomerEmail();
        }

        return '';
    }

    /**
     * Get merchant key for store
     *
     * @throws \Exception
     *
     * @return string
     */
    protected function getMerchantKey(): string
    {
        return $this->encryptor->decrypt(
            $this->configProviderAccount->getMerchantKey($this->getStoreId())
        );
    }

    /**
     * Get merchant secret for store
     *
     * @throws \Exception
     *
     * @return string
     */
    protected function getSecretKey(): string
    {
        return $this->encryptor->decrypt(
            $this->configProviderAccount->getSecretKey($this->getStoreId())
        );
    }

    /**
     * Get request mode
     *
     * @return int
     * @throws NoSuchEntityException
     */
    protected function getMode(): int
    {
        $active = $this->scopeConfig->getValue(
            'payment/buckaroo_magento2_giftcards/active',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $this->getStoreId()
        );
        return ($active == HelperData::MODE_LIVE) ? HelperData::MODE_LIVE : HelperData::MODE_TEST;
    }

    /**
     * Get the acquirer configured for the current giftcard service code.
     *
     * @return mixed
     */
    private function getAcquirer()
    {
        return $this->giftcardRepository
            ->getByServiceCode($this->cardId)
            ->getAcquirer();
    }

    /**
     * Get the id of the store the request has to be scoped to.
     *
     * The quote's store is authoritative: the merchant/secret key, the ip_header setting and the
     * return-URL scope all have to match the store view the cart lives in, and this class is
     * reachable from the REST API where the ambient store is the default store view rather than
     * the shopper's.
     *
     * @return int|null
     * @throws NoSuchEntityException
     */
    protected function getStoreId(): ?int
    {
        $quoteStoreId = $this->quote !== null ? StoreId::normalize($this->quote->getStoreId()) : null;

        if ($quoteStoreId !== null) {
            return $quoteStoreId;
        }

        return StoreId::normalize($this->storeManager->getStore());
    }

    /**
     * Get the iDIN verification guard
     *
     * @return VerificationGuard
     */
    private function getIdinVerificationGuard(): VerificationGuard
    {
        if ($this->idinVerificationGuard === null) {
            $this->idinVerificationGuard = ObjectManager::getInstance()->get(VerificationGuard::class);
        }

        return $this->idinVerificationGuard;
    }
}
