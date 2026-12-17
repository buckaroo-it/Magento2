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

namespace Buckaroo\Magento2\Model\Transaction\Status;

use Buckaroo\Magento2\Api\Data\TransactionStatusResponseInterface;
use Buckaroo\Magento2\Exception;
use Buckaroo\Magento2\Model\ConfigProvider\Factory as ConfigFactory;
use Buckaroo\Magento2\Model\ConfigProvider\Method\ConfigProviderInterface;
use Buckaroo\Magento2\Model\OrderStatusFactory;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\NotFoundException;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Model\Order;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Applies a Buckaroo transaction status to its order
 *
 * @SuppressWarnings(PHPMD.CookieAndSessionMisuse)
 */
class ProcessResponse implements ResetAfterRequestInterface
{
    /**
     * @var Order
     */
    protected $order;

    /**
     * @var TransactionStatusResponseInterface
     */
    protected $response;

    /**
     * @var OrderPaymentInterface|null
     */
    protected $payment;

    /**
     * @var OrderStatusFactory
     */
    protected $statusFactory;

    /**
     * @var ConfigFactory
     */
    protected $configFactory;

    /**
     * @var Session
     */
    protected $checkoutSession;

    /**
     * @var ConfigProviderInterface
     */
    protected $paymentConfig;

    /**
     * @param OrderStatusFactory $statusFactory
     * @param ConfigFactory      $configFactory
     * @param Session            $checkoutSession
     */
    public function __construct(
        OrderStatusFactory $statusFactory,
        ConfigFactory $configFactory,
        Session $checkoutSession
    ) {
        $this->statusFactory = $statusFactory;
        $this->configFactory = $configFactory;
        $this->checkoutSession = $checkoutSession;
    }

    /**
     * Process transaction response
     *
     * @param TransactionStatusResponseInterface $response
     * @param Order                              $order
     *
     * @throws NotFoundException|Exception
     *
     * @return array|void
     */
    public function process(
        TransactionStatusResponseInterface $response,
        Order $order
    ) {
        $this->init($response, $order);
        if ($this->isFailed()) {
            $this->handleFailed();
            return [
                "payment_status" => "failed",
                "status_code"    => $response->getStatusCode()
            ];
        }
        if ($this->isSuccessful()) {
            $this->handleSuccessful();
            return [
                "payment_status" => "success",
                "status_code"    => $response->getStatusCode()
            ];
        }
        if ($this->isProcessing()) {
            return [
                "payment_status" => "processing",
                "status_code"    => $response->getStatusCode()
            ];
        }
    }

    /**
     * Set class properties
     *
     * @param TransactionStatusResponseInterface $response
     * @param Order                              $order
     *
     * @throws Exception
     * @throws NotFoundException
     */
    protected function init(
        TransactionStatusResponseInterface $response,
        Order $order
    ) {
        $this->response = $response;
        $this->order = $order;
        $this->payment = $this->order->getPayment();

        if ($this->payment === null) {
            throw new NotFoundException(__('Cannot process order, no payment found'));
        }

        $this->paymentConfig = $this->configFactory->get(
            $this->payment->getMethod()
        );
    }

    /**
     * Check if request has failed
     *
     * @return bool
     */
    protected function isFailed(): bool
    {
        return $this->response->isStatusCode([
            Response::STATUSCODE_REJECTED,
            Response::STATUSCODE_TECHNICAL_ERROR,
            Response::STATUSCODE_VALIDATION_FAILURE,
            Response::STATUSCODE_CANCELLED_BY_MERCHANT,
            Response::STATUSCODE_CANCELLED_BY_USER,
            Response::STATUSCODE_FAILED
        ]);
    }

    /**
     * Handle state when failed
     */
    protected function handleFailed()
    {
        $this->cancelOrder();
        $this->restoreQuote();
    }

    /**
     * Cancel order when failed
     */
    protected function cancelOrder()
    {
        if (!$this->order->isCanceled()) {
            $this->order->cancel();
        }
    }

    /**
     * Restore quote on failed
     *
     * @return bool
     */
    protected function restoreQuote(): bool
    {
        $this->checkoutSession
            ->setLastRealOrderId($this->order->getIncrementId());
        return $this->checkoutSession->restoreQuote();
    }

    /**
     * Is successful transaction
     *
     * @return bool
     */
    protected function isSuccessful(): bool
    {
        return $this->response->isStatusCode(Response::STATUSCODE_SUCCESS);
    }

    /**
     * Handle state when successful
     */
    protected function handleSuccessful()
    {
        $this->updateCheckoutSession();
    }

    /**
     * Update checkout session with the last order data
     */
    protected function updateCheckoutSession()
    {
        $this->checkoutSession
            ->setLastQuoteId($this->order->getQuoteId())
            ->setLastOrderId($this->order->getId())
            ->setLastRealOrderId($this->order->getIncrementId())
            ->setLastOrderStatus($this->order->getStatus())
            ->setLastSuccessQuoteId($this->order->getQuoteId());
    }

    /**
     * Check if request is processing
     *
     * @return bool
     */
    protected function isProcessing(): bool
    {
        return $this->response->isStatusCode([
            Response::STATUSCODE_WAITING_ON_USER_INPUT,
            Response::STATUSCODE_PENDING_PROCESSING,
            Response::STATUSCODE_WAITING_ON_CONSUMER,
            Response::STATUSCODE_PAYMENT_ON_HOLD,
        ]);
    }

    /**
     * Forget the previous request's data (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->response = null;
        $this->order = null;
        $this->payment = null;
        $this->paymentConfig = null;
    }
}
