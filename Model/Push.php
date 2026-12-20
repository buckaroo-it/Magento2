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

namespace Buckaroo\Magento2\Model;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Api\PushInterface;
use Buckaroo\Magento2\Exception as BuckarooException;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Push\PushProcessorsFactory;
use Buckaroo\Magento2\Model\Push\PushTransactionType;
use Buckaroo\Magento2\Model\RequestPush\RequestPushFactory;
use Buckaroo\Magento2\Model\Validator\PushStatusConfirmation;
use Buckaroo\Magento2\Model\Validator\TransactionMode;
use Buckaroo\Magento2\Service\Push\KlarnaMorDataRequestPushDetector;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Buckaroo\Magento2\Service\Push\ReceivedTransactionStatusRestorer;
use Buckaroo\Magento2\Service\Store\StoreEmulator;
use Magento\Framework\App\ObjectManager;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
 */
class Push implements PushInterface
{
    /**
     * How long a push waits for the order lock, in seconds.
     */
    private const LOCK_WAIT_SECONDS = 5;

    /**
     * @var BuckarooLoggerInterface $logger
     */
    public $logger;

    /**
     * @var \Buckaroo\Magento2\Api\Data\PushRequestInterface
     */
    public $pushRequest;

    /**
     * @var PushProcessorsFactory
     */
    private $pushProcessorsFactory;

    /**
     * @var OrderRequestService
     */
    private $orderRequestService;

    /**
     * @var PushTransactionType
     */
    private $pushTransactionType;

    /**
     * @var LockManagerWrapper
     */
    protected $lockManager;

    /**
     * @var KlarnaMorDataRequestPushDetector
     */
    private KlarnaMorDataRequestPushDetector $klarnaMorDataRequestPushDetector;

    /**
     * @var StoreEmulator|null
     */
    private ?StoreEmulator $storeEmulator;

    /**
     * @var ReceivedTransactionStatusRestorer|null
     */
    private $statusRestorer;

    /**
     * @var TransactionMode
     */
    private TransactionMode $transactionMode;

    /**
     * @var PushStatusConfirmation
     */
    private PushStatusConfirmation $pushStatusConfirmation;

    /**
     * @param BuckarooLoggerInterface                $logger
     * @param RequestPushFactory                     $requestPushFactory
     * @param PushProcessorsFactory                  $pushProcessorsFactory
     * @param OrderRequestService                    $orderRequestService
     * @param PushTransactionType                    $pushTransactionType
     * @param LockManagerWrapper                     $lockManager
     * @param KlarnaMorDataRequestPushDetector       $klarnaMorDataRequestPushDetector
     * @param StoreEmulator|null                     $storeEmulator
     * @param ReceivedTransactionStatusRestorer|null $statusRestorer
     * @param TransactionMode|null                   $transactionMode
     * @param PushStatusConfirmation|null            $pushStatusConfirmation
     */
    public function __construct(
        BuckarooLoggerInterface $logger,
        RequestPushFactory $requestPushFactory,
        PushProcessorsFactory $pushProcessorsFactory,
        OrderRequestService $orderRequestService,
        PushTransactionType $pushTransactionType,
        LockManagerWrapper $lockManager,
        KlarnaMorDataRequestPushDetector $klarnaMorDataRequestPushDetector,
        ?StoreEmulator $storeEmulator = null,
        ?ReceivedTransactionStatusRestorer $statusRestorer = null,
        ?TransactionMode $transactionMode = null,
        ?PushStatusConfirmation $pushStatusConfirmation = null
    ) {
        $this->logger = $logger;
        $this->pushRequest = $requestPushFactory->create();
        $this->pushProcessorsFactory = $pushProcessorsFactory;
        $this->orderRequestService = $orderRequestService;
        $this->pushTransactionType = $pushTransactionType;
        $this->lockManager = $lockManager;
        $this->klarnaMorDataRequestPushDetector = $klarnaMorDataRequestPushDetector;
        $this->storeEmulator = $storeEmulator;
        $this->statusRestorer = $statusRestorer;
        $this->transactionMode = $transactionMode ?? new TransactionMode();
        $this->pushStatusConfirmation = $pushStatusConfirmation
            ?? ObjectManager::getInstance()->get(PushStatusConfirmation::class);
    }

