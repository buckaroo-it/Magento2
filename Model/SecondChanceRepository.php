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
declare (strict_types = 1);

namespace Buckaroo\Magento2\Model;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Helper\StoreId;
use Buckaroo\Magento2\Api\Data\SecondChanceInterfaceFactory;
use Buckaroo\Magento2\Api\Data\SecondChanceSearchResultsInterfaceFactory;
use Buckaroo\Magento2\Api\SecondChanceRepositoryInterface;
use Buckaroo\Magento2\Model\ResourceModel\SecondChance as ResourceSecondChance;
use Buckaroo\Magento2\Model\ResourceModel\SecondChance\CollectionFactory as SecondChanceCollectionFactory;
use Buckaroo\Magento2\Model\SecondChance\FollowUpOrderFinder;
use Buckaroo\Magento2\Model\Method\PayPerEmail;
use Buckaroo\Magento2\Model\Method\Transfer;
use Exception;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Customer\Model\AddressFactory;
use Magento\Framework\Api\DataObjectHelper;
use Magento\Framework\Api\ExtensibleDataObjectConverter;
use Magento\Framework\Api\ExtensionAttribute\JoinProcessorInterface;
use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\StateException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Math\Random;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Payment\Helper\Data;
use Magento\Payment\Model\InfoInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory as QuoteCollectionFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address\Renderer;
use Magento\Sales\Model\Order\Email\Container\ShipmentIdentity;
use Magento\Sales\Model\OrderFactory;
use Magento\SalesSequence\Model\Manager;
use Magento\Store\Model\StoreManagerInterface;
use Buckaroo\Magento2\Api\Data\SecondChanceInterface;
use Magento\Catalog\Model\Product\Type;
use Buckaroo\Magento2\Service\Sales\Quote\Recreate as QuoteRecreateService;

/**
 * @SuppressWarnings(PHPMD.TooManyFields)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CookieAndSessionMisuse)
 */
class SecondChanceRepository implements SecondChanceRepositoryInterface
{
    /**
     * How long a record keeps retrying while its order still carries a placeholder email.
     *
     * Express checkout methods place the order with a placeholder address and replace it
     * moments later, so a short retry window is needed. Past that the address is never going
     * to change, and without a cut-off the record would be re-examined - and logged - on
     * every cron run for the rest of its life.
     */
    private const PLACEHOLDER_EMAIL_GRACE_HOURS = 1;

    /**
     * How long a newer order that is still waiting for its payment result holds back a reminder.
     *
     * With "send after 0 hours" the cron can run while the customer is still paying the order that replaced the
     * abandoned one. Past this window that payment is not going to complete, so the reminder goes out after all.
     */
    private const FOLLOW_UP_PAYMENT_GRACE_HOURS = 1;

    /**
     * Status of a record whose reminder link has been redeemed, which makes the link single-use
     *
     * Every other status only describes how the reminders were processed ("completed" means
     * both were sent, "error" that the second one failed), so the link sent earlier stays valid.
     */
    private const STATUS_REDEEMED = 'clicked';

    /**
     * @var SecondChanceFactory
     */
    protected $secondChanceFactory;

    /**
     * @var ResourceSecondChance
     */
    protected $resource;

    /**
     * @var SecondChanceSearchResultsInterfaceFactory
     */
    protected $searchResultsFactory;

    /**
     * @var ExtensibleDataObjectConverter
     */
    protected $extensibleDataObjectConverter;

    /**
     * @var SecondChanceCollectionFactory
     */
    protected $secondChanceCollectionFactory;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var SecondChanceInterfaceFactory
     */
    protected $dataSecondChanceFactory;

    /**
     * @var DataObjectHelper
     */
    protected $dataObjectHelper;

    /**
     * @var DataObjectProcessor
     */
    protected $dataObjectProcessor;

    /**
     * @var JoinProcessorInterface
     */
    protected $extensionAttributesJoinProcessor;

    /**
     * @var CollectionProcessorInterface
     */
    private $collectionProcessor;

    /**
     * @var \Buckaroo\Magento2\Logging\Log
     */
    protected $logging;

    /**
     * @var \Buckaroo\Magento2\Model\ConfigProvider\SecondChance
     */
    protected $configProvider;

    /**
     * @var DateTime
     */
    protected $dateTime;

    /**
     * @var Random
     */
    protected $mathRandom;

    /**
     * @var OrderFactory
     */
    protected $orderFactory;

    /**
     * @var AddressFactory
     */
    protected $addressFactory;

    /**
     * @var StockRegistryInterface
     */
    protected $stockRegistry;

    /**
     * @var StateInterface
     */
    protected $inlineTranslation;

    /**
     * @var TransportBuilder
     */
    protected $transportBuilder;

    /**
     * @var Renderer
     */
    protected $addressRenderer;

    /**
     * @var Data
     */
    protected $paymentHelper;

    /**
     * @var ShipmentIdentity
     */
    protected $identityContainer;

    /**
     * @var QuoteRecreateService
     */
    protected $quoteRecreate;

    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var QuoteFactory
     */
    protected $quoteFactory;

    /**
     * @var Manager
     */
    protected $orderIncrementIdChecker;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @var FollowUpOrderFinder
     */
    private $followUpOrderFinder;

    /**
     * @var QuoteCollectionFactory
     */
    private $quoteCollectionFactory;

    /**
     * @var PaymentGroupTransaction
     */
    private $groupTransaction;

