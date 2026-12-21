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

namespace Buckaroo\Magento2\Model;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Api\PushInterface;
use Buckaroo\Magento2\Exception as BuckarooException;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\Push\PushProcessorsFactory;
use Buckaroo\Magento2\Model\Push\PushTransactionType;
use Buckaroo\Magento2\Model\RequestPush\RequestPushFactory;
use Buckaroo\Magento2\Model\Validator\PushStatusConfirmation;
use Buckaroo\Magento2\Service\Push\KlarnaMorDataRequestPushDetector;
use Buckaroo\Magento2\Service\Push\OrderRequestService;
use Magento\Framework\App\ObjectManager;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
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
     * @var PushStatusConfirmation
     */
    private PushStatusConfirmation $pushStatusConfirmation;

    /**
     * @param BuckarooLoggerInterface           $logger
     * @param RequestPushFactory                $requestPushFactory
     * @param PushProcessorsFactory             $pushProcessorsFactory
     * @param OrderRequestService               $orderRequestService
     * @param PushTransactionType               $pushTransactionType
     * @param LockManagerWrapper                $lockManager
     * @param KlarnaMorDataRequestPushDetector  $klarnaMorDataRequestPushDetector
     * @param PushStatusConfirmation|null       $pushStatusConfirmation
     */
    public function __construct(
        BuckarooLoggerInterface $logger,
        RequestPushFactory $requestPushFactory,
        PushProcessorsFactory $pushProcessorsFactory,
        OrderRequestService $orderRequestService,
        PushTransactionType $pushTransactionType,
        LockManagerWrapper $lockManager,
        KlarnaMorDataRequestPushDetector $klarnaMorDataRequestPushDetector,
        ?PushStatusConfirmation $pushStatusConfirmation = null
    ) {
        $this->logger = $logger;
        $this->pushRequest = $requestPushFactory->create();
        $this->pushProcessorsFactory = $pushProcessorsFactory;
        $this->orderRequestService = $orderRequestService;
        $this->pushTransactionType = $pushTransactionType;
        $this->lockManager = $lockManager;
        $this->klarnaMorDataRequestPushDetector = $klarnaMorDataRequestPushDetector;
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
            // Validate Signature
            $store = $order->getStore();
            $validSignature = $this->pushRequest->validate($store);

            if (!$validSignature) {
                $this->logger->addDebug('
                    [PUSH] | [Webapi] | [' . __METHOD__ . ':' . __LINE__ . '] - Invalid push signature');
                throw new BuckarooException(__('Signature from push is incorrect'));
            }

            if (!$this->pushStatusConfirmation->confirms($order, $this->pushRequest)) {
                throw new BuckarooException(__('Push could not be confirmed'));
            }

            // Get Push Transaction Type
            $pushTransactionType = $this->pushTransactionType->getPushTransactionType($this->pushRequest, $order);

            // Process Push
            $pushProcessor = $this->pushProcessorsFactory->get($pushTransactionType);
            return $pushProcessor->processPush($this->pushRequest);
        } catch (\Throwable $e) {
            $this->logger->addDebug(__METHOD__ . '|Exception|' . $e->getMessage());
            throw $e;
        } finally {
            $this->lockManager->unlockOrder($orderIncrementID);
            $this->logger->addDebug(__METHOD__ . '|Lock released|');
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
}