    /**
     * @inheritdoc
     *
     * @throws BuckarooException|\Throwable
     *
     * @return bool
     */
    public function receivePush(): bool
    {
        // Load Order
        try {
            $order = $this->orderRequestService->getOrderByRequest($this->pushRequest);
        } catch (BuckarooException $e) {
            if (!empty($this->pushRequest->getRelatedtransactionPartialpayment())) {
                $this->logger->addDebug(sprintf(
                    '[PUSH] | [%s:%s] - Failed pre-order partial payment push, no order found — acknowledging: %s',
                    __METHOD__,
                    __LINE__,
                    $e->getMessage()
                ));
                return true;
            }

            if ($this->klarnaMorDataRequestPushDetector->shouldAcknowledgeWithoutOrder($this->pushRequest)) {
                $this->logger->addDebug(sprintf(
                    '[PUSH] | [KLARNA_MOR] | [%s:%s] - Plaza data request push without order reference'
                    . ' acknowledged | dataRequest: %s | message: %s',
                    __METHOD__,
                    __LINE__,
                    $this->pushRequest->getDatarequest() ?? 'null',
                    $e->getMessage()
                ));
                return true;
            }

            throw $e;
        }

        $orderIncrementID = $order->getIncrementId();
        $this->logger->addDebug(__METHOD__ . '|Lock Name| - ' . var_export($orderIncrementID, true));
        $lockAcquired = $this->acquireOrderLock($orderIncrementID);

        if (!$lockAcquired) {
            $this->logger->addDebug(__METHOD__ . '|lock not acquired|');
            throw new BuckarooException(__('Lock push not acquired'));
        }

        try {
            // The order was read before the lock: read it again so changes made meanwhile are not overwritten
            $order = $this->orderRequestService->reloadOrder();

            // Validate Signature
            $store = $order->getStore();
            $validSignature = $this->pushRequest->validate($store);

            if (!$validSignature) {
                $this->logger->addDebug('
                    [PUSH] | [Webapi] | [' . __METHOD__ . ':' . __LINE__ . '] - Invalid push signature');
                throw new BuckarooException(__('Signature from push is incorrect'));
            }

            if (!$this->transactionMode->matchesOrder($order, $this->pushRequest)) {
                $this->logger->addDebug(sprintf(
                    '[PUSH] | [Webapi] | [%s:%s] - Push environment does not match the order | order: %s',
                    __METHOD__,
                    __LINE__,
                    $orderIncrementID
                ));
                throw new BuckarooException(__('Push does not match the order'));
            }

            if (!$this->pushStatusConfirmation->confirms($order, $this->pushRequest)) {
                throw new BuckarooException(__('Push could not be confirmed'));
            }

            // Process Push in the order's store scope
            return $this->processPushInStoreScope($order);
        } catch (\Throwable $e) {
            $this->logger->addDebug(__METHOD__ . '|Exception|' . $e->getMessage());
            throw $e;
        } finally {
            $this->lockManager->unlockOrder($orderIncrementID);
            $this->logger->addDebug(__METHOD__ . '|Lock released|');
        }
    }

    /**
     * Run the push processor with the order's store emulated
     *
     * The push arrives on rest/V1/buckaroo/push, a REST route with no store code and no store
     * cookie, so Magento\Webapi\Controller\PathProcessor never calls setCurrentStore() and the
     * ambient store is the default store view of the default website. Everything the processor
     * chain reads without an explicit store — order statuses, invoice handling, order and invoice
     * emails, plus any third-party observer it triggers — would resolve against that store instead
     * of the one the order was placed in.
     *
     * This mirrors how Magento itself crosses the same boundary (Order\Email\Sender\*,
     * Order\Pdf\*, Payment\Helper\Data). It is a safety net, not a substitute for passing the
     * store to a known reader.
     *
     * Emulation deliberately starts only after the signature has been validated: the SDK verifies
     * the push against the URI built by UrlInterface::getDirectUrl(), and emulating a store with a
     * different base URL would change that URI and break validation.
     *
     * @param \Magento\Sales\Model\Order $order
     *
     * @throws \Throwable
     *
     * @return bool
     */
    private function processPushInStoreScope($order): bool
    {
        if ($this->storeEmulator === null) {
            return $this->runPushProcessor($order);
        }

        return $this->storeEmulator->emulate(
            $order->getStoreId(),
            function () use ($order) {
                return $this->runPushProcessor($order);
            }
        );
    }

    /**
     * Resolve the push transaction type and hand the push to its processor
     *
     * @param \Magento\Sales\Model\Order $order
     *
     * @throws \Throwable
     *
     * @return bool
     */
    private function runPushProcessor($order): bool
    {
        $pushTransactionType = $this->pushTransactionType->getPushTransactionType($this->pushRequest, $order);
        $pushProcessor = $this->pushProcessorsFactory->get($pushTransactionType);

        try {
            return $pushProcessor->processPush($this->pushRequest);
        } catch (\Throwable $e) {
            $this->restoreRecordedTransactionStatus($pushProcessor);
            throw $e;
        }
    }

    /**
     * Take the order lock, giving up at once when the holder is waiting for Buckaroo.
     *
     * Buckaroo sends the push for a transaction before it answers the request that started the
     * transaction, and waits for the push response. Waiting for the lock that request holds can only
     * end in the timeout, and keeps the shopper or the shipment waiting for it too. The push is
     * refused instead, Buckaroo answers the request, and it sends the push again once the order is
     * saved. Other holders of the lock only work on the order locally, so they are waited for.
     *
     * @param string $orderIncrementID
     *
     * @throws BuckarooException
     *
     * @return bool
     */
    private function acquireOrderLock(string $orderIncrementID): bool
    {
        for ($attempt = 0; $attempt < self::LOCK_WAIT_SECONDS; $attempt++) {
            if ($this->lockManager->isGatewayRequestInProgress($orderIncrementID)) {
                $this->logger->addDebug(__METHOD__ . '|order is waiting for a Buckaroo response|');
                throw new BuckarooException(
                    __('Order %1 is waiting for a Buckaroo response, send the push again later', $orderIncrementID)
                );
            }

            if ($this->lockManager->lockOrder($orderIncrementID, 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Put back the received status the failed push stored
     *
     * So Buckaroo's retry is applied instead of acknowledged as a duplicate.
     *
     * @param mixed $pushProcessor
     *
     * @return void
     */
    private function restoreRecordedTransactionStatus($pushProcessor): void
    {
        if ($this->statusRestorer === null || !method_exists($pushProcessor, 'getRecordedTransactionStatus')) {
            return;
        }

        $recorded = $pushProcessor->getRecordedTransactionStatus();
        if ($recorded === null) {
            return;
        }

        try {
            $this->statusRestorer->restore($recorded);
            $this->logger->addDebug(sprintf(
                '[PUSH] | [Webapi] | [%s:%s] - Push not applied; received status of %s removed for the retry',
                __METHOD__,
                __LINE__,
                $recorded['transaction_key']
            ));
        } catch (\Throwable $e) {
            $this->logger->addError(sprintf(
                '[PUSH] | [Webapi] | [%s:%s] - Could not remove the received status of %s: %s',
                __METHOD__,
                __LINE__,
                $recorded['transaction_key'],
                $e->getMessage()
            ));
        }
    }
}