    /**
     * @param ResourceSecondChance                                 $resource
     * @param SecondChanceFactory                                  $secondChanceFactory
     * @param SecondChanceInterfaceFactory                         $dataSecondChanceFactory
     * @param SecondChanceCollectionFactory                        $secondChanceCollectionFactory
     * @param SecondChanceSearchResultsInterfaceFactory            $searchResultsFactory
     * @param DataObjectHelper                                     $dataObjectHelper
     * @param DataObjectProcessor                                  $dataObjectProcessor
     * @param StoreManagerInterface                                $storeManager
     * @param CollectionProcessorInterface                         $collectionProcessor
     * @param JoinProcessorInterface                               $extensionAttributesJoinProcessor
     * @param ExtensibleDataObjectConverter                        $extensibleDataObjectConverter
     * @param \Buckaroo\Magento2\Logging\Log                       $logging
     * @param \Buckaroo\Magento2\Model\ConfigProvider\SecondChance $configProvider
     * @param Random                                               $mathRandom
     * @param DateTime                                             $dateTime
     * @param OrderFactory                                         $orderFactory
     * @param AddressFactory                                       $addressFactory
     * @param StockRegistryInterface                               $stockRegistry
     * @param StateInterface                                       $inlineTranslation
     * @param TransportBuilder                                     $transportBuilder
     * @param Renderer                                             $addressRenderer
     * @param Data                                                 $paymentHelper
     * @param ShipmentIdentity                                     $identityContainer
     * @param QuoteRecreateService                                 $quoteRecreate
     * @param \Magento\Checkout\Model\Session                      $checkoutSession
     * @param QuoteFactory                                         $quoteFactory
     * @param Manager                                              $orderIncrementIdChecker
     * @param CartRepositoryInterface                              $cartRepository
     * @param FollowUpOrderFinder                                  $followUpOrderFinder
     * @param QuoteCollectionFactory|null                          $quoteCollectionFactory
     * @param PaymentGroupTransaction|null                         $groupTransaction
     */
    public function __construct(
        ResourceSecondChance $resource,
        SecondChanceFactory $secondChanceFactory,
        SecondChanceInterfaceFactory $dataSecondChanceFactory,
        SecondChanceCollectionFactory $secondChanceCollectionFactory,
        SecondChanceSearchResultsInterfaceFactory $searchResultsFactory,
        DataObjectHelper $dataObjectHelper,
        DataObjectProcessor $dataObjectProcessor,
        StoreManagerInterface $storeManager,
        CollectionProcessorInterface $collectionProcessor,
        JoinProcessorInterface $extensionAttributesJoinProcessor,
        ExtensibleDataObjectConverter $extensibleDataObjectConverter,
        \Buckaroo\Magento2\Logging\Log $logging,
        \Buckaroo\Magento2\Model\ConfigProvider\SecondChance $configProvider,
        Random $mathRandom,
        DateTime $dateTime,
        OrderFactory $orderFactory,
        AddressFactory $addressFactory,
        StockRegistryInterface $stockRegistry,
        StateInterface $inlineTranslation,
        TransportBuilder $transportBuilder,
        Renderer $addressRenderer,
        Data $paymentHelper,
        ShipmentIdentity $identityContainer,
        QuoteRecreateService $quoteRecreate,
        \Magento\Checkout\Model\Session $checkoutSession,
        QuoteFactory $quoteFactory,
        Manager $orderIncrementIdChecker,
        CartRepositoryInterface $cartRepository,
        FollowUpOrderFinder $followUpOrderFinder,
        ?QuoteCollectionFactory $quoteCollectionFactory = null,
        ?PaymentGroupTransaction $groupTransaction = null
    ) {
        $this->resource                         = $resource;
        $this->secondChanceFactory              = $secondChanceFactory;
        $this->secondChanceCollectionFactory    = $secondChanceCollectionFactory;
        $this->searchResultsFactory             = $searchResultsFactory;
        $this->dataObjectHelper                 = $dataObjectHelper;
        $this->dataSecondChanceFactory          = $dataSecondChanceFactory;
        $this->dataObjectProcessor              = $dataObjectProcessor;
        $this->storeManager                     = $storeManager;
        $this->collectionProcessor              = $collectionProcessor;
        $this->extensionAttributesJoinProcessor = $extensionAttributesJoinProcessor;
        $this->extensibleDataObjectConverter    = $extensibleDataObjectConverter;
        $this->logging                          = $logging;
        $this->configProvider                   = $configProvider;
        $this->mathRandom                       = $mathRandom;
        $this->dateTime                         = $dateTime;
        $this->orderFactory                     = $orderFactory;
        $this->addressFactory                   = $addressFactory;
        $this->stockRegistry                    = $stockRegistry;
        $this->inlineTranslation                = $inlineTranslation;
        $this->transportBuilder                 = $transportBuilder;
        $this->addressRenderer                  = $addressRenderer;
        $this->paymentHelper                    = $paymentHelper;
        $this->identityContainer                = $identityContainer;
        $this->quoteRecreate                    = $quoteRecreate;
        $this->checkoutSession                  = $checkoutSession;
        $this->quoteFactory                     = $quoteFactory;
        $this->orderIncrementIdChecker          = $orderIncrementIdChecker;
        $this->cartRepository                   = $cartRepository;
        $this->followUpOrderFinder              = $followUpOrderFinder;
        $this->quoteCollectionFactory           = $quoteCollectionFactory
            ?: ObjectManager::getInstance()->get(QuoteCollectionFactory::class);
        $this->groupTransaction                 = $groupTransaction
            ?: ObjectManager::getInstance()->get(PaymentGroupTransaction::class);
    }

    /**
     * @inheritdoc
     */
    public function save(SecondChanceInterface $secondChance)
    {
        $secondChanceData = $this->extensibleDataObjectConverter->toNestedArray(
            $secondChance,
            [],
            SecondChanceInterface::class
        );

        $secondChanceModel = $this->secondChanceFactory->create()->setData($secondChanceData);

        try {
            $this->resource->save($secondChanceModel);
        } catch (Exception $exception) {
            throw new CouldNotSaveException(
                __(
                    'Could not save the secondChance: %1',
                    $exception->getMessage()
                )
            );
        }
        return $secondChanceModel->getDataModel();
    }

    /**
     * @inheritdoc
     */
    public function get($secondChanceId)
    {
        $secondChance = $this->secondChanceFactory->create();
        $this->resource->load($secondChance, $secondChanceId);
        if (!$secondChance->getId()) {
            throw new NoSuchEntityException(__('SecondChance with id "%1" does not exist.', $secondChanceId));
        }
        return $secondChance->getDataModel();
    }

    /**
     * @inheritdoc
     */
    public function getByOrderId(string $orderId): SecondChanceInterface
    {
        $secondChance = $this->secondChanceFactory->create();
        $this->resource->load($secondChance, $orderId, 'order_id');
        if (!$secondChance->getId()) {
            throw new NoSuchEntityException(__('SecondChance with order id "%1" does not exist.', $orderId));
        }
        return $secondChance->getDataModel();
    }

    /**
     * @inheritdoc
     */
    public function getList(SearchCriteriaInterface $criteria)
    {
        $collection = $this->secondChanceCollectionFactory->create();

        $this->extensionAttributesJoinProcessor->process($collection, SecondChanceInterface::class);
        $this->collectionProcessor->process($criteria, $collection);

        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($criteria);

        $items = [];
        foreach ($collection as $model) {
            $items[] = $model->getDataModel();
        }

        $searchResults->setItems($items);
        $searchResults->setTotalCount($collection->getSize());
        return $searchResults;
    }

