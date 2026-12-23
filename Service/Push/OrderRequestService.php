<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please email
 * to support@buckaroo.nl, so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this module to newer
 * versions in the future. If you wish to customize this module for your
 * needs please contact support@buckaroo.nl for more information.
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   https://tldrlegal.com/license/mit-license
 */
declare(strict_types=1);

namespace Buckaroo\Magento2\Service\Push;

use Buckaroo\Magento2\Exception as BuckarooException;
use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Service\Order\OrderCommentHistoryService;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class OrderRequestService
{
    /**
     * @var Order $order
     */
    public $order = null;

    /**
     * @var BuckarooLoggerInterface $logger
     */
    public $logger;

    /**
     * @var Transaction
     */
    private $transaction;

    /**
     * @var OrderEmailService
     */
    private $orderEmailService;

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * @var KlarnaKpOrderService
     */
    private $klarnaKpOrderService;

    /**
     * @var KlarnaMorOrderService
     */
    private KlarnaMorOrderService $klarnaMorOrderService;

    /**
     * @var OrderCommentHistoryService
     */
    private OrderCommentHistoryService $orderCommentHistoryService;

    /**
     * @var OrderRepositoryInterface
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @param Order $order
     * @param BuckarooLoggerInterface $logger
     * @param TransactionInterface $transaction
     * @param OrderEmailService $orderEmailService
     * @param ResourceConnection $resourceConnection
     * @param KlarnaKpOrderService $klarnaKpOrderService
     * @param KlarnaMorOrderService $klarnaMorOrderService
     * @param OrderCommentHistoryService $orderCommentHistoryService
     * @param OrderRepositoryInterface $orderRepository
     */
    public function __construct(
        Order $order,
        BuckarooLoggerInterface $logger,
        TransactionInterface $transaction,
        OrderEmailService $orderEmailService,
        ResourceConnection $resourceConnection,
        KlarnaKpOrderService $klarnaKpOrderService,
        KlarnaMorOrderService $klarnaMorOrderService,
        OrderCommentHistoryService $orderCommentHistoryService,
        OrderRepositoryInterface $orderRepository
    ) {
        $this->order = $order;
        $this->logger = $logger;
        $this->transaction = $transaction;
        $this->orderEmailService = $orderEmailService;
        $this->resourceConnection = $resourceConnection;
        $this->klarnaKpOrderService = $klarnaKpOrderService;
        $this->klarnaMorOrderService = $klarnaMorOrderService;
        $this->orderCommentHistoryService = $orderCommentHistoryService;
        $this->orderRepository = $orderRepository;
    }

    /**
     * Load the order from the Push Data based on the Order Increment ID or transaction key.
     *
     * @param PushRequestInterface|null $pushRequest
     *
     * @throws \Exception
     *
     * @return Order
     */
    public function getOrderByRequest(?PushRequestInterface $pushRequest = null)
    {
        if ($this->order->getId()) {
            return $this->order;
        } else {
            $brqOrderId = $this->getOrderIncrementIdFromRequest($pushRequest);

            $this->order->loadByIncrementId((string)$brqOrderId);

            if (!$this->order->getId()) {
                $this->logger->addDebug(sprintf(
                    '[ORDER] | [Service] | [%s:%s] - Order could not be loaded by Invoice Number or Order Number',
                    __METHOD__,
                    __LINE__
                ));
                // Try to get order by transaction id on payment.
                $this->order = $this->getOrderByTransactionKey($pushRequest);
            }
        }

        return $this->order;
    }

    /**
     * Get the order increment ID based on the invoice number or order number.
     *
     * @param PushRequestInterface $pushRequest
     *
     * @return string|null
     */
    protected function getOrderIncrementIdFromRequest($pushRequest): ?string
    {
        $brqOrderId = null;

        if (!empty($pushRequest->getInvoiceNumber()) && strlen($pushRequest->getInvoiceNumber()) > 0) {
            $brqOrderId = $pushRequest->getInvoiceNumber();
        }

        if (!empty($pushRequest->getOrderNumber()) && strlen($pushRequest->getOrderNumber()) > 0) {
            $brqOrderId = $pushRequest->getOrderNumber();
        }

        return $brqOrderId;
    }

    /**
     * Get the order by its payment transaction key when the push omits the order id.
     *
     * @param PushRequestInterface $pushRequest
     *
     * @throws \Exception
     *
     * @return Order
     */
    protected function getOrderByTransactionKey($pushRequest)
    {
        $order = $this->getOrderByPaymentTransaction($pushRequest);

        if (!$order || !$order->getId()) {
            $order = $this->getOrderByKlarnaReservationNumber($pushRequest);
        }

        if (!$order || !$order->getId()) {
            $order = $this->getOrderByKlarnaMorDataRequestKey($pushRequest);
        }

        if (!$order || !$order->getId()) {
            throw new BuckarooException(__('There was no order found by transaction Id'));
        }

        return $order;
    }

    /**
     * Get the order of the payment transaction that is stored under a key of the push
     *
     * @param PushRequestInterface $pushRequest
     *
     * @return Order|null
     */
    private function getOrderByPaymentTransaction($pushRequest)
    {
        $trxId = $this->getTransactionKey($pushRequest);

        $this->transaction->load($trxId, 'txn_id');
        $order = $this->transaction->getOrder();

        if ((!$order || !$order->getId()) && $this->hasOtherKlarnaDataRequestKey($pushRequest, $trxId)) {
            // A Klarna payment can be stored under its data request key. The transaction keeps the
            // order of the first lookup, so it is resolved again for the second one.
            $this->transaction->load($pushRequest->getDatarequest(), 'txn_id');
            $this->transaction->setOrder();
            $order = $this->transaction->getOrder();
        }

        return $order;
    }

    /**
     * Whether a Klarna push carries a data request key that was not used for the lookup yet
     *
     * @param PushRequestInterface $pushRequest
     * @param string               $usedKey
     *
     * @return bool
     */
    private function hasOtherKlarnaDataRequestKey($pushRequest, string $usedKey): bool
    {
        $dataRequestKey = (string)$pushRequest->getDatarequest();
        if ($dataRequestKey === '' || $dataRequestKey === $usedKey) {
            return false;
        }

        $services = [
            $pushRequest->getPrimaryService(),
            $pushRequest->getTransactionMethod(),
            $pushRequest->getPaymentMethod(),
        ];
        foreach ($services as $service) {
            if (is_string($service) && stripos($service, 'klarna') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Try to find the order by the Klarna KP reservation number when no transaction record exists.
     * This covers cancel pushes sent directly from Buckaroo plaza where brq_transactions is absent
     * but brq_SERVICE_klarnakp_ReservationNumber is present.
     *
     * @param PushRequestInterface $pushRequest
     *
     * @return Order|null
     */
    protected function getOrderByKlarnaReservationNumber($pushRequest): ?Order
    {
        $reservationNumber = $pushRequest->getServiceKlarnakpReservationnumber(); // @phpstan-ignore-line

        if (empty($reservationNumber)) {
            return null;
        }

        $order = $this->klarnaKpOrderService->getOrderByReservationNumber($reservationNumber);

        if ($order !== null) {
            $this->order = $order;
        }

        return $order;
    }

    /**
     * Try to find the order by the Klarna MOR DataRequest key or a pending ExtendReservation push key.
     *
     * @param PushRequestInterface $pushRequest
     *
     * @return Order|null
     */
    protected function getOrderByKlarnaMorDataRequestKey($pushRequest): ?Order
    {
        foreach ($this->getKlarnaMorDataRequestLookupKeys($pushRequest) as $dataRequestKey) {
            $order = $this->klarnaMorOrderService->getOrderByDataRequestKey($dataRequestKey);

            if ($order === null) {
                $order = $this->klarnaMorOrderService->getOrderByPendingDataRequestPushKey($dataRequestKey);
            }

            if ($order !== null) {
                $this->order = $order;
                return $order;
            }
        }

        return null;
    }

    /**
     * Collect candidate Klarna MOR data request keys from the push payload.
     *
     * @param PushRequestInterface $pushRequest
     *
     * @return string[]
     */
    protected function getKlarnaMorDataRequestLookupKeys($pushRequest): array
    {
        $keys = [];

        if (!empty($pushRequest->getDatarequest())) {
            $keys[] = $pushRequest->getDatarequest();
        }

        if (method_exists($pushRequest, 'getRelatedDatarequest')) {
            $relatedKey = $pushRequest->getRelatedDatarequest();
            if (!empty($relatedKey)) {
                $keys[] = $relatedKey;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Retrieves the transaction key from the push request.
     *
     * @param PushRequestInterface $pushRequest
     *
     * @return string
     */
    protected function getTransactionKey($pushRequest): string
    {
        $trxId = '';

        if (!empty($pushRequest->getTransactions())) {
            $trxId = $pushRequest->getTransactions();
        }

        // A data request key identifies the order only when the push names no transaction.
        if ($trxId === '' && !empty($pushRequest->getDatarequest())) {
            $trxId = $pushRequest->getDatarequest();
        }

        if (!empty($pushRequest->getRelatedtransactionRefund())) {
            $trxId = $pushRequest->getRelatedtransactionRefund();
        }

        return $trxId;
    }

    /**
     * Try to add a notification note to the order comments.
     *
     * @param string $message
     */
    public function setOrderNotificationNote($message): void
    {
        $note = 'Buckaroo attempted to update this order, but failed: ' . $message;
        try {
            $this->orderCommentHistoryService->add($this->order, $note);
        } catch (\Exception $e) {
            $this->logger->addError(sprintf(
                '[ORDER] | [Service] | [%s:%s] - Set Order Notification Note Failed | [ERROR]: %s',
                __METHOD__,
                __LINE__,
                $e->getMessage()
            ));
        }
    }

    /**
     * Updates the order state and add a comment.
     *
     * @param string $orderState
     * @param string $newStatus
     * @param string $description
     * @param bool   $force
     * @param bool   $dontSaveOrderUponSuccessPush
     *
     * @throws \Exception
     */
    public function updateOrderStatus(
        string $orderState,
        string $newStatus,
        string $description,
        bool $force = false,
        bool $dontSaveOrderUponSuccessPush = false
    ): void {
        $this->logger->addDebug(sprintf(
            '[ORDER] | [Service] | [%s:%s] - Updates the order state and add a comment | data: %s',
            __METHOD__,
            __LINE__,
            var_export([
                'orderState' => $orderState,
                'newStatus'  => $newStatus,
                'description' => $description
            ], true)
        ));

        // Always set the order state - this is crucial for admin dropdown
        $this->order->setState($orderState);

        if ($this->order->getState() == $orderState || $force) {
            if ($dontSaveOrderUponSuccessPush) {
                $this->order->setStatus($newStatus);
                $this->order->addCommentToStatusHistory($description)
                    ->setIsCustomerNotified(false)
                    ->setStatus($newStatus);
                $this->orderRepository->save($this->order);
            } else {
                $this->order->addCommentToStatusHistory($description, $newStatus);
                $this->orderRepository->save($this->order);
            }
        } else {
            if ($dontSaveOrderUponSuccessPush) {
                $this->orderCommentHistoryService->add($this->order, $description);
            } else {
                $this->order->addCommentToStatusHistory($description);
                $this->orderRepository->save($this->order);
            }
        }

        $this->logger->addDebug(sprintf(
            '[ORDER] | [Service] | [%s:%s] - Order state and status updated successfully | finalState: %s | finalStatus: %s',
            __METHOD__,
            __LINE__,
            $this->order->getState(),
            $this->order->getStatus()
        ));
    }

    /**
     * Sends order email to the customer.
     *
     * @param Order $order
     * @param bool  $forceSyncMode
     *
     * @return bool
     */
    public function sendOrderEmail(Order $order, bool $forceSyncMode = false): bool
    {
        return $this->orderEmailService->sendOrderEmail($order, $forceSyncMode);
    }

    /**
     * Sends order invoice email to the customer.
     *
     * @param Invoice $invoice
     * @param bool    $forceSyncMode
     *
     * @throws \Exception
     *
     * @return bool
     */
    public function sendInvoiceEmail(Invoice $invoice, bool $forceSyncMode = false): bool
    {
        return $this->orderEmailService->sendInvoiceEmail($invoice, $forceSyncMode);
    }

    /**
     * Update the persisted order totals directly in the sales_order table.
     *
     * @param Order $order
     *
     * @return bool
     */
    public function updateTotalOnOrder($order)
    {

        try {
            $connection = $this->resourceConnection->getConnection();
            $connection->update(
                $connection->getTableName('sales_order'),
                [
                    'total_due'       => $order->getTotalDue(),
                    'base_total_due'  => $order->getBaseTotalDue(),
                    'total_paid'      => $order->getTotalPaid(),
                    'base_total_paid' => $order->getBaseTotalPaid(),
                ],
                $connection->quoteInto('entity_id = ?', $order->getId())
            );

            return true;
        } catch (\Exception $exception) {
            return false;
        }
    }

    /**
     * Save the current order and reload it from the database.
     *
     * @throws \Exception
     */
    public function saveAndReloadOrder()
    {
        $this->orderRepository->save($this->order);
        $this->loadOrder();
    }

    /**
     * Load the order from the Push Data based on the Order Increment ID or transaction key.
     *
     * @throws \Exception
     */
    public function loadOrder()
    {
        $brqOrderId = $this->getOrderByRequest()->getIncrementId();
        $this->order->loadByIncrementId((string)$brqOrderId);
    }
}
