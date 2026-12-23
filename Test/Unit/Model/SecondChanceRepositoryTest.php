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

namespace Buckaroo\Magento2\Test\Unit\Model;


use PHPUnit\Framework\Attributes\DataProvider;
use Buckaroo\Magento2\Model\SecondChanceRepository;
use Buckaroo\Magento2\Model\SecondChanceFactory;
use Buckaroo\Magento2\Model\SecondChance\FollowUpOrderFinder;
use Buckaroo\Magento2\Model\ResourceModel\SecondChance as ResourceSecondChance;
use Buckaroo\Magento2\Model\ResourceModel\SecondChance\CollectionFactory as SecondChanceCollectionFactory;
use Buckaroo\Magento2\Api\Data\SecondChanceInterfaceFactory;
use Buckaroo\Magento2\Api\Data\SecondChanceSearchResultsInterfaceFactory;
use Buckaroo\Magento2\Model\ConfigProvider\SecondChance as ConfigProvider;
use Buckaroo\Magento2\Service\Sales\Quote\Recreate as QuoteRecreateService;
use Buckaroo\Magento2\Logging\Log;
use Magento\Sales\Model\OrderFactory;
use Magento\Quote\Model\QuoteFactory;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\SalesSequence\Model\Manager as OrderIncrementIdChecker;
use Magento\Framework\Math\Random;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Sales\Model\Order\Address\Renderer;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Item;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\Framework\Mail\TransportInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class SecondChanceRepositoryTest extends \Buckaroo\Magento2\Test\BaseTest
{
    protected $instanceClass = SecondChanceRepository::class;

    /** @var ConfigProvider|\PHPUnit\Framework\MockObject\MockObject */
    private $configProvider;

    /** @var Log|\PHPUnit\Framework\MockObject\MockObject */
    private $logging;

    /** @var OrderFactory|\PHPUnit\Framework\MockObject\MockObject */
    private $orderFactory;

    /** @var QuoteFactory|\PHPUnit\Framework\MockObject\MockObject */
    private $quoteFactory;

    /** @var Random|\PHPUnit\Framework\MockObject\MockObject */
    private $mathRandom;

    /** @var DateTime|\PHPUnit\Framework\MockObject\MockObject */
    private $dateTime;

    /** @var StockRegistryInterface|\PHPUnit\Framework\MockObject\MockObject */
    private $stockRegistry;

    /** @var TransportBuilder|\PHPUnit\Framework\MockObject\MockObject */
    private $transportBuilder;

    /** @var QuoteRecreateService|\PHPUnit\Framework\MockObject\MockObject */
    private $quoteRecreate;

    /** @var CheckoutSession|\PHPUnit\Framework\MockObject\MockObject */
    private $checkoutSession;

    /** @var OrderIncrementIdChecker|\PHPUnit\Framework\MockObject\MockObject */
    private $orderIncrementIdChecker;

    public function setUp(): void
    {
        parent::setUp();

        $this->configProvider = $this->getFakeMock(ConfigProvider::class, true);
        $this->logging = $this->getFakeMock(Log::class, true);
        $this->orderFactory = $this->getFakeMock(OrderFactory::class, true);
        $this->quoteFactory = $this->getFakeMock(QuoteFactory::class, true);
        $this->mathRandom = $this->getFakeMock(Random::class, true);
        $this->dateTime = $this->getFakeMock(DateTime::class, true);
        $this->stockRegistry = $this->createMock(StockRegistryInterface::class);
        $this->transportBuilder = $this->getFakeMock(TransportBuilder::class, true);
        $this->quoteRecreate = $this->getFakeMock(QuoteRecreateService::class, true);
        $this->checkoutSession = $this->getFakeMock(CheckoutSession::class, true);
        $this->orderIncrementIdChecker = $this->getFakeMock(OrderIncrementIdChecker::class, true);
    }

    /**
     * @return array
     */
    public static function createSecondChanceProvider()
    {
        return [
            'second chance enabled'  => [true, 1],
            'second chance disabled' => [false, 0],
        ];
    }

    /**
     * @param bool $secondChanceEnabled
     * @param int  $expectedCalls
     */
    #[DataProvider('createSecondChanceProvider')]
    public function testCreateSecondChance($secondChanceEnabled, $expectedCalls)
    {
        $store = $this->getFakeMock(Store::class, true);
        $order = $this->getFakeMock(Order::class, true);

        $order->method('getStore')->willReturn($store);

        $this->configProvider->method('isSecondChanceEnabled')
            ->with($store)
            ->willReturn($secondChanceEnabled);

        if ($expectedCalls > 0) {
            $this->mathRandom->method('getRandomString')
                ->with(32)
                ->willReturn('random_token_string');

            $this->dateTime->method('gmtDate')
                ->willReturn('2023-01-01 12:00:00');

            $order->method('getIncrementId')->willReturn('000000001');
            $order->method('getQuoteId')->willReturn(123);
            $order->method('getStoreId')->willReturn(1);
            $order->method('getCustomerEmail')->willReturn('test@example.com');

            // The new record gets the base order id, the order's store and email, a fresh token and step 0
            $secondChanceData = $this->createMock(\Buckaroo\Magento2\Api\Data\SecondChanceInterface::class);
            $secondChanceData->expects($this->once())->method('setOrderId')->with('000000001')
                ->willReturn($secondChanceData);
            $secondChanceData->expects($this->once())->method('setStoreId')->with(1)->willReturn($secondChanceData);
            $secondChanceData->expects($this->once())->method('setCustomerEmail')->with('test@example.com')
                ->willReturn($secondChanceData);
            $secondChanceData->expects($this->once())->method('setToken')->with('random_token_string')
                ->willReturn($secondChanceData);
            $secondChanceData->expects($this->once())->method('setStatus')->with('pending')
                ->willReturn($secondChanceData);
            $secondChanceData->expects($this->once())->method('setStep')->with(0)->willReturn($secondChanceData);
            $secondChanceData->expects($this->once())->method('setCreatedAt')->with('2023-01-01 12:00:00')
                ->willReturn($secondChanceData);

            $secondChanceDataFactory = $this->getFakeMock(SecondChanceInterfaceFactory::class, true);
            $secondChanceDataFactory->method('create')->willReturn($secondChanceData);

            $savedData = $this->createMock(\Buckaroo\Magento2\Api\Data\SecondChanceInterface::class);
            $secondChanceModel = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
            $secondChanceModel->method('setData')->willReturnSelf();
            $secondChanceModel->method('getDataModel')->willReturn($savedData);

            $secondChanceFactory = $this->getFakeMock(SecondChanceFactory::class, true);
            $secondChanceFactory->method('create')->willReturn($secondChanceModel);

            $resource = $this->getFakeMock(ResourceSecondChance::class, true);
            $resource->expects($this->once())->method('save')->with($secondChanceModel);

            // No record yet for this base order in the order's store
            $secondChanceCollectionFactory = $this->emptyRecordCollectionFactory();
        } else {
            // Disabled: nothing is created or saved
            $secondChanceDataFactory = $this->getFakeMock(SecondChanceInterfaceFactory::class, true);
            $secondChanceDataFactory->expects($this->never())->method('create');
            $secondChanceFactory = $this->getFakeMock(SecondChanceFactory::class, true);

            $resource = $this->getFakeMock(ResourceSecondChance::class, true);
            $resource->expects($this->never())->method('save');
            $secondChanceCollectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        }

        $instance = $this->getInstance([
            'configProvider' => $this->configProvider,
            'dataSecondChanceFactory' => $secondChanceDataFactory,
            'secondChanceFactory' => $secondChanceFactory,
            'secondChanceCollectionFactory' => $secondChanceCollectionFactory,
            'mathRandom' => $this->mathRandom,
            'dateTime' => $this->dateTime,
            'resource' => $resource,
        ]);

        $result = $this->invokeArgs('createSecondChance', [$order], $instance);

        if ($expectedCalls > 0) {
            // Increment ids are only unique per store: the record is looked up in the order's store
            $this->assertSame([['order_id', '000000001'], ['store_id', 1]], $this->recordFilters);
            $this->assertSame($savedData, $result);
        } else {
            $this->assertNull($result);
        }
    }

    /**
     * @var array Filters applied to the record collection by emptyRecordCollectionFactory()
     */
    private $recordFilters = [];

    /**
     * A record collection that finds nothing and remembers the filters it was given
     *
     * @return SecondChanceCollectionFactory
     */
    private function emptyRecordCollectionFactory()
    {
        $this->recordFilters = [];
        $emptyRecord = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $emptyRecord->method('getId')->willReturn(null);
        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collection->method('addFieldToFilter')->willReturnCallback(function ($field, $value) use ($collection) {
            $this->recordFilters[] = [$field, $value];
            return $collection;
        });
        $collection->method('getFirstItem')->willReturn($emptyRecord);
        $factory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }

    /**
     * @return array
     */
    public static function checkOrderProductsIsInStockProvider()
    {
        return [
            'all products in stock' => [
                [
                    ['product_id' => 1, 'qty_ordered' => 2, 'product_type' => 'simple'],
                    ['product_id' => 2, 'qty_ordered' => 1, 'product_type' => 'simple'],
                ],
                [
                    1 => ['is_in_stock' => true, 'qty' => 10],
                    2 => ['is_in_stock' => true, 'qty' => 5],
                ],
                true
            ],
            'one product out of stock' => [
                [
                    ['product_id' => 1, 'qty_ordered' => 2, 'product_type' => 'simple'],
                    ['product_id' => 2, 'qty_ordered' => 1, 'product_type' => 'simple'],
                ],
                [
                    1 => ['is_in_stock' => true, 'qty' => 10],
                    2 => ['is_in_stock' => false, 'qty' => 0],
                ],
                false
            ],
            'insufficient quantity' => [
                [
                    ['product_id' => 1, 'qty_ordered' => 15, 'product_type' => 'simple'],
                ],
                [
                    1 => ['is_in_stock' => true, 'qty' => 10],
                ],
                false
            ],
            'non-simple products ignored' => [
                [
                    ['product_id' => 1, 'qty_ordered' => 2, 'product_type' => 'configurable'],
                    ['product_id' => 2, 'qty_ordered' => 1, 'product_type' => 'simple'],
                ],
                [
                    2 => ['is_in_stock' => true, 'qty' => 5],
                ],
                true
            ],
        ];
    }

    /**
     * @param array $orderItems
     * @param array $stockData
     * @param bool  $expectedResult
     */
    #[DataProvider('checkOrderProductsIsInStockProvider')]
    public function testCheckOrderProductsIsInStock($orderItems, $stockData, $expectedResult)
    {
        $order = $this->getFakeMock(Order::class, true);
        $store = $this->getFakeMock(Store::class, true);

        $items = [];
        foreach ($orderItems as $itemData) {
            $item = $this->getFakeMock(Item::class, true);
            $item->expects($this->any())->method('getProductId')->willReturn($itemData['product_id']);
            $item->expects($this->any())->method('getQtyOrdered')->willReturn($itemData['qty_ordered']);
            $item->expects($this->any())->method('getProductType')->willReturn($itemData['product_type']);
            $items[] = $item;
        }

        $order->method('getAllItems')->willReturn($items);
        $order->expects($this->any())->method('getStore')->willReturn($store);
        $store->expects($this->any())->method('getWebsiteId')->willReturn(1);

        $stockItemCalls = [];
        foreach ($stockData as $productId => $stock) {
            $stockItem = $this->getFakeMock(StockItemInterface::class, true);
            $stockItem->expects($this->any())->method('getIsInStock')->willReturn($stock['is_in_stock']);
            $stockItem->expects($this->any())->method('getQty')->willReturn($stock['qty']);
            $stockItemCalls[] = [$productId, 1, $stockItem];
        }

        $this->stockRegistry->expects($this->exactly(count($stockItemCalls)))
            ->method('getStockItem')
            ->willReturnMap($stockItemCalls);

        $instance = $this->getInstance(['stockRegistry' => $this->stockRegistry]);
        $result = $this->invokeArgs('checkOrderProductsIsInStock', [$order], $instance);

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * @return array
     */
    public static function sendMailProvider()
    {
        return [
            'step 1 email' => [1, 'buckaroo_second_chance_first'],
            'step 2 email' => [2, 'buckaroo_second_chance_second'],
        ];
    }

    /**
     * @param int    $step
     * @param string $expectedTemplate
     *
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    #[DataProvider('sendMailProvider')]
    public function testSendMail($step, $expectedTemplate)
    {
        $order = $this->getFakeMock(Order::class, true);
        $store = $this->getFakeMock(Store::class, true);
        $payment = $this->getFakeMock(Payment::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $transport = $this->getFakeMock(TransportInterface::class, true);
        $inlineTranslation = $this->getFakeMock(StateInterface::class, true);
        $addressRenderer = $this->getFakeMock(Renderer::class, true);
        $paymentHelper = $this->getFakeMock(PaymentHelper::class, true);

        $order->expects($this->any())->method('getStore')->willReturn($store);
        $order->expects($this->any())->method('getIncrementId')->willReturn('000000001');
        $order->expects($this->any())->method('getCustomerEmail')->willReturn('test@example.com');
        $order->expects($this->any())->method('getCustomerName')->willReturn('John Doe');
        $order->expects($this->any())->method('getPayment')->willReturn($payment);

        $secondChance->method('getToken')->willReturn('test_token');
        $secondChance->method('getOrderId')->willReturn('000000001');
        $secondChance->method('getLastOrderId')->willReturn('000000001-1'); // Simulate stored last order ID

        $order->method('getQuoteId')->willReturn(123);

        // Mock quoteFactory for setAvailableIncrementId
        $quote = $this->getFakeMock(\Magento\Quote\Model\Quote::class, true);
        $quote->method('load')->willReturnSelf();
        $quote->method('getId')->willReturn(null); // No quote found
        $quoteFactory = $this->getFakeMock(\Magento\Quote\Model\QuoteFactory::class)->getMock();
        $quoteFactory->method('create')->willReturn($quote);

        $store->method('getUrl')
            ->with('buckaroo/checkout/secondchance', [
                'token' => 'test_token',
            ])
            ->willReturn('http://example.com/nl/buckaroo/checkout/secondchance/token/test_token/');
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn('nl');
        $store->method('getConfig')
            ->with('general/locale/code')
            ->willReturn('nl_NL');

        // Mock the payment helper to return HTML for the payment info - need to match actual call parameters
        $paymentHelper->expects($this->once())->method('getInfoBlockHtml')
            ->with($payment, 1)
            ->willReturn('<div>Payment Info HTML</div>');

        $this->configProvider->method('getSecondChanceEmailTemplate')
            ->with($step, $store)
            ->willReturn($expectedTemplate);

        $this->configProvider->method('getSecondChanceSenderName')
            ->with($store)
            ->willReturn('Store Owner');

        $this->configProvider->method('getSecondChanceSenderEmail')
            ->with($store)
            ->willReturn('store@example.com');

        $templateVars = null;
        $this->transportBuilder->expects($this->once())->method('setTemplateIdentifier')
            ->with($expectedTemplate)
            ->willReturnSelf();
        $this->transportBuilder->expects($this->once())->method('setTemplateOptions')
            ->with(['area' => 'frontend', 'store' => 1])
            ->willReturnSelf();
        $this->transportBuilder->expects($this->once())->method('setTemplateVars')
            ->willReturnCallback(function ($vars) use (&$templateVars) {
                $templateVars = $vars;
                return $this->transportBuilder;
            });
        $this->transportBuilder->expects($this->once())->method('setFrom')
            ->with(['name' => 'Store Owner', 'email' => 'store@example.com'])
            ->willReturnSelf();
        $this->transportBuilder->expects($this->once())->method('addTo')
            ->with('test@example.com', 'John Doe')
            ->willReturnSelf();
        $this->transportBuilder->expects($this->once())->method('getTransport')
            ->willReturn($transport);

        $transport->expects($this->once())->method('sendMessage');

        $inlineTranslation->expects($this->once())->method('suspend');
        $inlineTranslation->expects($this->once())->method('resume');

        // Allow any addDebug calls - we have multiple debug logs now
        $this->logging->method('addDebug')
            ->willReturn(true);

        // Mock orderFactory to return a loadable order
        $baseOrder = $this->getFakeMock(Order::class, true);
        $baseOrder->method('loadByIncrementId')->willReturnSelf();
        $baseOrder->method('getId')->willReturn(null); // No base order found, use original order
        $orderFactory = $this->getFakeMock(\Magento\Sales\Model\OrderFactory::class)->getMock();
        $orderFactory->method('create')->willReturn($baseOrder);

        // Mock storeManager to return the store
        $storeManager = $this->getFakeMock(\Magento\Store\Model\StoreManagerInterface::class)->getMock();
        $storeManager->method('getStore')->willReturn($store);

        $order->method('getStoreId')->willReturn(1);

        $instance = $this->getInstance([
            'configProvider' => $this->configProvider,
            'transportBuilder' => $this->transportBuilder,
            'inlineTranslation' => $inlineTranslation,
            'logging' => $this->logging,
            'addressRenderer' => $addressRenderer,
            'paymentHelper' => $paymentHelper,
            'orderFactory' => $orderFactory,
            'storeManager' => $storeManager,
            'quoteFactory' => $quoteFactory,
        ]);

        $this->invokeArgs('sendMail', [$order, $secondChance, $step], $instance);

        $this->assertIsArray($templateVars);
        $this->assertSame($order, $templateVars['order']);
        $this->assertSame($store, $templateVars['store']);
        $this->assertSame($step, $templateVars['step']);
        $this->assertSame('000000001', $templateVars['base_order_id']);
        $this->assertSame('000000001-1', $templateVars['expected_order_id']);
        // A path-style URL gets a "?" so the template's "&utm_*" parameters form a query string
        $this->assertSame(
            'http://example.com/nl/buckaroo/checkout/secondchance/token/test_token/?',
            $templateVars['checkout_url']
        );
        $this->assertSame('test_token', $templateVars['secondChanceToken']);
        $this->assertSame('<div>Payment Info HTML</div>', $templateVars['payment_html']);
        $this->assertSame('John Doe', $templateVars['customer_name']);
        $this->assertSame('test@example.com', $templateVars['customer_email']);
    }

    /**
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    public function testGetSecondChanceByToken()
    {
        $token = 'test_token';
        $orderId = '000000001';

        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $order = $this->getFakeMock(Order::class, true);
        $quote = $this->getFakeMock(\Magento\Quote\Model\Quote::class, true);
        $checkoutQuote = $this->getFakeMock(\Magento\Quote\Model\Quote::class, true);

        $collectionFactory->method('create')
            ->willReturn($collection);

        // Fix for PHPUnit 10: Use willReturnCallback instead of withConsecutive
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('token', $token)
            ->willReturn($collection);

        $collection->method('getFirstItem')
            ->willReturn($secondChance);

        $secondChance->method('getId')->willReturn(1);
        $secondChance->method('getOrderId')->willReturn($orderId);
        $secondChance->method('getStatus')->willReturn('step1_sent');
        $secondChance->expects($this->once())->method('setStatus')->with('clicked');
        $secondChance->method('getDataModel')->willReturn($secondChance);

        // Create a mock for checking if suffixed order exists (it shouldn't)
        $checkOrder = $this->getFakeMock(Order::class, true);
        $checkOrder->method('loadByIncrementId')
            ->with('000000001-1')
            ->willReturnSelf();
        $checkOrder->method('getId')->willReturn(null); // Doesn't exist, so we can use -1 suffix

        // Mock orderFactory to return different orders for different calls
        $this->orderFactory->method('create')
            ->willReturnOnConsecutiveCalls($order, $checkOrder);

        $order->method('loadByIncrementId')
            ->with($orderId)
            ->willReturnSelf();

        $order->method('getId')->willReturn(123);
        $order->method('getQuoteId')->willReturn(456);

        // Mock the quote factory to return a quote that can be loaded
        $this->quoteFactory->method('create')
            ->willReturn($quote);

        $quote->method('load')
            ->with(456)
            ->willReturnSelf();

        $quote->method('getId')->willReturn(456);
        // The original quote and the shopper's current cart must not take the new order's ID
        $quote->expects($this->never())->method('setReservedOrderId');
        $quote->method('save')->willReturnSelf();

        // Mock checkout session
        $this->checkoutSession->method('getQuote')
            ->willReturn($checkoutQuote);

        $checkoutQuote->method('getId')->willReturn(789);
        $checkoutQuote->expects($this->never())->method('setReservedOrderId');
        $checkoutQuote->method('save')->willReturnSelf();

        // Mock the quoteRecreate to return a new quote with an ID
        $newQuote = $this->getFakeMock(\Magento\Quote\Model\Quote::class, true);
        $newQuote->method('getId')->willReturn(999);
        $newQuote->method('getAllVisibleItems')->willReturn([$this->getFakeMock(\Magento\Quote\Model\Quote\Item::class, true)]);
        $newQuote->method('setReservedOrderId')
            ->with('000000001-1')
            ->willReturnSelf();
        $newQuote->method('save')->willReturnSelf();

        $this->quoteRecreate->method('duplicate')
            ->with($order)
            ->willReturn($newQuote);

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->once())->method('claimStatus')
            ->with(1, 'step1_sent', 'clicked')
            ->willReturn(true);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'quoteFactory' => $this->quoteFactory,
            'quoteRecreate' => $this->quoteRecreate,
            'checkoutSession' => $this->checkoutSession,
            'resource' => $resource,
            'logging' => $this->logging,
        ]);

        $result = $this->invokeArgs('getSecondChanceByToken', [$token], $instance);

        // Add proper assertion to verify the result
        $this->assertEquals($secondChance, $result, 'getSecondChanceByToken should return the expected SecondChance object');
    }

    public function testGetSecondChanceByTokenDeactivatesEarlierRestoredQuotes()
    {
        $token = 'test_token';
        $orderId = '000000001';

        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $order = $this->getFakeMock(Order::class, true);
        $checkOrder = $this->getFakeMock(Order::class, true);

        $collectionFactory->method('create')->willReturn($collection);
        $collection->method('addFieldToFilter')->willReturn($collection);
        $collection->method('getFirstItem')->willReturn($secondChance);

        $secondChance->method('getId')->willReturn(1);
        $secondChance->method('getOrderId')->willReturn($orderId);
        $secondChance->method('getDataModel')->willReturn($secondChance);

        $secondChance->method('getStatus')->willReturn('completed');
        $checkOrder->method('loadByIncrementId')->willReturnSelf();
        $checkOrder->method('getId')->willReturn(null);
        $this->orderFactory->method('create')->willReturnOnConsecutiveCalls($order, $checkOrder);

        $order->method('loadByIncrementId')->with($orderId)->willReturnSelf();
        $order->method('getId')->willReturn(123);

        $newQuote = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\QuoteStub::class, false)
            ->onlyMethods(['getId', 'getCustomerId', 'setReservedOrderId', 'getAllVisibleItems'])
            ->getMock();
        $newQuote->method('getId')->willReturn(999);
        $newQuote->method('getAllVisibleItems')->willReturn([$this->getFakeMock(\Magento\Quote\Model\Quote\Item::class, true)]);
        $newQuote->method('getCustomerId')->willReturn(42);
        $newQuote->expects($this->once())->method('setReservedOrderId')->with('000000001-1')->willReturnSelf();
        $this->quoteRecreate->method('duplicate')->with($order)->willReturn($newQuote);

        // A cart restored by an earlier click on the same link
        $earlierQuote = $this->getFakeMock(\Magento\Quote\Model\Quote::class, true);
        $earlierQuote->method('getId')->willReturn(998);
        $earlierQuote->expects($this->once())->method('setIsActive')->with(false)->willReturnSelf();

        $filters = [];
        $quoteCollection = $this->getFakeMock(\Magento\Quote\Model\ResourceModel\Quote\Collection::class, true);
        $quoteCollection->method('addFieldToFilter')->willReturnCallback(
            function ($field, $condition) use (&$filters, $quoteCollection) {
                $filters[$field] = $condition;
                return $quoteCollection;
            }
        );
        $quoteCollection->method('getIterator')->willReturn(new \ArrayIterator([$earlierQuote]));
        $quoteCollectionFactory = $this->getFakeMock(
            \Magento\Quote\Model\ResourceModel\Quote\CollectionFactory::class,
            true
        );
        $quoteCollectionFactory->method('create')->willReturn($quoteCollection);

        $cartRepository = $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class);
        $savedQuotes = [];
        $cartRepository->method('save')->willReturnCallback(
            function ($quote) use (&$savedQuotes) {
                $savedQuotes[] = $quote;
            }
        );

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'quoteRecreate' => $this->quoteRecreate,
            'checkoutSession' => $this->checkoutSession,
            'cartRepository' => $cartRepository,
            'quoteCollectionFactory' => $quoteCollectionFactory,
            'resource' => $this->getClaimingResource(),
            'logging' => $this->logging,
        ]);

        $this->invokeArgs('getSecondChanceByToken', [$token], $instance);

        $this->assertSame(
            [
                'customer_id' => ['eq' => 42],
                'is_active' => ['eq' => 1],
                'entity_id' => ['neq' => 999],
                'reserved_order_id' => ['like' => '000000001-%'],
            ],
            $filters
        );
        $this->assertSame([$newQuote, $earlierQuote], $savedQuotes);
    }

    public function testGetSecondChanceByTokenRefusesAPaidOrder()
    {
        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $order = $this->getFakeMock(Order::class, true);

        $collectionFactory->method('create')->willReturn($collection);
        $collection->method('addFieldToFilter')->willReturn($collection);
        $collection->method('getFirstItem')->willReturn($secondChance);
        $secondChance->method('getId')->willReturn(1);
        $secondChance->method('getOrderId')->willReturn('000000001');
        $secondChance->method('getStatus')->willReturn('step1_sent');
        $secondChance->expects($this->once())->method('setStatus')->with('order_paid');

        $this->orderFactory->method('create')->willReturn($order);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);

        $followUpOrderFinder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $followUpOrderFinder->method('getPaidRecoveryOrder')->with($order)
            ->willReturn($this->getFakeMock(Order::class, true));

        $this->quoteRecreate->expects($this->never())->method('duplicate');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'quoteRecreate' => $this->quoteRecreate,
            'followUpOrderFinder' => $followUpOrderFinder,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\StateException::class);
        $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
    }

    public function testGetSecondChanceByTokenSkipsAStoredOrderIdThatIsAlreadyUsed()
    {
        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);

        $collectionFactory->method('create')->willReturn($collection);
        $collection->method('addFieldToFilter')->willReturn($collection);
        $collection->method('getFirstItem')->willReturn($secondChance);
        $secondChance->method('getId')->willReturn(1);
        $secondChance->method('getOrderId')->willReturn('000000001');
        $secondChance->method('getDataModel')->willReturn($secondChance);
        $secondChance->method('getStatus')->willReturn('completed');
        // The reminder e-mail stored -1, but a pending Second Chance payment already uses it
        $secondChance->method('getLastOrderId')->willReturn('000000001-1');

        $existing = ['000000001' => 123, '000000001-1' => 124];
        $this->orderFactory->method('create')->willReturnCallback(function () use ($existing) {
            $order = $this->getFakeMock(Order::class, true);
            $loaded = null;
            $order->method('loadByIncrementId')->willReturnCallback(
                function ($incrementId) use ($order, &$loaded) {
                    $loaded = $incrementId;
                    return $order;
                }
            );
            $order->method('getId')->willReturnCallback(function () use (&$loaded, $existing) {
                return $existing[$loaded] ?? null;
            });
            return $order;
        });

        $newQuote = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\QuoteStub::class, false)
            ->onlyMethods(['getId', 'getCustomerId', 'setReservedOrderId', 'getAllVisibleItems'])
            ->getMock();
        $newQuote->method('getId')->willReturn(999);
        $newQuote->method('getAllVisibleItems')->willReturn([$this->getFakeMock(\Magento\Quote\Model\Quote\Item::class, true)]);
        $newQuote->expects($this->once())->method('setReservedOrderId')->with('000000001-2')->willReturnSelf();
        $this->quoteRecreate->method('duplicate')->willReturn($newQuote);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'quoteRecreate' => $this->quoteRecreate,
            'checkoutSession' => $this->checkoutSession,
            'resource' => $this->getClaimingResource(),
            'logging' => $this->logging,
        ]);

        $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
    }

    public function testGetSecondChanceByTokenInvalidToken()
    {
        $token = 'invalid_token';

        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);

        $collectionFactory->method('create')
            ->willReturn($collection);

        $collection->method('addFieldToFilter')
            ->willReturnSelf();

        $collection->method('getFirstItem')
            ->willReturn($secondChance);

        $secondChance->method('getId')->willReturn(null);

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->never())->method('save');
        $this->quoteRecreate->expects($this->never())->method('duplicate');
        $this->checkoutSession->expects($this->never())->method('replaceQuote');
        $this->checkoutSession->expects($this->never())->method('clearQuote');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'checkoutSession' => $this->checkoutSession,
        ]);

        $this->expectException(\Magento\Framework\Exception\NoSuchEntityException::class);
        $this->expectExceptionMessage('Invalid token.');

        $this->invokeArgs('getSecondChanceByToken', [$token], $instance);
    }

    /**
     * Resource model that lets the link be redeemed
     *
     * @return ResourceSecondChance&\PHPUnit\Framework\MockObject\MockObject
     */
    private function getClaimingResource()
    {
        $resource = $this->createMock(ResourceSecondChance::class);
        $resource->method('claimStatus')->willReturn(true);

        return $resource;
    }

    /**
     * Record found by the token, with the given status and e-mail timestamps
     *
     * @param string      $status
     * @param string|null $firstEmailSent
     * @param string|null $secondEmailSent
     * @return array [collection factory, second chance record]
     */
    private function getTokenRecord(string $status, ?string $firstEmailSent = null, ?string $secondEmailSent = null): array
    {
        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $secondChance = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);

        $collectionFactory->method('create')->willReturn($collection);
        $collection->method('addFieldToFilter')->willReturn($collection);
        $collection->method('getFirstItem')->willReturn($secondChance);
        $secondChance->method('getId')->willReturn(1);
        $secondChance->method('getOrderId')->willReturn('000000001');
        $secondChance->method('getStatus')->willReturn($status);
        $secondChance->method('getCreatedAt')->willReturn('2026-11-01 10:00:00');
        $secondChance->method('getFirstEmailSent')->willReturn($firstEmailSent);
        $secondChance->method('getSecondEmailSent')->willReturn($secondEmailSent);

        return [$collectionFactory, $secondChance];
    }

    /**
     * @param string $status
     */
    #[DataProvider('usedLinkStatusProvider')]
    public function testGetSecondChanceByTokenRefusesAUsedLink(string $status): void
    {
        [$collectionFactory] = $this->getTokenRecord($status, '2026-11-02 10:00:00');

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->never())->method('claimStatus');
        $this->quoteRecreate->expects($this->never())->method('duplicate');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\StateException::class);
        $this->expectExceptionMessage('This link has already been used.');
        $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
    }

    public static function usedLinkStatusProvider(): array
    {
        return [
            'clicked' => ['clicked'],
        ];
    }

    /**
     * Statuses the second-reminder cron can set on a record whose first link was never used
     *
     * @param string $status
     */
    #[DataProvider('unusedLinkStatusProvider')]
    public function testGetSecondChanceByTokenAcceptsALinkThatWasNeverUsed(string $status): void
    {
        [$collectionFactory, $secondChance] = $this->getTokenRecord($status, '2026-11-02 10:00:00');
        $secondChance->method('getDataModel')->willReturn($secondChance);

        $claims = [];
        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->method('claimStatus')->willReturnCallback(function ($id, $from, $to) use (&$claims) {
            $claims[] = [$id, $from, $to];
            return true;
        });

        // No order to restore, so the link is redeemed and then released again
        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(null);
        $this->orderFactory->method('create')->willReturn($order);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'logging' => $this->logging,
        ]);

        try {
            $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
            $this->fail('Without an order no cart can be restored');
        } catch (\Magento\Framework\Exception\StateException $e) {
            $this->assertSame('Unable to restore your cart. Please try again or contact support.', $e->getMessage());
        }
        // Redeemed from its own status, so the link was accepted
        $this->assertSame([[1, $status, 'clicked'], [1, 'clicked', $status]], $claims);
    }

    public static function unusedLinkStatusProvider(): array
    {
        return [
            'first reminder sent' => ['step1_sent'],
            'both reminders sent' => ['completed'],
            'second reminder failed' => ['error'],
            'out of stock at second reminder' => ['out_of_stock'],
            'multiple reminders not allowed' => ['multiple_not_allowed'],
            // Set for any paid order from the same e-mail address, not only for this order
            'another order of the customer paid' => ['customer_paid'],
            // Also set for an order on hold or in payment review; the order lookup decides
            'cron saw the order as no longer unpaid' => ['order_paid'],
        ];
    }

    /**
     * @param string|null $firstEmailSent
     * @param string|null $secondEmailSent
     * @param int         $lifetimeDays
     * @param bool        $expired
     */
    #[DataProvider('linkLifetimeProvider')]
    public function testGetSecondChanceByTokenEnforcesTheLinkLifetime(
        ?string $firstEmailSent,
        ?string $secondEmailSent,
        int $lifetimeDays,
        bool $expired
    ): void {
        [$collectionFactory, $secondChance] = $this->getTokenRecord('completed', $firstEmailSent, $secondEmailSent);
        $secondChance->method('getDataModel')->willReturn($secondChance);

        $this->configProvider->method('getLinkLifetimeDays')->willReturn($lifetimeDays);
        $dateTime = $this->getFakeMock(\Magento\Framework\Stdlib\DateTime\DateTime::class, true);
        $dateTime->method('gmtTimestamp')->willReturn(strtotime('2026-11-20 10:00:00 UTC'));

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(null);
        $this->orderFactory->method('create')->willReturn($order);

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        // Without an order no cart is restored, so a redeemed link is released again
        $resource->expects($expired ? $this->never() : $this->exactly(2))->method('claimStatus')->willReturn(true);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'configProvider' => $this->configProvider,
            'dateTime' => $dateTime,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\StateException::class);
        $this->expectExceptionMessage(
            $expired ? 'This link has expired.' : 'Unable to restore your cart. Please try again or contact support.'
        );
        $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
    }

    public static function linkLifetimeProvider(): array
    {
        return [
            'first reminder within lifetime' => ['2026-11-15 10:00:00', null, 7, false],
            'first reminder past lifetime' => ['2026-11-10 10:00:00', null, 7, true],
            'second reminder restarts the lifetime' => ['2026-11-01 10:00:00', '2026-11-16 10:00:00', 7, false],
            'only created_at, past lifetime' => [null, null, 7, true],
            'lifetime disabled' => ['2026-01-01 10:00:00', null, 0, false],
        ];
    }

    public function testGetSecondChanceByTokenRefusesALinkRedeemedConcurrently(): void
    {
        [$collectionFactory] = $this->getTokenRecord('step1_sent', '2026-11-02 10:00:00');

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory->method('create')->willReturn($order);

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->once())->method('claimStatus')
            ->with(1, 'step1_sent', 'clicked')
            ->willReturn(false);
        $this->quoteRecreate->expects($this->never())->method('duplicate');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\StateException::class);
        $this->expectExceptionMessage('This link has already been used.');
        $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
    }

    public function testGetSecondChanceByTokenReleasesTheLinkWhenTheCartCannotBeRebuilt(): void
    {
        [$collectionFactory] = $this->getTokenRecord('step1_sent', '2026-11-02 10:00:00');

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory = $this->getFakeMock(OrderFactory::class, true);
        $this->orderFactory->method('create')->willReturnOnConsecutiveCalls($order, $this->getUnusedOrder());

        $claims = [];
        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->method('claimStatus')->willReturnCallback(function ($id, $from, $to) use (&$claims) {
            $claims[] = [$id, $from, $to];
            return true;
        });
        $this->quoteRecreate->method('duplicate')->willThrowException(new \RuntimeException('Product was deleted'));
        $loggedErrors = [];
        $this->logging->method('addError')->willReturnCallback(function ($message) use (&$loggedErrors) {
            $loggedErrors[] = $message;
            return true;
        });

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'checkoutSession' => $this->checkoutSession,
            'logging' => $this->logging,
        ]);

        try {
            $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
            $this->fail('A failed rebuild should be reported to the customer');
        } catch (\Magento\Framework\Exception\StateException $e) {
            $this->assertSame('Unable to restore your cart. Please try again or contact support.', $e->getMessage());
        }

        $this->assertContains(
            'SecondChance: could not restore the cart for order 000000001: Product was deleted',
            $loggedErrors
        );
        $this->assertSame([[1, 'step1_sent', 'clicked'], [1, 'clicked', 'step1_sent']], $claims);
    }

    public function testGetSecondChanceByTokenReleasesTheLinkWhenNoCartWasRestored(): void
    {
        [$collectionFactory, $secondChance] = $this->getTokenRecord('completed', null, '2026-11-02 10:00:00');
        $secondChance->method('getDataModel')->willReturn($secondChance);

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory->method('create')->willReturn($order);

        $claims = [];
        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->method('claimStatus')->willReturnCallback(function ($id, $from, $to) use (&$claims) {
            $claims[] = [$id, $from, $to];
            return true;
        });
        $this->quoteRecreate->method('duplicate')->willReturn(null);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'logging' => $this->logging,
        ]);

        try {
            $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
            $this->fail('No restored cart should be reported to the customer');
        } catch (\Magento\Framework\Exception\StateException $e) {
            $this->assertSame('Unable to restore your cart. Please try again or contact support.', $e->getMessage());
        }

        $this->assertSame([[1, 'completed', 'clicked'], [1, 'clicked', 'completed']], $claims);
    }

    public function testGetSecondChanceByTokenReleasesTheLinkWhenNoProductCouldBeAdded(): void
    {
        [$collectionFactory] = $this->getTokenRecord('step1_sent', '2026-11-02 10:00:00');

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory = $this->getFakeMock(OrderFactory::class, true);
        $this->orderFactory->method('create')->willReturnOnConsecutiveCalls($order, $this->getUnusedOrder());

        // Every product is unavailable now, so the recreated cart is empty
        $emptyQuote = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\QuoteStub::class, false)
            ->onlyMethods(['getId', 'getAllVisibleItems', 'setReservedOrderId'])
            ->getMock();
        $emptyQuote->method('getId')->willReturn(999);
        $emptyQuote->method('getAllVisibleItems')->willReturn([]);
        $emptyQuote->expects($this->never())->method('setReservedOrderId');
        $this->quoteRecreate->method('duplicate')->willReturn($emptyQuote);

        $claims = [];
        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->method('claimStatus')->willReturnCallback(function ($id, $from, $to) use (&$claims) {
            $claims[] = [$id, $from, $to];
            return true;
        });

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'logging' => $this->logging,
        ]);

        try {
            $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance);
            $this->fail('An empty cart should not count as restored');
        } catch (\Magento\Framework\Exception\StateException $e) {
            $this->assertSame('Unable to restore your cart. Please try again or contact support.', $e->getMessage());
        }

        $this->assertSame([[1, 'step1_sent', 'clicked'], [1, 'clicked', 'step1_sent']], $claims);
    }

    public function testGetSecondChanceByTokenKeepsTheLinkUsedWhenFinishingARestoredCartFails(): void
    {
        [$collectionFactory, $secondChance] = $this->getTokenRecord('step1_sent', '2026-11-02 10:00:00');
        $secondChance->method('getDataModel')->willReturn($secondChance);

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory = $this->getFakeMock(OrderFactory::class, true);
        $this->orderFactory->method('create')->willReturnOnConsecutiveCalls($order, $this->getUnusedOrder());

        $quote = $this->getFakeMock(\Buckaroo\Magento2\Test\Unit\Stubs\QuoteStub::class, false)
            ->onlyMethods(['getId', 'getAllVisibleItems', 'setReservedOrderId'])
            ->getMock();
        $quote->method('getId')->willReturn(999);
        $quote->method('getAllVisibleItems')->willReturn([$this->getFakeMock(\Magento\Quote\Model\Quote\Item::class, true)]);
        $this->quoteRecreate->method('duplicate')->willReturn($quote);

        // The cart is already in the session when saving its reserved order ID fails
        $cartRepository = $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class);
        $cartRepository->method('save')->willThrowException(new \RuntimeException('Deadlock found'));

        $claims = [];
        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->method('claimStatus')->willReturnCallback(function ($id, $from, $to) use (&$claims) {
            $claims[] = [$id, $from, $to];
            return true;
        });
        $loggedErrors = [];
        $this->logging->method('addError')->willReturnCallback(function ($message) use (&$loggedErrors) {
            $loggedErrors[] = $message;
            return true;
        });

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'checkoutSession' => $this->checkoutSession,
            'cartRepository' => $cartRepository,
            'logging' => $this->logging,
        ]);

        $this->assertSame($secondChance, $this->invokeArgs('getSecondChanceByToken', ['test_token'], $instance));
        // Redeemed and not released: the customer has the cart
        $this->assertSame([[1, 'step1_sent', 'clicked']], $claims);
        $this->assertContains(
            'SecondChance: cart for order 000000001 restored, but finishing it failed: Deadlock found',
            $loggedErrors
        );
    }

    public function testAssertTokenRedeemableRefusesALinkWhoseOrderIsGone(): void
    {
        [$collectionFactory] = $this->getTokenRecord('step1_sent', '2026-11-02 10:00:00');

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(null);
        $this->orderFactory->method('create')->willReturn($order);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\NoSuchEntityException::class);
        $this->invokeArgs('assertTokenRedeemable', ['test_token'], $instance);
    }

    /**
     * Order lookup for a follow-up increment ID that is still free
     *
     * @return Order&\PHPUnit\Framework\MockObject\MockObject
     */
    private function getUnusedOrder()
    {
        $order = $this->createMock(Order::class);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(null);

        return $order;
    }

    public function testAssertTokenRedeemableDoesNotRedeemTheLink(): void
    {
        [$collectionFactory, $secondChance] = $this->getTokenRecord('step1_sent', '2026-11-02 10:00:00');
        $secondChance->expects($this->never())->method('setStatus');

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->never())->method('claimStatus');
        $resource->expects($this->never())->method('saveIfStatusUnchanged');
        $this->quoteRecreate->expects($this->never())->method('duplicate');

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory->method('create')->willReturn($order);
        $followUpOrderFinder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $followUpOrderFinder->method('getPaidRecoveryOrder')->with($order)->willReturn(null);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'followUpOrderFinder' => $followUpOrderFinder,
            'resource' => $resource,
            'quoteRecreate' => $this->quoteRecreate,
            'logging' => $this->logging,
        ]);

        $this->invokeArgs('assertTokenRedeemable', ['test_token'], $instance);
    }

    public function testAssertTokenRedeemableRefusesAPaidOrderWithoutChangingTheRecord(): void
    {
        [$collectionFactory, $secondChance] = $this->getTokenRecord('customer_paid', '2026-11-02 10:00:00');
        $secondChance->expects($this->never())->method('setStatus');

        $order = $this->getFakeMock(Order::class, true);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(123);
        $this->orderFactory->method('create')->willReturn($order);
        $followUpOrderFinder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $followUpOrderFinder->method('getPaidRecoveryOrder')->with($order)
            ->willReturn($this->getFakeMock(Order::class, true));

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->never())->method('claimStatus');
        $resource->expects($this->never())->method('saveIfStatusUnchanged');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'orderFactory' => $this->orderFactory,
            'followUpOrderFinder' => $followUpOrderFinder,
            'resource' => $resource,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\StateException::class);
        $this->expectExceptionMessage('This order has already been paid.');
        $this->invokeArgs('assertTokenRedeemable', ['test_token'], $instance);
    }

    public function testAssertTokenRedeemableRefusesAUsedLink(): void
    {
        [$collectionFactory] = $this->getTokenRecord('clicked', '2026-11-02 10:00:00');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
            'logging' => $this->logging,
        ]);

        $this->expectException(\Magento\Framework\Exception\StateException::class);
        $this->expectExceptionMessage('This link has already been used.');
        $this->invokeArgs('assertTokenRedeemable', ['test_token'], $instance);
    }

    #[DataProvider('stillDueProvider')]
    public function testReminderIsOnlySentWhileTheRecordKeepsItsLoadedStatus(?string $currentStatus, bool $due): void
    {
        $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $item->method('getId')->willReturn(7);

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->once())->method('getCurrentStatus')->with(7)->willReturn($currentStatus);

        $instance = $this->getInstance(['resource' => $resource, 'logging' => $this->logging]);

        $this->assertSame($due, $this->invokeArgs('isStillDue', [$item, 'step1_sent'], $instance));
    }

    public static function stillDueProvider(): array
    {
        return [
            'unchanged' => ['step1_sent', true],
            'link used since the batch was loaded' => ['clicked', false],
            'record deleted meanwhile' => [null, false],
        ];
    }

    public function testSetFinalStatusOnlyReplacesTheStatusTheRecordWasLoadedWith(): void
    {
        $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $item->method('getStatus')->willReturn('step1_sent');
        $item->expects($this->once())->method('setStatus')->with('out_of_stock');

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->never())->method('save');
        $resource->expects($this->once())->method('saveIfStatusUnchanged')->with($item, 'step1_sent');

        $instance = $this->getInstance(['resource' => $resource, 'logging' => $this->logging]);
        $this->invokeArgs('setFinalStatus', [$item, 'out_of_stock'], $instance);
    }

    public function testSetFinalStatusUsesTheGivenLoadedStatus(): void
    {
        // The cron already changed the status in memory before the error
        $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $item->method('getStatus')->willReturn('completed');

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->expects($this->once())->method('saveIfStatusUnchanged')->with($item, 'step1_sent');

        $instance = $this->getInstance(['resource' => $resource, 'logging' => $this->logging]);
        $this->invokeArgs('setFinalStatus', [$item, 'error', 'step1_sent'], $instance);
    }

    /**
     * @param int  $existingRecords
     * @param bool $expected
     */
    #[DataProvider('checkForMultipleEmailProvider')]
    public function testCheckForMultipleEmail(int $existingRecords, bool $expected)
    {
        $order = $this->getFakeMock(Order::class, true);
        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);

        $order->method('getStoreId')->willReturn('3');
        $order->method('getIncrementId')->willReturn('000000001-2');

        $collectionFactory->expects($this->once())->method('create')->willReturn($collection);

        $filters = [];
        $collection->method('addFieldToFilter')
            ->willReturnCallback(function ($field, $value) use (&$filters, $collection) {
                $filters[] = [$field, $value];
                return $collection;
            });
        $collection->method('getSize')->willReturn($existingRecords);

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
        ]);

        $result = $this->invokeArgs('checkForMultipleEmail', [$order, true], $instance);
        $this->assertSame($expected, $result);
        // Looked up by base order id in the order's store, among records that already got an email
        $this->assertSame(
            [
                ['order_id', '000000001'],
                ['store_id', 3],
                ['status', ['in' => ['completed', 'clicked']]],
            ],
            $filters
        );
    }

    /**
     * @return array
     */
    public static function checkForMultipleEmailProvider(): array
    {
        return [
            'one email per order, none sent yet' => [0, true],
            'one email per order, already sent'  => [1, false],
            'one email per order, sent twice'    => [2, false],
        ];
    }

    /**
     * Without the "one email per order" flag every order may get an email and nothing is looked up.
     */
    public function testCheckForMultipleEmailAllowsAllWithoutFlag()
    {
        $order = $this->getFakeMock(Order::class, true);
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $collectionFactory->expects($this->never())->method('create');

        $instance = $this->getInstance([
            'secondChanceCollectionFactory' => $collectionFactory,
        ]);

        $this->assertTrue($this->invokeArgs('checkForMultipleEmail', [$order, false], $instance));
    }

    /**
     * @return array
     */
    public static function placeholderEmailProvider(): array
    {
        return [
            'empty address is a placeholder'            => ['', true],
            'reserved example.com'                      => ['guest@example.com', true],
            'reserved example.com, mixed case'          => ['No-Reply@Example.COM', true],
            'reserved example.net'                      => ['guest@example.net', true],
            'reserved example.org'                      => ['guest@example.org', true],
            'real address'                              => ['klant@buckaroo.nl', false],
            'reserved domain only as a local part'      => ['example.com@buckaroo.nl', false],
            'reserved domain as a subdomain of a real one' => ['guest@example.com.buckaroo.nl', false],
        ];
    }

    /**
     * @param string $email
     * @param bool   $expected
     */
    #[DataProvider('placeholderEmailProvider')]
    public function testIsPlaceholderEmail(string $email, bool $expected): void
    {
        $instance = $this->getInstance();
        $method = new \ReflectionMethod($instance, 'isPlaceholderEmail');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($instance, $email));
    }

    /**
     * @return array
     */
    public static function placeholderGraceProvider(): array
    {
        return [
            'just created, still worth retrying'   => [5 * 60, false],
            'well inside the grace period'         => [30 * 60, false],
            'past the grace period, give up'       => [3 * 3600, true],
        ];
    }

    /**
     * @param int  $ageSeconds
     * @param bool $expected
     */
    #[DataProvider('placeholderGraceProvider')]
    public function testIsPastPlaceholderEmailGrace(int $ageSeconds, bool $expected): void
    {
        $now = 1700000000;

        $dateTime = $this->getFakeMock(\Magento\Framework\Stdlib\DateTime\DateTime::class)->getMock();
        $dateTime->method('gmtTimestamp')->willReturn($now);

        $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class)->getMock();
        $item->method('getCreatedAt')->willReturn(gmdate('Y-m-d H:i:s', $now - $ageSeconds));

        $instance = $this->getInstance(['dateTime' => $dateTime]);
        $method = new \ReflectionMethod($instance, 'isPastPlaceholderEmailGrace');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($instance, $item));
    }

    /**
     * BTI-1602: a paid follow-up order closes the record, however close its creation time is to the record's.
     */
    public function testPaidFollowUpOrderClosesTheRecord(): void
    {
        $abandonedOrder = $this->getFakeMock(Order::class, true);
        $paidOrder = $this->getFakeMock(Order::class, true);
        $paidOrder->method('getIncrementId')->willReturn('4003683258');

        $finder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $finder->expects($this->once())->method('getPaidOrder')
            ->with('klant@buckaroo.nl', $abandonedOrder)
            ->willReturn($paidOrder);
        $finder->expects($this->never())->method('getOrderAwaitingPayment');

        $item = $this->getSecondChanceRecord();
        $item->expects($this->once())->method('setStatus')->with('customer_paid');

        $this->assertTrue($this->invokeFollowUpCheck($finder, $item, $abandonedOrder));
    }

    /**
     * BTI-1602: with "send after 0 hours" the cron can run while the customer is still paying the replacement
     * checkout (buckaroo_cancel_order_id). The reminder waits for the next run instead of going out mid-payment.
     */
    public function testFollowUpOrderStillBeingPaidPostponesTheReminder(): void
    {
        $abandonedOrder = $this->getFakeMock(Order::class, true);
        $unpaidOrder = $this->getFakeMock(Order::class, true);
        $unpaidOrder->method('getIncrementId')->willReturn('4003683258');

        $finder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $finder->method('getPaidOrder')->willReturn(null);
        $finder->expects($this->once())->method('getOrderAwaitingPayment')
            ->with('klant@buckaroo.nl', $abandonedOrder, 3600)
            ->willReturn($unpaidOrder);

        $item = $this->getSecondChanceRecord();
        $item->expects($this->never())->method('setStatus');

        $this->assertTrue($this->invokeFollowUpCheck($finder, $item, $abandonedOrder));
    }

    public function testNoFollowUpOrderLetsTheReminderThrough(): void
    {
        $finder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $finder->method('getPaidOrder')->willReturn(null);
        $finder->method('getOrderAwaitingPayment')->willReturn(null);

        $item = $this->getSecondChanceRecord();
        $item->expects($this->never())->method('setStatus');

        $this->assertFalse($this->invokeFollowUpCheck($finder, $item, $this->getFakeMock(Order::class, true)));
    }

    public function testFollowUpCheckDoesNothingWhenThePaidOrderCheckIsDisabled(): void
    {
        $finder = $this->getFakeMock(FollowUpOrderFinder::class, true);
        $finder->expects($this->never())->method('getPaidOrder');
        $finder->expects($this->never())->method('getOrderAwaitingPayment');

        $this->assertFalse(
            $this->invokeFollowUpCheck($finder, $this->getSecondChanceRecord(), $this->getFakeMock(Order::class, true), false)
        );
    }

    /**
     * @param FollowUpOrderFinder|\PHPUnit\Framework\MockObject\MockObject $finder
     * @param \Buckaroo\Magento2\Model\SecondChance                          $item
     * @param Order                                                          $abandonedOrder
     * @param bool                                                           $checkEnabled
     * @return bool
     */
    private function invokeFollowUpCheck($finder, $item, $abandonedOrder, bool $checkEnabled = true): bool
    {
        $configProvider = $this->getFakeMock(ConfigProvider::class, true);
        $configProvider->method('isPaidOrderCheckEnabled')->willReturn($checkEnabled);

        $instance = $this->getInstance([
            'configProvider'      => $configProvider,
            'followUpOrderFinder' => $finder,
            'resource'            => $this->getFakeMock(ResourceSecondChance::class, true),
        ]);

        return (new \ReflectionMethod($instance, 'hasFollowUpOrder'))->invoke($instance, $item, $abandonedOrder, 1);
    }

    /**
     * @return \Buckaroo\Magento2\Model\SecondChance|\PHPUnit\Framework\MockObject\MockObject
     */
    private function getSecondChanceRecord()
    {
        $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
        $item->method('getOrderId')->willReturn('4003683235');
        $item->method('getCustomerEmail')->willReturn('klant@buckaroo.nl');

        return $item;
    }

    public function testIsPastPlaceholderEmailGraceHandlesAnUnparsableDate(): void
    {
        $dateTime = $this->getFakeMock(\Magento\Framework\Stdlib\DateTime\DateTime::class)->getMock();
        $dateTime->method('gmtTimestamp')->willReturn(1700000000);

        $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class)->getMock();
        $item->method('getCreatedAt')->willReturn('not a date');

        $instance = $this->getInstance(['dateTime' => $dateTime]);
        $method = new \ReflectionMethod($instance, 'isPastPlaceholderEmailGrace');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke($instance, $item));
    }

    public function testReminderThatFailsWithAPhpErrorIsClosedAndTheNextOneIsSent(): void
    {
        $order = $this->getFakeMock(Order::class, true);
        $order->method('getId')->willReturn(5);
        $order->method('getState')->willReturn('canceled');
        $order->method('getIncrementId')->willReturn('100000001');
        $order->method('getCustomerEmail')->willReturn('klant@buckaroo.nl');
        $this->orderFactory->method('create')->willReturn($order);
        $order->method('loadByIncrementIdAndStoreId')->willReturnSelf();
        $order->method('loadByIncrementId')->willReturnSelf();

        $this->configProvider->method('isEmailStepEnabled')->willReturn(true);
        $this->configProvider->method('isSecondChanceMultipleEnabled')->willReturn(true);

        $statuses = [];
        $items = [];
        foreach (['100000001', '100000002'] as $orderId) {
            $item = $this->getFakeMock(\Buckaroo\Magento2\Model\SecondChance::class, true);
            $item->method('getId')->willReturn((int) $orderId);
            $item->method('getOrderId')->willReturn($orderId);
            $item->method('getStatus')->willReturn('step1_sent');
            $item->method('setStatus')->willReturnCallback(
                function ($status) use (&$statuses, $orderId, $item) {
                    $statuses[$orderId] = $status;
                    return $item;
                }
            );
            $items[] = $item;
        }

        $collection = $this->getFakeMock(\Buckaroo\Magento2\Model\ResourceModel\SecondChance\Collection::class, true);
        $collection->method('addStoreFilter')->willReturnSelf();
        $collection->method('addStepDueFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($items));
        $collectionFactory = $this->getFakeMock(SecondChanceCollectionFactory::class, true);
        $collectionFactory->method('create')->willReturn($collection);

        $resource = $this->getFakeMock(ResourceSecondChance::class, true);
        $resource->method('getCurrentStatus')->willReturn('step1_sent');
        $resource->expects($this->exactly(2))->method('saveIfStatusUnchanged');

        $instance = $this->getMockBuilder(SecondChanceRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendMail'])
            ->getMock();
        $mails = 0;
        $instance->expects($this->exactly(2))->method('sendMail')->willReturnCallback(
            function () use (&$mails) {
                if (++$mails === 1) {
                    throw new \TypeError('Wrong type');
                }
            }
        );
        foreach ([
            'secondChanceCollectionFactory' => $collectionFactory,
            'configProvider' => $this->configProvider,
            'orderFactory' => $this->orderFactory,
            'resource' => $resource,
            'logging' => $this->logging,
            'dateTime' => $this->dateTime,
        ] as $name => $value) {
            (new \ReflectionProperty(SecondChanceRepository::class, $name))->setValue($instance, $value);
        }

        $store = $this->createMock(\Magento\Store\Api\Data\StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $instance->getSecondChanceCollection(2, $store);

        $this->assertSame(['100000001' => 'error', '100000002' => 'completed'], $statuses);
    }
}