    /**
     * @inheritdoc
     */
    public function delete(SecondChanceInterface $secondChance)
    {
        try {
            $secondChanceModel = $this->secondChanceFactory->create();
            $this->resource->load($secondChanceModel, $secondChance->getOrderId(), 'order_id');
            if (!$secondChanceModel->getId()) {
                throw new NoSuchEntityException(__('SecondChance record not found for order: %1', $secondChance->getOrderId()));
            }
            $this->resource->delete($secondChanceModel);
        } catch (Exception $exception) {
            throw new CouldNotDeleteException(
                __(
                    'Could not delete the SecondChance: %1',
                    $exception->getMessage()
                )
            );
        }
        return true;
    }

    /**
     * @inheritdoc
     */
    public function deleteById($secondChanceId)
    {
        return $this->delete($this->get($secondChanceId));
    }

    /**
     * Delete SecondChance by order ID
     *
     * @param mixed $orderId
     * @throws LocalizedException
     */
    public function deleteByOrderId($orderId)
    {
        try {
            $secondChance = $this->getByOrderId($orderId);
            return $this->delete($secondChance);
        } catch (NoSuchEntityException $e) {
            return true; // Already deleted
        }
    }

    /**
     * Delete older records based on configuration
     *
     * @param mixed $store
     * @return int
     */
    public function deleteOlderRecords($store)
    {
        if (!$this->configProvider->isRecordPruningEnabled($store)) {
            return 0;
        }

        $collection = $this->secondChanceCollectionFactory->create()
            ->addStoreFilter((int) $store->getId())
            ->addRemovableFilter(
                $this->configProvider->getSecondChanceDeleteAfterDays($store),
                $this->configProvider->getReminderWindowHours($store)
            );

        $deletedRecords = 0;
        foreach ($collection as $item) {
            try {
                $this->resource->delete($item);
                $deletedRecords++;
            } catch (Exception $e) {
                $this->logging->addError('Error deleting SecondChance record: ' . $e->getMessage());
            }
        }

        return $deletedRecords;
    }

    /**
     * Extract base order ID by removing all suffixes (e.g., "000000230-1-1" becomes "000000230")
     *
     * @param string $orderId
     * @return string
     */
    private function getBaseOrderId($orderId)
    {
        // Remove all suffixes like -1, -2, -1-1, etc.
        // Match the pattern: any number of "-digit" or "-digit-digit" suffixes at the end
        return preg_replace('/(-\d+)+$/', '', $orderId);
    }

    /**
     * Load the record of a base order in its store (increment IDs are only unique per store)
     *
     * @param string   $baseOrderId
     * @param int|null $storeId
     *
     * @throws NoSuchEntityException
     *
     * @return \Buckaroo\Magento2\Model\SecondChance
     */
    private function getRecordModel(string $baseOrderId, ?int $storeId)
    {
        $collection = $this->secondChanceCollectionFactory->create();
        $collection->addFieldToFilter('order_id', $baseOrderId);
        if ($storeId !== null) {
            $collection->addFieldToFilter('store_id', $storeId);
        }

        /** @var \Buckaroo\Magento2\Model\SecondChance $record */
        $record = $collection->getFirstItem();
        if (!$record->getId()) {
            throw new NoSuchEntityException(__('SecondChance with order id "%1" does not exist.', $baseOrderId));
        }

        return $record;
    }

    /**
     * Load an order by increment ID in the given store
     *
     * @param string   $incrementId
     * @param int|null $storeId Falls back to a lookup by increment ID alone
     *
     * @return \Magento\Sales\Model\Order
     */
    private function loadOrder(string $incrementId, ?int $storeId)
    {
        $order = $this->orderFactory->create();

        return $storeId !== null
            ? $order->loadByIncrementIdAndStoreId($incrementId, $storeId)
            : $order->loadByIncrementId($incrementId);
    }

