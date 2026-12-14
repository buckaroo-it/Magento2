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

namespace Buckaroo\Magento2\Controller\Redirect;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Exception as BuckarooException;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Logging\LogSanitizer;
use Buckaroo\Magento2\Model\BuckarooStatusCode;
use Buckaroo\Magento2\Model\Config\Source\InvoiceHandlingOptions;
use Buckaroo\Magento2\Model\ConfigProvider\Account as AccountConfig;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Ideal;
use Buckaroo\Magento2\Model\Ideal\FastCheckoutOrderUpdate;
use Buckaroo\Magento2\Model\LockManagerWrapper;
use Buckaroo\Magento2\Model\Service\Order\ReservationNumberStore;
use Buckaroo\Magento2\Model\Method\BuckarooAdapter;
use Buckaroo\Magento2\Model\OrderStatusFactory;
use Buckaroo\Magento2\Model\RequestPush\RequestPushFactory;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Model\Service\Order as OrderService;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Buckaroo\Magento2\Service\Sales\Quote\Recreate;
use Buckaroo\Magento2\Service\SpamLimitService;
use Buckaroo\Magento2\Model\Method\LimitReachException;
use Exception;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\Phrase;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Model\Order;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyFields)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class Process extends Action implements HttpPostActionInterface, HttpGetActionInterface, CsrfAwareActionInterface
{
    protected const GENERAL_ERROR_MESSAGE = 'Unfortunately an error occurred while processing your payment. ' .
    'Please try again. If this error persists, please choose a different payment method.';

    /**
     * @var Order $order
     */
    protected $order;

    /**
     * @var Quote $quote
     */
    protected $quote;

    /**
     * @var OrderPaymentInterface|null
     */
    protected $payment;

    /**
     * @var AccountConfig
     */
    protected $accountConfig;

    /**
     * @var OrderRequestService
     */
    protected $orderRequestService;

    /**
     * @var OrderStatusFactory
     */
    protected $orderStatusFactory;

    /**
     * @var BuckarooLoggerInterface
     */
    protected $logger;

    /**
     * @var CheckoutSession
     */
    protected $checkoutSession;

    /**
     * @var CustomerSession
     */
    protected $customerSession;

    /**
     * Retained for constructor backward-compatibility.
     *
     * @var CustomerRepositoryInterface
     */
    protected $customerRepository;

    /**
     * @var OrderService
     */
    protected $orderService;

    /**
     * @var ManagerInterface
     */
    protected $eventManager;

    /**
     * @var Recreate
     */
    protected $quoteRecreate;

    /**
     * @var PushRequestInterface
     */
    protected $redirectRequest;

    /**
     * @var FastCheckoutOrderUpdate
     */
    private $fastCheckoutOrderUpdate;

    /**
     * @var TransactionMode
     */
    private TransactionMode $transactionMode;

    /**
     * @var LockManagerWrapper
     */
    protected $lockManager;

    /**
     * @var ReservationNumberStore
     */
    private ReservationNumberStore $reservationNumberStore;

    /**
     * @var SpamLimitService
     */
    protected $spamLimitService;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var CartRepositoryInterface
     */
    protected $cartRepository;

    /**
     * @var OrderPaymentRepositoryInterface
     */
    protected $paymentRepository;

    /**
     * @param Context $context
     * @param BuckarooLoggerInterface $logger
     * @param Quote $quote
     * @param AccountConfig $accountConfig
     * @param OrderRequestService $orderRequestService
     * @param OrderStatusFactory $orderStatusFactory
     * @param CheckoutSession $checkoutSession
     * @param CustomerSession $customerSession
     * @param CustomerRepositoryInterface $customerRepository
     * @param OrderService $orderService
     * @param ManagerInterface $eventManager
     * @param Recreate $quoteRecreate
     * @param RequestPushFactory $requestPushFactory
     * @param LockManagerWrapper $lockManager
     * @param SpamLimitService $spamLimitService
     * @param OrderRepositoryInterface $orderRepository
     * @param CartRepositoryInterface $cartRepository
     * @param OrderPaymentRepositoryInterface $paymentRepository
     * @param ReservationNumberStore $reservationNumberStore
     * @param FastCheckoutOrderUpdate|null $fastCheckoutOrderUpdate
     * @param TransactionMode|null $transactionMode
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        Context $context,
        BuckarooLoggerInterface $logger,
        Quote $quote,
        AccountConfig $accountConfig,
        OrderRequestService $orderRequestService,
        OrderStatusFactory $orderStatusFactory,
        CheckoutSession $checkoutSession,
        CustomerSession $customerSession,
        CustomerRepositoryInterface $customerRepository,
        OrderService $orderService,
        ManagerInterface $eventManager,
        Recreate $quoteRecreate,
        RequestPushFactory $requestPushFactory,
        LockManagerWrapper $lockManager,
        SpamLimitService $spamLimitService,
        OrderRepositoryInterface $orderRepository,
        CartRepositoryInterface $cartRepository,
        OrderPaymentRepositoryInterface $paymentRepository,
        ReservationNumberStore $reservationNumberStore,
        ?FastCheckoutOrderUpdate $fastCheckoutOrderUpdate = null,
        ?TransactionMode $transactionMode = null
    ) {
        parent::__construct($context);
        $this->fastCheckoutOrderUpdate = $fastCheckoutOrderUpdate;
        $this->transactionMode = $transactionMode ?? new TransactionMode();
        $this->reservationNumberStore = $reservationNumberStore;
        $this->orderRepository = $orderRepository;
        $this->cartRepository = $cartRepository;
        $this->paymentRepository = $paymentRepository;
        $this->logger = $logger;
        $this->orderRequestService = $orderRequestService;
        $this->orderStatusFactory = $orderStatusFactory;
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
        $this->customerRepository = $customerRepository;
        $this->accountConfig = $accountConfig;
        $this->orderService = $orderService;
        $this->eventManager = $eventManager;
        $this->quoteRecreate = $quoteRecreate;
        $this->quote = $quote;
        $this->lockManager = $lockManager;
        $this->spamLimitService = $spamLimitService;

        $this->redirectRequest = $requestPushFactory->createFromFormPost();
    }

    /**
     * Bypass Magento's form-key CSRF for this endpoint; Buckaroo signature is the CSRF equivalent.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Allow all requests through CSRF validation for Buckaroo redirect callbacks.
     *
     * @param RequestInterface $request
     * @return bool|null
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * Process action
     *
     * @throws Exception
     *
     * @return ResponseInterface|void
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function execute()
    {
        $this->logger->addDebug(sprintf(
            '[REDIRECT] | [Controller] | [%s:%s] - Original Request | originalRequest: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export(array_keys((array)$this->redirectRequest->getOriginalRequest()))
        ));

        $earlyResponse = $this->loadOrderOrGetEarlyResponse();
        if ($earlyResponse !== null) {
            return $earlyResponse;
        }

        $orderIncrementID = $this->order->getIncrementId();
        $this->logger->addDebug(__METHOD__ . '|Lock Name| - ' . LogSanitizer::export($orderIncrementID));
        $lockAcquired = $this->lockManager->lockOrder($orderIncrementID, 5);

        if (!$lockAcquired) {
            return $this->handleLockNotAcquired();
        }

        try {
            $statusCode = (int)$this->redirectRequest->getStatusCode();
            if (!$this->order->getId()) {
                $statusCode = BuckarooStatusCode::ORDER_FAILED;
            } else {
                $this->quote->load($this->order->getQuoteId());
            }

            $this->applyFastCheckoutDetails($statusCode);

            $this->payment = $this->order->getPayment();
            if ($this->payment) {
                $this->setPaymentOutOfTransit($this->payment);
            }

            $this->checkoutSession->setRestoreQuoteLastOrder(false);

            if ($this->skipWaitingOnConsumerForProcessingOrder()) {
                if ($this->order->getState() === Order::STATE_PROCESSING) {
                    return $this->redirectSuccess();
                }
                return $this->handleProcessedResponse('checkout/cart');
            }

            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Status Code | statusCode: %s',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__,
                $statusCode
            ));

        } catch (Exception $e) {
            $this->addErrorMessage('Could not process the request.');
            $this->logger->addError(__METHOD__ . '|Exception|' . $e->getMessage());
        } finally {
            $this->lockManager->unlockOrder($orderIncrementID);
            $this->logger->addDebug(__METHOD__ . '|Lock released|');
        }

        return $this->processRedirectByStatus($statusCode);
    }

    /**
     * Write the iDEAL Fast Checkout details of a successful return to the order, unless the push did so already
     *
     * The order is read again first: it was loaded before the order lock, and a push that finished while this
     * return waited for the lock must not be overwritten. A failure is logged only: the shopper still reaches the
     * success page and the push applies the details.
     *
     * @param int $statusCode
     *
     * @return void
     */
    private function applyFastCheckoutDetails(int $statusCode): void
    {
        $payment = $this->order->getPayment();
        if ($statusCode !== BuckarooStatusCode::SUCCESS
            || !$this->order->getId()
            || $payment === null
            || $payment->getMethod() !== Ideal::CODE
        ) {
            return;
        }

        try {
            $this->order = $this->orderRequestService->reloadOrder();
            $this->fastCheckoutOrderUpdate = $this->fastCheckoutOrderUpdate
                ?: ObjectManager::getInstance()->get(FastCheckoutOrderUpdate::class);
            if ($this->fastCheckoutOrderUpdate->apply($this->order, $this->redirectRequest)) {
                $this->orderRepository->save($this->order);
            }
        } catch (\Throwable $e) {
            $this->logger->addError(sprintf(
                '[REDIRECT] | [Controller] | [%s:%s] - iDEAL Fast Checkout details not applied | %s',
                __METHOD__,
                __LINE__,
                $e->getMessage()
            ));
        }
    }

    /**
     * Handle redirect with no payment data (e.g. 3DS failure or provider redirect with empty response)
     *
     * @return ResponseInterface
     */
    protected function handleEmptyRedirectRequest(): ResponseInterface
    {
        $this->logger->addDebug(sprintf(
            '[REDIRECT] | [Controller] | [%s:%s] - Empty redirect request (3DS/provider, no data)',
            __METHOD__,
            __LINE__
        ));
        $this->messageManager->addErrorMessage(
            __(self::GENERAL_ERROR_MESSAGE) // phpcs:ignore Magento2.Translation.ConstantUsage
        );
        $lastOrder = $this->checkoutSession->getLastRealOrder();
        if ($lastOrder && $lastOrder->getQuoteId()) {
            $this->quoteRecreate->recreateById((int)$lastOrder->getQuoteId());
        }
        return $this->handleProcessedResponse('checkout/cart');
    }

    /**
     * Validate the return and load its order; returns the response to send when processing must stop
     *
     * @return ResponseInterface|null
     * @throws Exception
     */
    private function loadOrderOrGetEarlyResponse(): ?ResponseInterface
    {
        if (count($this->redirectRequest->getData()) === 0 || empty($this->redirectRequest->getStatusCode())) {
            return $this->handleEmptyRedirectRequest();
        }

        if (!$this->redirectRequest->validate()) {
            $this->logger->addError(sprintf(
                '[REDIRECT] | [Controller] | [%s:%s] - Signature validation failed',
                __METHOD__,
                __LINE__
            ));
            $this->messageManager->addErrorMessage(
                __(self::GENERAL_ERROR_MESSAGE) // phpcs:ignore Magento2.Translation.ConstantUsage
            );
            return $this->_redirect('/');
        }

        try {
            $order = $this->orderRequestService->getOrderByRequest($this->redirectRequest);
        } catch (BuckarooException $e) {
            return $this->handleOrderNotFound($e);
        }

        // Checked before the order is kept, so nothing after this controller treats the return as one for it
        if (!$this->transactionMode->matchesOrder($order, $this->redirectRequest)) {
            $this->logger->addError(sprintf(
                '[REDIRECT] | [Controller] | [%s:%s] - Return environment does not match the order | order: %s',
                __METHOD__,
                __LINE__,
                $order->getIncrementId()
            ));
            $this->messageManager->addErrorMessage(
                __(self::GENERAL_ERROR_MESSAGE) // phpcs:ignore Magento2.Translation.ConstantUsage
            );
            return $this->_redirect('/');
        }

        $this->order = $order;

        return null;
    }

    /**
     * Handle a return whose order cannot be found: nothing to update, send the shopper back to the cart
     *
     * @param BuckarooException $exception
     * @return ResponseInterface
     */
    protected function handleOrderNotFound(BuckarooException $exception): ResponseInterface
    {
        $this->logger->addError(sprintf(
            '[REDIRECT] | [Controller] | [%s:%s] - Order not found | invoice: %s | message: %s',
            __METHOD__,
            __LINE__,
            var_export($this->redirectRequest->getInvoiceNumber(), true),
            $exception->getMessage()
        ));
        $this->messageManager->addErrorMessage(
            __(self::GENERAL_ERROR_MESSAGE) // phpcs:ignore Magento2.Translation.ConstantUsage
        );
        return $this->handleProcessedResponse('checkout/cart');
    }

    /**
     * Handle redirect when order lock could not be acquired (push is still processing)
     *
     * @return ResponseInterface
     */
    protected function handleLockNotAcquired(): ResponseInterface
    {
        $this->logger->addError(__METHOD__ . '|lock not acquired|');
        $statusCode = (int)$this->redirectRequest->getStatusCode();
        if ($statusCode === BuckarooStatusCode::SUCCESS) {
            return $this->handleProcessedResponse('checkout/onepage/success');
        }
        $this->messageManager->addErrorMessage(
            __(self::GENERAL_ERROR_MESSAGE) // phpcs:ignore Magento2.Translation.ConstantUsage
        );
        if ($this->order->getQuoteId()) {
            $this->quoteRecreate->recreateById((int)$this->order->getQuoteId());
        }
        return $this->handleProcessedResponse('checkout/cart');
    }

    /**
     * Handle final response
     *
     * @param string $path
     * @param array  $arguments
     *
     * @return ResponseInterface
     */
    public function handleProcessedResponse(string $path, array $arguments = []): ResponseInterface
    {
        return $this->_redirect($path, $arguments);
    }

    /**
     * Set flag if user is on the payment provider page
     *
     * @param OrderPaymentInterface $payment
     *
     * @throws Exception
     */
    protected function setPaymentOutOfTransit(OrderPaymentInterface $payment): void
    {
        $payment->setAdditionalInformation(BuckarooAdapter::BUCKAROO_PAYMENT_IN_TRANSIT, false);
    }

    /**
     * Skip process redirect for Processing Order when the status of the request is WaitingOnConsumer
     *
     * @return bool
     */
    public function skipWaitingOnConsumerForProcessingOrder(): bool
    {
        if (in_array(
            $this->payment->getMethod(),
            [
                'buckaroo_magento2_creditcards',
                'buckaroo_magento2_paylink',
                'buckaroo_magento2_payperemail',
                'buckaroo_magento2_transfer'
            ]
        )) {
            $transactionKey = (string)$this->payment->getAdditionalInformation(
                BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
            );
            if (strpos($this->redirectRequest->getTransactions() ?? '', $transactionKey) === false) {
                return true;
            }

            $orderState = $this->order->getState();
            if ($orderState == Order::STATE_PROCESSING
                && $this->redirectRequest->getStatusCode() == BuckarooStatusCode::WAITING_ON_CONSUMER) {
                return true;
            }
        }

        return false;
    }

    /**
     * Processes a redirect based on the given status code.
     *
     * @param int $statusCode
     *
     * @throws LocalizedException
     * @throws NoSuchEntityException
     *
     * @return ResponseInterface
     */
    private function processRedirectByStatus(int $statusCode): ResponseInterface
    {
        $result = null;

        if ($statusCode == BuckarooStatusCode::SUCCESS) {
            $result = $this->processSucceededRedirect($statusCode);
        } elseif ($statusCode == BuckarooStatusCode::PENDING_PROCESSING) {
            $result = $this->processPendingRedirect($statusCode);
        } elseif (in_array($statusCode, [
            BuckarooStatusCode::ORDER_FAILED,
            BuckarooStatusCode::FAILED,
            BuckarooStatusCode::VALIDATION_FAILURE,
            BuckarooStatusCode::TECHNICAL_ERROR,
            BuckarooStatusCode::REJECTED,
            BuckarooStatusCode::CANCELLED_BY_USER,
            BuckarooStatusCode::CANCELLED_BY_MERCHANT
        ])) {
            $result = $this->handleFailed($statusCode);
        }

        return $result ?? $this->_response;
    }

    /**
     * Processes a successful redirect based on the given status code.
     *
     *  - Sends a Klarna KP order confirmation using the status code.
     *  - Sets the last quote and order.
     *  - Returns a successful redirect response.
     *
     * @param int|string $statusCode
     *
     * @throws Exception
     *
     * @return ResponseInterface
     */
    private function processSucceededRedirect($statusCode): ResponseInterface
    {
        $this->sendKlarnaKpOrderConfirmation($statusCode);
        $this->setLastQuoteOrder();

        return $this->redirectSuccess();
    }

    /**
     * Sends a Klarna KP order confirmation based on the given status code.
     *
     * - Retrieves the payment method and store from the order object.
     * - Checks if the order confirmation email has not been sent and if the order confirmation email
     *   setting is enabled either globally or specifically for the payment method.
     * - Validates if the redirect request contains specific post data and additional information related to Klarna KP
     * - If all conditions are met, and the status code is SUCCESS, sends the order confirmation email.
     *
     * @param int $statusCode The status code representing the result of a payment or related process.
     *
     * @throws Exception If an exception occurs within the called methods.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private function sendKlarnaKpOrderConfirmation(int $statusCode): void
    {
        $paymentMethod = $this->payment->getMethodInstance();
        $store = $this->order->getStore();

        // Save Klarna MOR DataRequest key from redirect (brq_datarequest)
        $klarnaMorDataRequestKey = $this->redirectRequest->getDatarequest();
        if (!empty($klarnaMorDataRequestKey)
            && $this->payment->getMethod() === 'buckaroo_magento2_klarna'
            && empty($this->order->getBuckarooDatarequestKey())
        ) {
            $this->order->setBuckarooDatarequestKey($klarnaMorDataRequestKey);
            $this->payment->setAdditionalInformation('buckaroo_datarequest_key', $klarnaMorDataRequestKey);
            $this->orderRepository->save($this->order);

            $this->logger->addDebug(sprintf(
                '[KLARNA_MOR] | [REDIRECT] | [%s:%s] - Saved DataRequest key for order %s: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $klarnaMorDataRequestKey
            ));
        }

        $isKlarnaKpReserve = ($this->redirectRequest->hasPostData('primary_service', 'KlarnaKp')
            && $this->redirectRequest->hasAdditionalInformation('service_action_from_magento', 'reserve')
            && !empty($this->redirectRequest->getServiceKlarnakpReservationnumber()));

        if (empty($this->order->getBuckarooReservationNumber()) && $isKlarnaKpReserve) {
            $reservationNumber = $this->redirectRequest->getServiceKlarnakpReservationnumber();

            $this->reservationNumberStore->save($this->order, (string)$reservationNumber);

            $this->logger->addDebug(sprintf(
                '[KLARNA_KP] | [REDIRECT] | [%s:%s] - Saved reservation number from redirect for order %s: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $reservationNumber
            ));
        } elseif ($isKlarnaKpReserve) {
            $this->logger->addDebug(sprintf(
                '[KLARNA_KP] | [REDIRECT] | [%s:%s] - Reservation number already exists for order %s: %s',
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId(),
                $this->order->getBuckarooReservationNumber()
            ));
        }

        if (!$this->order->getEmailSent()
            && (
                $this->accountConfig->getOrderConfirmationEmail($store) === "1"
                || $paymentMethod->getConfigData('order_email', $store) === "1"
            )
            && (!($this->redirectRequest->hasAdditionalInformation('initiated_by_magento', 1)
                && $isKlarnaKpReserve
                && $statusCode == BuckarooStatusCode::SUCCESS)
            )
        ) {
            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Send Klarna Reservation Mail',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__
            ));
            $this->orderRequestService->sendOrderEmail($this->order, true);
        }
    }

    /**
     * Sets the last quote and order information in the checkout session.
     *
     *  - Logs the current status of the last successful quote ID, last quote ID, last order ID
     *  - If the last successful quote ID, last quote ID, last order ID, or last real order ID is not set
     *    in the checkout session, it updates them with the corresponding information from the order object.
     */
    private function setLastQuoteOrder(): void
    {
        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [Controller] | [%s:%s] - Set Last Quote Order | currentQuoteOrder: %s',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__,
            LogSanitizer::export([
                $this->checkoutSession->getLastSuccessQuoteId(),
                $this->checkoutSession->getLastQuoteId(),
                $this->checkoutSession->getLastOrderId(),
                $this->checkoutSession->getLastRealOrderId(),
                $this->order->getQuoteId(),
                $this->order->getId(),
                $this->order->getIncrementId(),
            ])
        ));

        if ($this->order->getQuoteId()) {
            $this->checkoutSession->setLastSuccessQuoteId($this->order->getQuoteId());
            $this->checkoutSession->setLastQuoteId($this->order->getQuoteId());
        }
        if ($this->order->getId()) {
            $this->checkoutSession->setLastOrderId($this->order->getId());
        }
        if ($this->order->getIncrementId()) {
            $this->checkoutSession->setLastRealOrderId($this->order->getIncrementId());
        }
    }

    /**
     * Redirect to Success url, which means everything seems to be going fine
     *
     * @return ResponseInterface
     */
    protected function redirectSuccess(): ResponseInterface
    {
        $this->eventManager->dispatch('buckaroo_process_redirect_success_before');

        $store = $this->order->getStore();

        /**
         * @noinspection PhpUndefinedMethodInspection
         */
        $url = $this->accountConfig->getSuccessRedirect($store);

        $this->addSuccessMessage(__('Your order has been placed successfully.'));

        $this->quote->setReservedOrderId(null);

        $this->redirectSuccessApplePay();

        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect Success | redirectURL: %s',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__,
            $url,
        ));

        return $this->handleProcessedResponse($url ?: 'checkout/onepage/success');
    }

    /**
     * Add success message to be displayed to the user
     *
     * @param string|Phrase $message
     */
    public function addSuccessMessage($message): void
    {
        $this->messageManager->addSuccessMessage($message);
    }

    /**
     * Redirect if the transaction is of the success Apple Pay type
     */
    protected function redirectSuccessApplePay(): void
    {
        if ($this->redirectRequest->hasPostData('payment_method', 'applepay')
            && $this->redirectRequest->hasPostData('status_code', (string)BuckarooStatusCode::SUCCESS)
            && $this->redirectRequest->hasPostData('test', 'true')
        ) {
            $this->checkoutSession
                ->setLastQuoteId($this->order->getQuoteId())
                ->setLastSuccessQuoteId($this->order->getQuoteId())
                ->setLastOrderId($this->order->getId())
                ->setLastRealOrderId($this->order->getIncrementId())
                ->setLastOrderStatus($this->order->getStatus());
        }
    }

    /**
     * Processes a pending redirect based on the given status code.
     *
     *  - If the order can be invoiced, it sets the 'Pending payment status' and saves the order.
     *  - Sends a Klarna KP order confirmation using the status code.
     *  - Sets the last quote and order.
     *  - Returns a successful redirect response.
     *
     * @param int|string $statusCode
     *
     * @throws LocalizedException
     * @throws Exception
     *
     * @return ResponseInterface
     */
    private function processPendingRedirect($statusCode): ResponseInterface
    {
        if ($this->order->canInvoice() && !$this->isInvoiceCreatedAfterShipment()) {
            $pendingStatus = $this->orderStatusFactory->get(
                BuckarooStatusCode::PENDING_PROCESSING,
                $this->order
            );
            if ($pendingStatus) {
                $this->logger->addDebug(sprintf(
                    '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect Pending Set Status | pendingStatus: %s',
                    $this->payment->getMethod(),
                    __METHOD__,
                    __LINE__,
                    LogSanitizer::export($pendingStatus),
                ));
                $this->order->setStatus($pendingStatus);
                $this->orderRepository->save($this->order);
            }
        }

        $this->sendKlarnaKpOrderConfirmation($statusCode);

        $this->setLastQuoteOrder();

        return $this->redirectSuccess();
    }

    /**
     * Add error message to be displayed to the user
     *
     * @param string|Phrase $message
     */
    public function addErrorMessage($message): void
    {
        $this->messageManager->addErrorMessage($message);
    }

    /**
     * Remove coupon from failed order if magento enterprise
     */
    protected function removeCoupon()
    {
        if (method_exists($this->order, 'getCouponCode')) {
            $couponCode = $this->order->getCouponCode();
            $couponFactory = $this->_objectManager->get(\Magento\SalesRule\Model\CouponFactory::class);
            if (!(is_object($couponFactory) && method_exists($couponFactory, 'load'))) {
                return;
            }

            $coupon = $couponFactory->load($couponCode, 'code');
            $resourceModel = $this->_objectManager->get(\Magento\SalesRule\Model\Spi\CouponResourceInterface::class);
            if (!(is_object($resourceModel) && method_exists($resourceModel, 'delete'))) {
                return;
            }

            if (is_int($coupon->getCouponId())) {
                $resourceModel->delete($coupon);
            }
        }
    }

    /**
     * Remove amasty giftcard from failed order
     */
    protected function removeAmastyGiftcardOnFailed(): void
    {
        if (class_exists(\Amasty\GiftCardAccount\Model\GiftCardAccount\Repository::class)) {
            $giftcardAccountRepository = $this->_objectManager->get(
                \Amasty\GiftCardAccount\Model\GiftCardAccount\Repository::class
            );

            $giftcardOrderRepository = $this->_objectManager->get(
                \Amasty\GiftCardAccount\Model\GiftCardExtension\Order\Repository::class/** @phpstan-ignore-line */
            );

            try {
                $giftcardOrder = $giftcardOrderRepository->getByOrderId($this->order->getId());

                foreach ($giftcardOrder->getGiftCards() as $giftcardObj) {
                    /** @var \Amasty\GiftCardAccount\Api\Data\GiftCardAccountInterface */
                    $giftcard = $giftcardAccountRepository->getByCode($giftcardObj['code']);
                    $giftcard->setStatus(1);

                    $giftcard->setCurrentValue($giftcard->getCurrentValue() + (float)$giftcardObj['amount']);
                    $giftcardAccountRepository->save($giftcard);
                }
            } catch (\Throwable $th) {
                $this->logger->addError(sprintf(
                    '[REDIRECT - %s] | [Controller] | [%s:%s] - Remove Amasty Giftcard | [ERROR]: %s',
                    $this->payment->getMethod(),
                    __METHOD__,
                    __LINE__,
                    $th->getMessage()
                ));
                return;
            }
        }
    }

    /**
     * Handle failed transaction
     *
     * @param int|null $statusCode
     *
     * @throws NoSuchEntityException|Exception
     *
     * @return ResponseInterface
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    protected function handleFailed($statusCode): ResponseInterface
    {
        $this->eventManager->dispatch('buckaroo_process_handle_failed_before');

        $this->removeAmastyGiftcardOnFailed();

        // Check if this is a browser back button scenario (CANCELLED_BY_USER)
        $isBrowserBack = ($statusCode === BuckarooStatusCode::CANCELLED_BY_USER);

        // Check configuration for browser back behavior
        $store = $this->order->getStore();
        $shouldCancelOnBrowserBack = (bool) $this->accountConfig->getCancelOnBrowserBack($store);

        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [%s:%s] - Handle Failed Check | status: %s | browserBack: %s | cancel: %s',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__,
            $statusCode,
            LogSanitizer::export($isBrowserBack),
            LogSanitizer::export($shouldCancelOnBrowserBack)
        ));

        if (!$this->getSkipHandleFailedRecreate()) {
            $recreatedQuote = $this->quoteRecreate->recreate($this->quote);

            if (!$recreatedQuote) {
                $this->logger->addError(sprintf(
                    '[REDIRECT - %s] | [Controller] | [%s:%s] - Could not Recreate Quote on Failed ',
                    $this->payment->getMethod(),
                    __METHOD__,
                    __LINE__
                ));
            } else {
                $this->persistRecreatedQuoteInSession($recreatedQuote);
            }
        }

        /*
         * For browser back button scenario:
         * 1) Recreate the quote for the user to allow retry
         * 2) Based on configuration, either:
         *    a) Cancel the order immediately (old behavior if shouldCancelOnBrowserBack = true)
         *    b) Leave it in pending state - Buckaroo push will cancel it later (new behavior, default)
         * 3) Redirect back to checkout to allow retry
         *
         * For actual failures:
         * 1) Recreate the quote for the user
         * 2) Cancel the order
         * 3) Redirect back to checkout with error message
         */
        $this->addErrorMessageByStatus($statusCode);

        // Update spam limiter for failed/canceled payments (redirect-based payments)
        // This ensures spam prevention works for payments that fail AFTER successful API call
        // (e.g., Riverty risk assessment decline, user cancellation at payment provider)
        try {
            $paymentMethod = $this->payment->getMethodInstance();
            $this->spamLimitService->updateRateLimiterCount($paymentMethod);

            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Spam limiter updated for failed payment',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__
            ));
        } catch (LimitReachException $e) {
            // Limit reached - prevent further attempts
            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Spam limit reached: %s',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__,
                $e->getMessage()
            ));

            $this->spamLimitService->setMaxAttemptsFlags(
                $this->payment,
                $e->getMessage()
            );
            $this->addErrorMessage($e->getMessage());
            // Continue to redirect - error message will be shown
        } catch (\Exception $e) {
            // Log but don't block the flow if spam service fails
            $this->logger->addError(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Spam limiter error: %s',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__,
                $e->getMessage()
            ));
        }

        //skip cancel order for PPE
        if (!empty($this->redirectRequest->getAdditionalInformation('frompayperemail'))) {
            return $this->redirectFailure();
        }

        // For browser back button, check configuration
        if ($isBrowserBack && !$shouldCancelOnBrowserBack) {
            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Browser Back Button Detected - '
                . 'Order left in pending state (config: cancel_on_browser_back = disabled). '
                . 'Quote recreated for retry. Order: %s',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__,
                $this->order->getIncrementId()
            ));

            // Add a status history comment to track this
            $this->order->addCommentToStatusHistory(
                __('Customer returned using browser back button. Order left pending for push notification.'),
                false,
                false
            );
            $this->orderRepository->save($this->order);

        } else {
            // For actual failures OR if config says to cancel on browser back, cancel the order as before
            if ($isBrowserBack) {
                $this->logger->addDebug(sprintf(
                    '[REDIRECT - %s] | [Controller] | [%s:%s] - Browser Back Button Detected - '
                    . 'Order will be canceled (config: cancel_on_browser_back = enabled). Order: %s',
                    $this->payment->getMethod(),
                    __METHOD__,
                    __LINE__,
                    $this->order->getIncrementId()
                ));
            }

            if (!$this->cancelOrder($statusCode)) {
                $this->logger->addError(sprintf(
                    '[REDIRECT - %s] | [Controller] | [%s:%s] - Could not Cancel the Order.',
                    $this->payment->getMethod(),
                    __METHOD__,
                    __LINE__
                ));
            }
        }

        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect Failure | isBrowserBack: %s | cancel: %s',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__,
            LogSanitizer::export($isBrowserBack),
            LogSanitizer::export($shouldCancelOnBrowserBack)
        ));

        return $this->redirectFailure();
    }

    /**
     * Function used by external plugins to skip recreate quote
     *
     * @return false
     */
    public function getSkipHandleFailedRecreate()
    {
        return false;
    }

    /**
     * Adds an error message to the session based on the given status code.
     *
     * @param int $statusCode
     */
    public function addErrorMessageByStatus(int $statusCode): void
    {
        $statusCodeAddErrorMessage = [];
        // phpcs:ignore Magento2.Translation.ConstantUsage -- Using constant for consistency
        $statusCodeAddErrorMessage[BuckarooStatusCode::ORDER_FAILED] = __(self::GENERAL_ERROR_MESSAGE);
        // phpcs:ignore Magento2.Translation.ConstantUsage -- Using constant for consistency
        $statusCodeAddErrorMessage[BuckarooStatusCode::FAILED] = __(self::GENERAL_ERROR_MESSAGE);
        // phpcs:ignore Magento2.Translation.ConstantUsage -- Using constant for consistency
        $statusCodeAddErrorMessage[BuckarooStatusCode::REJECTED] = __(self::GENERAL_ERROR_MESSAGE);
        $statusCodeAddErrorMessage[BuckarooStatusCode::CANCELLED_BY_USER]
            = __('Payment cancelled. You can try again using the same or a different payment method.');

        // phpcs:ignore Magento2.Translation.ConstantUsage -- Using constant for consistency
        $this->addErrorMessage($statusCodeAddErrorMessage[$statusCode] ?? __(self::GENERAL_ERROR_MESSAGE));
    }

    /**
     * Redirect to Failure url, which means we've got a problem
     *
     * @throws Exception
     *
     * @return ResponseInterface
     */
    protected function redirectFailure(): ResponseInterface
    {
        $store = $this->order->getStore();
        if ($this->accountConfig->getFailureRedirectToCheckout($store)) {
            return $this->redirectOnCheckoutForFailedTransaction();
        }

        // Quote is restored directly in handleFailed(), avoid stale deferred restore on a later checkout visit.
        $this->checkoutSession->setRestoreQuoteLastOrder(false);

        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect Failure To Checkout - Set restore quote flag',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__
        ));

        $url = $this->accountConfig->getFailureRedirect($store);

        // Fragment URLs (for example: checkout#payment) must use a raw redirect; Magento's _redirect()
        // would treat them as route paths and produce a noroute.
        if ($url && strpos($url, '#') !== false) {
            // Strip trailing slash from the path only, not from the fragment part.
            [$path, $fragment] = explode('#', $url, 2);
            $url = rtrim($path, '/') . '#' . $fragment;
            if (!preg_match('#^https?://#', $url)) {
                $url = rtrim($this->_url->getBaseUrl(), '/') . '/' . ltrim($url, '/');
            }
            $this->getResponse()->setRedirect($url);
            return $this->getResponse();
        }

        return $this->handleProcessedResponse($url ?: 'checkout');
    }

    /**
     * Redirects to the checkout page for a failed transaction.
     *
     * - Logs the attempt to redirect to checkout for a failed transaction.
     * - If the customer is not logged in, and there's an associated customer ID with the order,
     *   it attempts to retrieve the customer, log them in, and set necessary session data.
     * - If the last real order ID is not set in the checkout session, and the order has an increment ID,
     *   it sets the last real order ID and may restore the quote.
     * - Finally, it handles the processed response for a redirect to the checkout page, specifically
     *   to the payment section, with a query parameter indicating an error.
     *
     * @throws Exception
     *
     * @return ResponseInterface
     */
    private function redirectOnCheckoutForFailedTransaction(): ResponseInterface
    {
        $this->setCustomerAndRestoreQuote('failed');

        // Set the flag to enable quote restoration via the RestoreQuote observer
        $this->checkoutSession->setRestoreQuoteLastOrder($this->order->getId());

        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect Failure To Checkout',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__
        ));

        // Raw redirect to guarantee no trailing slash after the fragment (checkout/#payment/ causes 404).
        $checkoutUrl = rtrim($this->_url->getUrl('checkout', ['_query' => ['bk_e' => 1]]), '/') . '#payment';
        $this->getResponse()->setRedirect($checkoutUrl);
        return $this->getResponse();
    }

    /**
     * Restore the quote for the returning shopper
     *
     * Quote restoration runs against the current checkout session and does not modify the
     * customer session.
     *
     * @param string $status
     */
    protected function setCustomerAndRestoreQuote(string $status): void
    {
        // Subclasses (e.g. IdinProcess) can reach this without an order set.
        if ($this->order === null || !$this->order->getIncrementId()) {
            return;
        }

        if ($this->checkoutSession->getLastRealOrderId()) {
            return;
        }

        $this->checkoutSession->setLastRealOrderId($this->order->getIncrementId());

        // For success or when we want to restore failed quotes
        if ($status == 'success' || !$this->getSkipHandleFailedRecreate()) {
            $this->checkoutSession->restoreQuote();
            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect %s To Checkout - Restore Quote',
                $this->payment ? $this->payment->getMethod() : '',
                __METHOD__,
                __LINE__,
                $status
            ));
        }

        if ($status == 'failed') {
            $this->setSkipHandleFailedRecreate();
        }
    }

    /**
     * Set skip recreating quote on failed transaction
     *
     * @return true
     */
    public function setSkipHandleFailedRecreate()
    {
        return true;
    }

    /**
     * If possible, cancel the order
     *
     * @param int|null $statusCode
     *
     * @throws LocalizedException
     *
     * @return bool
     */
    protected function cancelOrder(?int $statusCode): bool
    {
        return $this->orderService->cancel($this->order, $statusCode);
    }

    /**
     * Get order
     *
     * @return OrderInterface
     */
    public function getOrder()
    {
        return $this->order;
    }

    /**
     * Get Response Parameters
     *
     * @return array
     */
    public function getResponseParameters()
    {
        return $this->redirectRequest->getData();
    }

    /**
     * Create redirect response
     *
     * @return ResponseInterface
     */
    protected function redirectToCheckout(): ResponseInterface
    {
        $this->logger->addDebug(sprintf(
            '[REDIRECT - %s] | [Controller] | [%s:%s] - Redirect To Checkout',
            $this->payment->getMethod(),
            __METHOD__,
            __LINE__
        ));

        $this->setCustomerAndRestoreQuote('success');

        return $this->handleProcessedResponse('checkout', ['_query' => ['bk_e' => 1]]);
    }

    /**
     * Is the invoice for the current order is created after shipment
     *
     * @return bool
     */
    private function isInvoiceCreatedAfterShipment(): bool
    {
        return $this->payment->getAdditionalInformation(
            InvoiceHandlingOptions::INVOICE_HANDLING
        ) == InvoiceHandlingOptions::SHIPMENT;
    }

    /**
     * Persist recreated quote and make it immediately active in checkout session.
     *
     * @param Quote $quote
     */
    private function persistRecreatedQuoteInSession(Quote $quote): void
    {
        try {
            $quote->setIsActive(true);
            $this->cartRepository->save($quote);

            $this->checkoutSession->replaceQuote($quote);
            $this->checkoutSession->setQuoteId($quote->getId());

            $this->logger->addDebug(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Recreated quote in checkout session | quoteId: %s',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__,
                $quote->getId()
            ));
        } catch (Exception $e) {
            $this->logger->addError(sprintf(
                '[REDIRECT - %s] | [Controller] | [%s:%s] - Failed to persist recreated quote in session | [ERROR]: %s',
                $this->payment->getMethod(),
                __METHOD__,
                __LINE__,
                $e->getMessage()
            ));
        }
    }
}