    /**
     * Create a SecondChance record for order
     *
     * @param OrderInterface $order
     *
     * @return SecondChanceInterface|null
     */
    public function createSecondChance($order)
    {
        if (!$this->configProvider->isSecondChanceEnabled($order->getStore())) {
            return null;
        }

        try {
            // Always use base order ID (without any suffixes) for second chance tracking
            $baseOrderId = $this->getBaseOrderId($order->getIncrementId());
            $storeId = StoreId::normalize($order->getStoreId());

            // Check if a second chance record already exists for this base order in its store
            try {
                $existingRecord = $this->getRecordModel($baseOrderId, $storeId)->getDataModel();

                // If it exists and is in a final state (completed/clicked), reactivate it
                if (in_array($existingRecord->getStatus(), ['completed', 'clicked', 'order_paid'])) {
                    $this->logging->addDebug('Reactivating existing SecondChance record for base order: ' . $baseOrderId);

                    // Create new token for security
                    $token = $this->mathRandom->getRandomString(32);

                    // Reset the record for a fresh second chance attempt
                    // Load by order_id instead of entity_id (which data model doesn't expose)
                    $secondChance = $this->getRecordModel($baseOrderId, $storeId);
                    $secondChance->setToken($token);
                    $secondChance->setStatus('pending');
                    $secondChance->setStep(0);
                    $secondChance->setFirstEmailSent(null);
                    $secondChance->setSecondEmailSent(null);
                    $secondChance->setLastOrderId(null);
                    $secondChance->setCreatedAt($this->dateTime->gmtDate());
                    $this->resource->save($secondChance);

                    return $secondChance->getDataModel();
                } else {
                    // Record exists and is still active, don't create duplicate
                    $this->logging->addDebug('SecondChance record already exists for base order: ' . $baseOrderId);
                    return $existingRecord;
                }
            } catch (NoSuchEntityException $e) {
                $this->logging->addDebug('No existing SecondChance record found for base order: ' . $baseOrderId . ' - creating new record');
            }

            $token = $this->mathRandom->getRandomString(32);

            $secondChance = $this->dataSecondChanceFactory->create();
            $secondChance->setOrderId($baseOrderId);
            $secondChance->setStoreId(StoreId::normalize($order->getStoreId()));
            $secondChance->setCustomerEmail($order->getCustomerEmail());
            $secondChance->setToken($token);
            $secondChance->setStatus('pending');
            $secondChance->setStep(0);
            $secondChance->setCreatedAt($this->dateTime->gmtDate());

            $savedSecondChance = $this->save($secondChance);

            $this->logging->addDebug('SecondChance record created for base order: ' . $baseOrderId . ' (from order: ' . $order->getIncrementId() . ')');

            return $savedSecondChance;
        } catch (Exception $e) {
            $this->logging->addError('Failed to create SecondChance record: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Find the first free increment ID with suffix (matching original standalone plugin behavior)
     *
     * @param string   $orderId
     * @param int|null $storeId Increment IDs are only unique per store
     *
     * @throws Exception
     *
     * @return string|null
     */
    private function getAvailableIncrementId($orderId, ?int $storeId = null)
    {
        $this->logging->addDebug(__METHOD__ . '|getAvailableIncrementId|' . $orderId);

        // Loop from 1-100 to find first available increment ID (matching original plugin)
        for ($i = 1; $i < 100; $i++) {
            $newOrderId = $orderId . '-' . $i;

            // Check if this increment ID is already used
            $existingOrder = $this->loadOrder($newOrderId, $storeId);
            if (!$existingOrder->getId()) {
                $this->logging->addDebug(__METHOD__ . '|setReservedOrderId|' . $newOrderId);

                // Only the recreated quote may carry this ID. The session quote and the original
                // quote stay in the customer's account, and an order placed from them later would
                // reuse an increment ID that the Second Chance order has already taken.
                return $newOrderId;
            }
        }

        // If all 100 attempts are used (unlikely), log warning
        $this->logging->addError(__METHOD__ . '|Could not find available increment ID for order|' . $orderId);
        return null;
    }

    /**
     * Get SecondChance by token and recreate quote
     *
     * The link is single-use and expires a configured number of days after the last reminder.
     *
     * @param mixed $token
     *
     * @throws Exception
     */
    public function getSecondChanceByToken($token)
    {
        $secondChance = $this->getRecordByToken($token);
        $status = $this->assertLinkRedeemable($secondChance);

        // Always load the base order (without suffixes) for recreation
        $baseOrderId = $this->getBaseOrderId($secondChance->getOrderId());
        $order = $this->loadOrder($baseOrderId, StoreId::normalize($secondChance->getStoreId()));

        // Once the order is paid the link must not rebuild the cart, or the customer
        // could pay for the same products again.
        if ($this->isOrderPaid($order)) {
            $this->setFinalStatus($secondChance, 'order_paid');
            throw new StateException(__('This order has already been paid.'));
        }

        // Redeem the link; a concurrent request that redeemed it first wins
        if (!$this->resource->claimStatus((int) $secondChance->getId(), $status, self::STATUS_REDEEMED)) {
            throw new StateException(__('This link has already been used.'));
        }
        $secondChance->setStatus(self::STATUS_REDEEMED);

        $this->restoreQuoteOrReleaseLink($secondChance, $order, $baseOrderId, $status);

        return $secondChance->getDataModel();
    }

    /**
     * Check that a reminder link can still be used, without redeeming it
     *
     * @param mixed $token
     * @return void
     * @throws NoSuchEntityException
     * @throws StateException
     */
    public function assertTokenRedeemable($token): void
    {
        $secondChance = $this->getRecordByToken($token);
        $this->assertLinkRedeemable($secondChance);

        $order = $this->loadOrder(
            $this->getBaseOrderId($secondChance->getOrderId()),
            StoreId::normalize($secondChance->getStoreId())
        );
        if (!$order->getId()) {
            // Nothing to restore: confirming would only fail
            throw new NoSuchEntityException(__('Invalid token.'));
        }
        if ($this->isOrderPaid($order)) {
            throw new StateException(__('This order has already been paid.'));
        }
    }

    /**
     * Whether the order, or an order placed from one of its reminder links, has been paid
     *
     * Only these orders count. The status the cron gives a record is not used, because
     * "customer_paid" also covers an unrelated order paid from the same e-mail address.
     *
     * @param Order $order
     * @return bool
     */
    private function isOrderPaid($order): bool
    {
        return $order->getId() && $this->followUpOrderFinder->getPaidRecoveryOrder($order) !== null;
    }

    /**
     * Load the record of a reminder link
     *
     * @param mixed $token
     * @return SecondChance
     * @throws NoSuchEntityException
     */
    private function getRecordByToken($token)
    {
        $collection = $this->secondChanceCollectionFactory->create();
        $collection->addFieldToFilter('token', $token);

        /** @var SecondChance $secondChance */
        $secondChance = $collection->getFirstItem();
        if (!$secondChance->getId()) {
            throw new NoSuchEntityException(__('Invalid token.'));
        }

        return $secondChance;
    }

    /**
     * Check that the reminder link can still be used and return its current status
     *
     * Refusals are StateExceptions, whose message the controller shows to the customer.
     *
     * @param SecondChance $secondChance Record loaded from the collection
     * @return string
     * @throws StateException
     */
    private function assertLinkRedeemable($secondChance): string
    {
        $status = (string) $secondChance->getStatus();
        if ($status === self::STATUS_REDEEMED) {
            throw new StateException(__('This link has already been used.'));
        }

        if ($this->isLinkExpired($secondChance)) {
            throw new StateException(__('This link has expired.'));
        }

        return $status;
    }

    /**
     * Restore the cart, and make the link usable again when no cart could be restored
     *
     * @param SecondChance $secondChance   Record loaded from the collection
     * @param Order        $order
     * @param string       $baseOrderId
     * @param string       $previousStatus Status the record had before the link was redeemed
     * @return void
     * @throws StateException When no cart could be restored
     */
    private function restoreQuoteOrReleaseLink($secondChance, $order, string $baseOrderId, string $previousStatus): void
    {
        try {
            $restored = $order->getId() && $this->restoreQuote($secondChance, $order, $baseOrderId);
        } catch (\Throwable $e) {
            $this->logging->addError(
                'SecondChance: could not restore the cart for order ' . $baseOrderId . ': ' . $e->getMessage()
            );
            $restored = false;
        }

        if (!$restored) {
            $this->resource->claimStatus((int) $secondChance->getId(), self::STATUS_REDEEMED, $previousStatus);
            $secondChance->setStatus($previousStatus);
            throw new StateException(__('Unable to restore your cart. Please try again or contact support.'));
        }
    }

    /**
     * Recreate the cart from the base order and put it in the checkout session
     *
     * @param SecondChance $secondChance Record loaded from the collection
     * @param Order $order
     * @param string $baseOrderId
     * @return bool Whether the customer has a cart to continue with
     * @throws Exception When no cart was restored
     */
    private function restoreQuote($secondChance, $order, $baseOrderId): bool
    {
        $newOrderId = $this->getFollowUpOrderId($secondChance, $baseOrderId);
        if (!$newOrderId) {
            return false;
        }

        // Recreate the quote from the base order; this also puts it in the checkout session
        $quote = $this->quoteRecreate->duplicate($order);

        // A cart without products (all of them unavailable now) is not a restored cart; the
        // customer was told which products are missing and can use the link again later
        if (!$quote || !$quote->getId() || !$quote->getAllVisibleItems()) {
            return false;
        }

        // From here on the customer has the restored cart, so the link counts as used even if
        // one of the remaining steps fails
        try {
            // Apply the reserved order ID with suffix to the new quote, together with what was already
            // paid under it from an earlier restored cart
            $quote->setReservedOrderId($newOrderId);
            $this->groupTransaction->moveToCart(
                (string)$newOrderId,
                $this->getEarlierRestoredCartIds($quote, (string)$newOrderId),
                (int)$quote->getId()
            );

            $this->checkoutSession->clearQuote();
            $this->checkoutSession->clearStorage();
            $this->checkoutSession->replaceQuote($quote);
            $this->checkoutSession->setQuoteId($quote->getId());

            // Save quote after session is set to ensure proper context
            $this->cartRepository->save($quote);

            $this->deactivateEarlierRestoredQuotes($quote, $baseOrderId);
        } catch (\Throwable $e) {
            $this->logging->addError(
                'SecondChance: cart for order ' . $baseOrderId . ' restored, but finishing it failed: ' . $e->getMessage()
            );
        }

        return true;
    }

    /**
     * Whether the reminder link is older than the configured lifetime
     *
     * The lifetime runs from the most recent reminder, so the second e-mail gets a fresh window.
     *
     * @param SecondChance $secondChance Record loaded from the collection
     * @return bool
     */
    private function isLinkExpired($secondChance): bool
    {
        $lifetimeDays = $this->configProvider->getLinkLifetimeDays(
            StoreId::normalize($secondChance->getStoreId())
        );
        if ($lifetimeDays <= 0) {
            return false;
        }

        $issuedAt = null;
        foreach ([
            $secondChance->getSecondEmailSent(),
            $secondChance->getFirstEmailSent(),
            $secondChance->getCreatedAt(),
        ] as $value) {
            $issuedAt = $this->toGmtTimestamp($value);
            if ($issuedAt !== null) {
                break;
            }
        }

        if ($issuedAt === null) {
            return true;
        }

        return $this->dateTime->gmtTimestamp() > $issuedAt + $lifetimeDays * 86400;
    }

    /**
     * Get the increment ID for the order placed from the recreated cart
     *
     * The reminder e-mail stores the order ID to use. An order may already hold it,
     * for example a Second Chance payment still pending, so then take the next free one.
     *
     * @param \Buckaroo\Magento2\Model\SecondChance $secondChance
     * @param string $baseOrderId
     * @return string|null
     * @throws Exception
     */
    private function getFollowUpOrderId($secondChance, string $baseOrderId): ?string
    {
        $storeId = StoreId::normalize($secondChance->getStoreId());
        $orderId = $secondChance->getLastOrderId();
        if ($orderId && !$this->isIncrementIdUsed($orderId, $storeId)) {
            return $orderId;
        }

        return $this->getAvailableIncrementId($baseOrderId, $storeId);
    }

    /**
     * Whether an order already uses this increment ID
     *
     * @param string   $incrementId
     * @param int|null $storeId
     * @return bool
     */
    private function isIncrementIdUsed(string $incrementId, ?int $storeId = null): bool
    {
        return (bool) $this->loadOrder($incrementId, $storeId)->getId();
    }

    /**
     * The carts that were restored for the same shopper, in the same store, with the same follow-up order number
     *
     * @param Quote  $quote
     * @param string $newOrderId
     *
     * @return int[]
     */
    private function getEarlierRestoredCartIds(Quote $quote, string $newOrderId): array
    {
        $email = (string)$quote->getCustomerEmail();
        if ($email === '') {
            return [];
        }

        $collection = $this->quoteCollectionFactory->create();
        $collection->addFieldToFilter('reserved_order_id', ['eq' => $newOrderId])
            ->addFieldToFilter('store_id', ['eq' => (int)$quote->getStoreId()])
            ->addFieldToFilter('customer_email', ['eq' => $email])
            ->addFieldToFilter('entity_id', ['neq' => (int)$quote->getId()]);

        return array_map('intval', $collection->getColumnValues('entity_id'));
    }

    /**
     * Deactivate carts restored from the same order by earlier clicks on the link
     *
     * Each click recreates the cart with the same reserved order ID. A logged-in customer keeps
     * the earlier copies in their account, so after paying with the latest one Magento would load
     * an earlier copy as the customer's cart, with its products and an increment ID already used.
     *
     * @param Quote  $quote
     * @param string $baseOrderId
     * @return void
     */
    private function deactivateEarlierRestoredQuotes(Quote $quote, string $baseOrderId): void
    {
        if (!$quote->getCustomerId()) {
            return;
        }

        $collection = $this->quoteCollectionFactory->create();
        $collection->addFieldToFilter('customer_id', ['eq' => (int) $quote->getCustomerId()])
            ->addFieldToFilter('is_active', ['eq' => 1])
            ->addFieldToFilter('entity_id', ['neq' => (int) $quote->getId()])
            ->addFieldToFilter('reserved_order_id', ['like' => $baseOrderId . '-%']);

        foreach ($collection as $earlierQuote) {
            $earlierQuote->setIsActive(false);
            $this->cartRepository->save($earlierQuote);
            $this->logging->addDebug(__METHOD__ . '|deactivated|' . $earlierQuote->getId());
        }
    }

    /**
     * Get SecondChance collection for cron processing
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     *
     * @param mixed $step
     * @param mixed $store
     */
    public function getSecondChanceCollection($step, $store)
    {
        if (!$this->configProvider->isEmailStepEnabled($step, $store)) {
            return;
        }

        $collection = $this->secondChanceCollectionFactory->create()
            ->addStoreFilter((int) $store->getId())
            ->addStepDueFilter((int) $step, $this->configProvider->getSecondChanceDelay($step, $store));

        $limit = $this->configProvider->getSecondChanceEmailLimit($store);
        if ($limit > 0) {
            $collection->setPageSize($limit);
        }

        foreach ($collection as $item) {
            $loadedStatus = (string) $item->getStatus();
            try {
                // Load the base order (without suffixes) for processing
                $baseOrderId = $this->getBaseOrderId($item->getOrderId());
                $order = $this->loadOrder($baseOrderId, (int) $store->getId());
                if (!$order->getId()) {
                    $this->logging->addError('Base order not found: ' . $baseOrderId . ' (from: ' . $item->getOrderId() . ')');
                    $this->setFinalStatus($item, 'order_not_found');
                    continue;
                }

                // Check if order is still in an unpaid state (new, pending_payment, or canceled)
                if (!in_array($order->getState(), ['new', 'pending_payment', 'canceled'])) {
                    $this->setFinalStatus($item, 'order_paid');
                    continue;
                }

                // Check products in stock (only if enabled)
                $stockCheckEnabled = $this->configProvider->shouldSkipOutOfStock($store);
                if ($stockCheckEnabled && !$this->checkOrderProductsIsInStock($order)) {
                    $this->setFinalStatus($item, 'out_of_stock');
                    continue;
                }

                // Check for multiple emails (check based on base order)
                $multipleEnabled = $this->configProvider->isSecondChanceMultipleEnabled($store);
                if (!$this->checkForMultipleEmail($order, $multipleEnabled)) {
                    $this->setFinalStatus($item, 'multiple_not_allowed');
                    continue;
                }

                // Streak check: for step 1 only, skip this record if a newer attempt
                // from the same customer exists within the configured streak window.
                // The newest record in the streak will be the one that gets the email.
                if ($step == 1 && $this->isStreakSuppressed($item, $store)) {
                    continue;
                }

                if ($this->hasFollowUpOrder($item, $order, $store)) {
                    continue;
                }

                // Validate order email is not a placeholder before sending
                $orderEmail = $order->getCustomerEmail();
                if ($this->isPlaceholderEmail($orderEmail)) {
                    if ($this->isPastPlaceholderEmailGrace($item)) {
                        $this->setFinalStatus($item, 'placeholder_email');
                        continue;
                    }

                    $this->logging->addDebug('SecondChance email skipped - order still has placeholder email', [
                        'order_id' => $order->getIncrementId(),
                        'email' => $orderEmail,
                        'step' => $step,
                        'note' => 'OrderUpdate may not have run yet. Will retry next cron.'
                    ]);
                    // Don't mark as failed - retry on next cron run
                    continue;
                }

                // The batch was loaded earlier; a link used since then must not get another reminder,
                // which would carry the same, now used, link
                if (!$this->isStillDue($item, $loadedStatus)) {
                    continue;
                }

                // Calculate and store the expected order ID before sending email
                $baseOrderId = $this->getBaseOrderId($item->getOrderId());
                $suffix = ($step == 1) ? '-1' : '-2';
                $expectedOrderId = $baseOrderId . $suffix;

                // Store it so when customer clicks, we use the same ID
                $item->setLastOrderId($expectedOrderId);

                // Send email
                $this->sendMail($order, $item, $step);

                // Update step tracking and status
                if ($step == 1) {
                    $item->setFirstEmailSent($this->dateTime->gmtDate());
                    $item->setStep(1);
                    $item->setStatus('step1_sent');
                } elseif ($step == 2) {
                    $item->setSecondEmailSent($this->dateTime->gmtDate());
                    $item->setStep(2);
                    // Mark as completed after second email
                    $item->setStatus('completed');
                }

                // A link redeemed while the e-mail was being sent keeps its redeemed status
                $this->resource->saveIfStatusUnchanged($item, $loadedStatus);

                // Log successful processing for key steps only
                $this->logging->addDebug('SecondChance email sent successfully for step ' . $step . ', Order: ' . $order->getIncrementId());

            } catch (Exception $e) {
                $this->logging->addError('SecondChance processing error for step ' . $step . ', Order: ' . $item->getOrderId() . ' - Error: ' . $e->getMessage());
                $this->logging->addError('File: ' . $e->getFile() . ':' . $e->getLine());
                $this->logging->addError('Stack trace: ' . $e->getTraceAsString());
                $this->setFinalStatus($item, 'error', $loadedStatus);
            }
        }
    }

    /**
     * Whether the record still has the status it was loaded with, so its reminder may be sent
     *
     * @param SecondChance $item
     * @param string       $loadedStatus
     * @return bool
     */
    private function isStillDue($item, string $loadedStatus): bool
    {
        $currentStatus = $this->resource->getCurrentStatus((int) $item->getId());
        if ($currentStatus === $loadedStatus) {
            return true;
        }

        $this->logging->addDebug(
            'SecondChance reminder skipped, record ' . (int) $item->getId() . ' changed from '
            . $loadedStatus . ' to ' . ($currentStatus ?? 'deleted') . ' since the batch was loaded'
        );

        return false;
    }

    /**
     * Send reminder email
     *
     * @param mixed $order
     * @param mixed $secondChance
     * @param mixed $step
     * @throws NoSuchEntityException
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    public function sendMail($order, $secondChance, $step)
    {
        $baseOrderId = $this->getBaseOrderId($secondChance->getOrderId());
        $baseOrder = $this->loadOrder($baseOrderId, StoreId::normalize($secondChance->getStoreId()));

        if ($baseOrder->getId()) {
            $order = $baseOrder;
        }

        $store = $order->getStore();

        // Generate checkout URL with token (ensure correct store context for translations)
        $store = $this->storeManager->getStore(StoreId::normalize($order->getStoreId())); // Force frontend store object
        $checkoutUrl = $store->getUrl('buckaroo/checkout/secondchance', [
            'token' => $secondChance->getToken(),
        ]);
        // Email templates append "&utm_*". A path-style URL has no "?", so those
        // parameters would be part of the path (.../token/{token}/&utm_source=...).
        if (!str_contains($checkoutUrl, '?')) {
            $checkoutUrl .= '?';
        }

        // Get the expected order ID (should be pre-calculated and stored in last_order_id)
        $expectedOrderId = $secondChance->getLastOrderId();
        if (!$expectedOrderId) {
            $expectedOrderId = $this->getAvailableIncrementId(
                $secondChance->getOrderId(),
                StoreId::normalize($secondChance->getStoreId())
            );
        }

        $this->logging->addDebug('Second Chance email URL generated', [
            'order_id' => $order->getIncrementId(),
            'expected_order_id' => $expectedOrderId,
            'step' => $step,
            'store_id' => $store->getId(),
            'store_code' => $store->getCode(),
            'locale' => $store->getConfig('general/locale/code'),
            'url' => $checkoutUrl
        ]);

        // Get template ID
        $templateId = $this->configProvider->getSecondChanceEmailTemplate($step, $store);
        if (empty($templateId)) {
            throw new Exception('Email template ID is empty for step ' . $step);
        }

        // Get sender
        $senderName = $this->configProvider->getSecondChanceSenderName($store);
        $senderEmail = $this->configProvider->getSecondChanceSenderEmail($store);
        if (empty($senderEmail)) {
            throw new Exception('Sender email is empty');
        }

        $sender = [
            'name' => $senderName,
            'email' => $senderEmail,
        ];

        // Prepare template variables (matching original SecondChance module)
        try {
            $paymentHtml = $this->getPaymentHtml($order);
            $billingAddress = $this->getFormattedBillingAddress($order);
            $shippingAddress = $this->getFormattedShippingAddress($order);

            $templateVars = [
                'order' => $order,
                'order_id' => $order->getId(),
                'base_order_id' => $baseOrderId,  // Original order number (without suffixes)
                'expected_order_id' => $expectedOrderId ?: $order->getIncrementId(),
                'billing' => $order->getBillingAddress(),
                'payment_html' => $paymentHtml,
                'formattedBillingAddress' => $billingAddress,
                'formattedShippingAddress' => $shippingAddress,
                'billing_address' => $billingAddress, // Keep for backward compatibility
                'shipping_address' => $shippingAddress, // Keep for backward compatibility
                'checkout_url' => $checkoutUrl,
                'store' => $store,
                'created_at_formatted' => $order->getCreatedAtFormatted(2),
                'secondChanceToken' => $secondChance->getToken(),
                'customer_name' => $order->getCustomerName(),
                'customer_email' => $order->getCustomerEmail(),
                'formatted_grand_total' => $order->formatPrice($order->getGrandTotal()),
                'order_data' => [
                    'customer_name' => $order->getCustomerName(),
                    'is_not_virtual' => $order->getIsNotVirtual(),
                    'email_customer_note' => $order->getEmailCustomerNote(),
                    'frontend_status_label' => $order->getFrontendStatusLabel()
                ],
                'step' => $step  // Which reminder email (1 or 2)
            ];
        } catch (Exception $e) {
            $this->logging->addError('Error preparing template variables: ' . $e->getMessage());
            throw $e;
        }

        try {
            $this->inlineTranslation->suspend();

            $transport = $this->transportBuilder
                ->setTemplateIdentifier($templateId)
                ->setTemplateOptions([
                    'area' => Area::AREA_FRONTEND,
                    'store' => $store->getId(),
                ])
                ->setTemplateVars($templateVars)
                ->setFrom($sender)
                ->addTo($order->getCustomerEmail(), $order->getCustomerName())
                ->getTransport();

            $transport->sendMessage();
            $this->inlineTranslation->resume();

        } catch (Exception $e) {
            $this->inlineTranslation->resume();
            $this->logging->addError('Failed to send SecondChance email: ' . $e->getMessage());
            $this->logging->addError('Email error - File: ' . $e->getFile() . ':' . $e->getLine());
            throw $e;
        }
    }

    /**
     * Get formatted shipping address
     *
     * @param mixed $order
     */
    protected function getFormattedShippingAddress($order)
    {
        $shippingAddress = $order->getShippingAddress();
        if ($shippingAddress) {
            return $this->addressRenderer->format($shippingAddress, 'html');
        }
        return '';
    }

    /**
     * Get formatted billing address
     *
     * @param mixed $order
     */
    protected function getFormattedBillingAddress($order)
    {
        $billingAddress = $order->getBillingAddress();
        if ($billingAddress) {
            return $this->addressRenderer->format($billingAddress, 'html');
        }
        return '';
    }

    /**
     * Get payment method HTML
     *
     * @param OrderInterface $order
     */
    private function getPaymentHtml(OrderInterface $order)
    {
        $payment = $order->getPayment();
        if (!$payment instanceof InfoInterface) {
            return '';
        }

        return $this->paymentHelper->getInfoBlockHtml($payment, StoreId::normalize($order->getStoreId()));
    }

    /**
     * Check if order products are in stock
     *
     * @param mixed $order
     */
    private function checkOrderProductsIsInStock($order)
    {
        foreach ($order->getAllItems() as $item) {
            if ($item->getProductType() == Type::TYPE_SIMPLE) {
                $stockItem = $this->stockRegistry->getStockItem(
                    $item->getProductId(),
                    $order->getStore()->getWebsiteId()
                );

                if (!$stockItem->getIsInStock() || $stockItem->getQty() < $item->getQtyOrdered()) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Set final status for SecondChance record
     *
     * The status only changes if the record still has the status it was loaded with, so a
     * reminder link redeemed in the meantime stays redeemed.
     *
     * @param mixed       $item
     * @param mixed       $status
     * @param string|null $loadedStatus Status the record was loaded with, when it was changed since
     */
    private function setFinalStatus($item, $status, ?string $loadedStatus = null)
    {
        $loadedStatus = $loadedStatus ?? (string) $item->getStatus();
        $item->setStatus($status);
        try {
            $this->resource->saveIfStatusUnchanged($item, $loadedStatus);
        } catch (Exception $e) {
            $this->logging->addError('Error updating SecondChance status: ' . $e->getMessage());
        }
    }

    /**
     * Check for multiple email sending
     *
     * @param mixed $order
     * @param mixed $flag
     */
    public function checkForMultipleEmail($order, $flag)
    {
        if (!$flag) {
            return true; // Multiple emails allowed
        }

        // Check based on base order ID to prevent multiple second chances
        // across all attempts (including retries from failed second chances)
        $baseOrderId = $this->getBaseOrderId($order->getIncrementId());
        $collection = $this->secondChanceCollectionFactory->create();
        $collection->addFieldToFilter('order_id', $baseOrderId);
        $collection->addFieldToFilter('store_id', (int) $order->getStoreId());
        $collection->addFieldToFilter('status', ['in' => ['completed', 'clicked']]);

        return $collection->getSize() == 0;
    }

    /**
     * Check whether a newer order from the customer makes the reminder unnecessary, for good or for now
     *
     * A paid follow-up order closes the record. A replacement checkout that is still waiting for its payment
     * result (linked via buckaroo_cancel_order_id) only postpones the reminder to a later run: on browser back
     * the previous order is cancelled - and its record written - while the customer is still paying the new one,
     * and with "send after 0 hours" the cron would otherwise send the reminder during that payment.
     *
     * @param \Buckaroo\Magento2\Model\SecondChance $item
     * @param Order                                 $order the abandoned (base) order
     * @param mixed                                 $store
     *
     * @return bool  true = reminder should be skipped
     * @throws LocalizedException
     */
    private function hasFollowUpOrder($item, $order, $store): bool
    {
        if (!$this->configProvider->isPaidOrderCheckEnabled($store)) {
            return false;
        }

        $customerEmail = (string) $item->getCustomerEmail();
        if ($this->isPlaceholderEmail($customerEmail)) {
            return false;
        }

        $paidOrder = $this->followUpOrderFinder->getPaidOrder($customerEmail, $order);
        if ($paidOrder !== null) {
            $this->logging->addDebug(
                'SecondChance suppressed — customer already paid (email: ' . $customerEmail .
                ', order: ' . $item->getOrderId() . ', paid order: ' . $paidOrder->getIncrementId() . ')'
            );
            $this->setFinalStatus($item, 'customer_paid');
            return true;
        }

        $unpaidOrder = $this->followUpOrderFinder->getOrderAwaitingPayment(
            $customerEmail,
            $order,
            self::FOLLOW_UP_PAYMENT_GRACE_HOURS * 3600
        );
        if ($unpaidOrder !== null) {
            $this->logging->addDebug(
                'SecondChance postponed — customer is still paying a newer order (email: ' . $customerEmail .
                ', order: ' . $item->getOrderId() . ', newer order: ' . $unpaidOrder->getIncrementId() . ')'
            );
            return true;
        }

        return false;
    }

    /**
     * Determine whether a pending step-1 record is part of a streak and should be suppressed in favor of a newer attempt by the same customer.
     *
     * @param \Buckaroo\Magento2\Model\SecondChance $item
     * @param mixed                                 $store
     *
     * @return bool  true = this record should be skipped (suppressed)
     */
    private function isStreakSuppressed($item, $store): bool
    {
        if (!$this->configProvider->isStreakEnabled($store)) {
            return false;
        }

        $customerEmail = $item->getCustomerEmail();
        if (empty($customerEmail) || $this->isPlaceholderEmail($customerEmail)) {
            return false;
        }

        $streakSeconds = $this->configProvider->getStreakMinutes($store) * 60;
        $createdAt     = $this->toGmtTimestamp($item->getCreatedAt());

        if ($createdAt === null) {
            return false;
        }

        // Find any other pending record from the same e-mail that is *newer* than
        // the current record and was created within the streak window.
        $collection = $this->secondChanceCollectionFactory->create();
        $collection->addFieldToFilter('customer_email', $customerEmail);
        // Only this store's attempts
        $collection->addFieldToFilter('store_id', (int) $store->getId());
        $collection->addFieldToFilter('status', 'pending');
        $collection->addFieldToFilter('entity_id', ['neq' => $item->getId()]);
        // Only look at records created after this one
        $collection->addFieldToFilter(
            'created_at',
            ['gt' => $item->getCreatedAt()]
        );
        // Only within the streak window
        $streakCutoff = gmdate('Y-m-d H:i:s', $createdAt + $streakSeconds);
        $collection->addFieldToFilter('created_at', ['lteq' => $streakCutoff]);
        $collection->setPageSize(1);

        if ($collection->getSize() > 0) {
            $this->logging->addDebug(
                'SecondChance streak suppressed for email ' . $customerEmail .
                ' (order ' . $item->getOrderId() . '): a newer attempt exists within the streak window.'
            );
            $this->setFinalStatus($item, 'streak_suppressed');
            return true;
        }

        return false;
    }

    /**
     * Check if email is a placeholder/dummy email that should not receive Second Chance emails
     *
     * @param string|null $email
     *
     * @return bool
     */
    private function isPlaceholderEmail($email): bool
    {
        if (empty($email)) {
            return true;
        }

        $lowerEmail = strtolower(trim($email));

        // Domains reserved for documentation and testing (RFC 2606). Express checkout methods
        // place orders against one of these until the real address is known, and nothing sent
        // to them can ever be delivered.
        foreach (['@example.com', '@example.net', '@example.org'] as $reservedDomain) {
            if (str_ends_with($lowerEmail, $reservedDomain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a record waited long enough for its order to receive a real email address.
     *
     * @param mixed $item
     * @return bool
     */
    private function isPastPlaceholderEmailGrace($item): bool
    {
        $createdAt = $this->toGmtTimestamp($item->getCreatedAt());
        if ($createdAt === null) {
            return false;
        }

        $grace = self::PLACEHOLDER_EMAIL_GRACE_HOURS * 3600;

        return $this->dateTime->gmtTimestamp() - $grace > $createdAt;
    }

    /**
     * Read a GMT date string from this table back into a UTC timestamp.
     *
     * `created_at` and the e-mail timestamps are written with `DateTime::gmtDate()`, so they must be
     * parsed as UTC. Plain `strtotime()` interprets them in PHP's *default* timezone instead, which
     * skews any comparison against `gmtTimestamp()` by that offset. The store's configured timezone
     * is irrelevant here — `app/bootstrap.php` pins the PHP default to UTC for every web, CLI and
     * cron entry point, so `strtotime()` happens to be correct at runtime. It is NOT correct
     * wherever that pin is absent or temporarily lifted: the unit suite pins
     * `America/Los_Angeles` (8h skew), `Timezone::scopeTimeStamp()` flips the default mid-call,
     * and standalone scripts may bootstrap differently. Parsing as UTC removes the dependency.
     *
     * @param  string|null $value
     * @return int|null    null when the value is empty or unparsable
     */
    private function toGmtTimestamp($value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception $e) {
            $this->logging->addDebug(
                'SecondChance: unparsable GMT date "' . $value . '": ' . $e->getMessage()
            );
            return null;
        }
    }
}
