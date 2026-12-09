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

namespace Buckaroo\Magento2\Test\Unit\Model\Ideal;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Ideal;
use Buckaroo\Magento2\Model\Ideal\FastCheckoutOrderUpdate;
use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Model\RequestPush\JsonPushRequest;
use Buckaroo\Magento2\Model\Validator\Push as PushValidator;
use Buckaroo\Magento2\Model\Validator\PushSDK;
use Magento\Customer\Helper\Address as AddressHelper;
use Magento\Directory\Model\ResourceModel\Country\Collection as CountryCollection;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory as CountryCollectionFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;

/**
 * The test bank of Buckaroo returns John Tester, Zonnebaan 9C, 3542EA Utrecht, Netherlands, test@test.nl.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class FastCheckoutOrderUpdateTest extends TestCase
{
    private const DETAILS = [
        'TransactionFlow'           => 'Fast_Checkout',
        'ContactDetailsFirstName'   => 'John',
        'ContactDetailsLastName'    => 'Tester',
        'ContactDetailsEmail'       => 'test@test.nl',
        'ContactDetailsPhoneNumber' => '+31612345678',
        'ShippingAddressFirstName'  => 'John',
        'ShippingAddressLastName'   => 'Tester',
        'ShippingAddressStreet'     => 'Zonnebaan',
        'ShippingAddressHouseNumber' => '9',
        'ShippingAddressAddition'   => 'C',
        'ShippingAddressPostalCode' => '3542EA',
        'ShippingAddressCity'       => 'Utrecht',
        'ShippingAddressCountryName' => 'Netherlands',
        'ShippingAddressCompanyName' => 'Test Company',
        'InvoiceAddressFirstName'   => 'Jane',
        'InvoiceAddressLastName'    => 'Tester',
        'InvoiceAddressStreet'      => 'Grote Markt',
        'InvoiceAddressHouseNumber' => '1',
        'InvoiceAddressAddition'    => '',
        'InvoiceAddressPostalCode'  => '1000',
        'InvoiceAddressCity'        => 'Brussel',
        'InvoiceAddressCountryName' => 'België',
        'InvoiceAddressCompanyName' => '',
    ];

    /**
     * @var int
     */
    private $streetLines = 2;

    public function testAGuestOrderGetsTheAddressesEmailAndNameFromTheBank(): void
    {
        $order = $this->order(true);

        $this->assertTrue($this->service()->apply($order, $this->httpRequest(self::DETAILS)));

        $this->assertSame('test@test.nl', $order->getCustomerEmail());
        $this->assertSame('John', $order->getCustomerFirstname());
        $this->assertSame('Tester', $order->getCustomerLastname());

        $shipping = $order->getShippingAddress();
        $this->assertSame('John', $shipping->getFirstname());
        $this->assertSame('Tester', $shipping->getLastname());
        $this->assertSame('Test Company', $shipping->getCompany());
        $this->assertSame(['Zonnebaan', '9 C'], $shipping->getStreet());
        $this->assertSame('3542EA', $shipping->getPostcode());
        $this->assertSame('Utrecht', $shipping->getCity());
        $this->assertSame('NL', $shipping->getCountryId());
        $this->assertSame('+31612345678', $shipping->getTelephone());
        $this->assertSame('test@test.nl', $shipping->getEmail());

        $billing = $order->getBillingAddress();
        $this->assertSame('Jane', $billing->getFirstname());
        $this->assertNull($billing->getCompany());
        $this->assertSame(['Grote Markt', '1'], $billing->getStreet());
        $this->assertSame('BE', $billing->getCountryId(), 'Dutch country names are understood too');
        $this->assertNull($billing->getRegion(), 'The region of another country is cleared');
        $this->assertNull($billing->getRegionId());

        $this->assertTrue($order->getPayment()->getAdditionalInformation(FastCheckoutOrderUpdate::APPLIED_FLAG));
    }

    public function testACustomerOrderKeepsTheAccountEmailAndName(): void
    {
        $order = $this->order(false);

        $this->assertTrue($this->service()->apply($order, $this->jsonRequest(self::DETAILS)));

        $this->assertSame('roni@example.com', $order->getCustomerEmail());
        $this->assertSame('Veronica', $order->getCustomerFirstname());
        $this->assertSame('roni@example.com', $order->getShippingAddress()->getEmail());
        $this->assertSame(['Zonnebaan', '9 C'], $order->getShippingAddress()->getStreet());
        $this->assertSame('John', $order->getShippingAddress()->getFirstname());
    }

    public function testTheStreetFollowsTheStoresNumberOfStreetLines(): void
    {
        $this->streetLines = 3;
        $order = $this->order(true);
        $this->service()->apply($order, $this->httpRequest(self::DETAILS));
        $this->assertSame(['Zonnebaan', '9', 'C'], $order->getShippingAddress()->getStreet());
        $this->assertSame(['Grote Markt', '1'], $order->getBillingAddress()->getStreet());

        $this->streetLines = 1;
        $order = $this->order(true);
        $this->service()->apply($order, $this->httpRequest(self::DETAILS));
        $this->assertSame(['Zonnebaan 9 C'], $order->getShippingAddress()->getStreet());
    }

    public function testTheShippingAddressIsUsedForBillingWithoutAnInvoiceAddress(): void
    {
        $details = array_filter(
            self::DETAILS,
            static fn(string $key): bool => strpos($key, 'InvoiceAddress') !== 0,
            ARRAY_FILTER_USE_KEY
        );
        $details['ShippingAddressCountryName'] = 'nl';
        $order = $this->order(true);

        $this->service()->apply($order, $this->httpRequest($details));

        $this->assertSame(['Zonnebaan', '9 C'], $order->getBillingAddress()->getStreet());
        $this->assertSame('NL', $order->getBillingAddress()->getCountryId(), 'An ISO code is accepted as well');
    }

    public function testAnAddressWithAnUnknownCountryIsLeftAlone(): void
    {
        $details = self::DETAILS;
        $details['ShippingAddressCountryName'] = 'Atlantis';
        $order = $this->order(true);

        $this->assertTrue($this->service()->apply($order, $this->httpRequest($details)));

        $this->assertSame(['123 Placeholder St'], $order->getShippingAddress()->getStreet());
        $this->assertSame('Grote Markt', $order->getBillingAddress()->getStreet()[0]);
        $this->assertSame('test@test.nl', $order->getCustomerEmail());
    }

    public function testAnInvoiceAddressWithAnUnknownCountryIsNotReplacedByTheShippingAddress(): void
    {
        $details = self::DETAILS;
        $details['InvoiceAddressCountryName'] = 'Atlantis';
        $order = $this->order(true);

        $this->service()->apply($order, $this->httpRequest($details));

        $this->assertSame(['Zonnebaan', '9 C'], $order->getShippingAddress()->getStreet());
        $this->assertSame(['123 Placeholder St'], $order->getBillingAddress()->getStreet());
        $this->assertSame('Guest', $order->getBillingAddress()->getFirstname());
    }

    public function testNothingChangesForANormalIdealPayment(): void
    {
        $details = self::DETAILS;
        unset($details['TransactionFlow']);
        $order = $this->order(true);

        $this->assertFalse($this->service()->apply($order, $this->httpRequest($details)));

        $this->assertPlaceholderOrder($order);
    }

    public function testTheDetailsAreAppliedOnlyOnce(): void
    {
        $order = $this->order(true);
        $order->getPayment()->setAdditionalInformation(FastCheckoutOrderUpdate::APPLIED_FLAG, true);

        $this->assertFalse($this->service()->apply($order, $this->httpRequest(self::DETAILS)));

        $this->assertPlaceholderOrder($order);
    }

    public function testOtherPaymentMethodsAreIgnored(): void
    {
        $order = $this->order(true);
        $order->getPayment()->setMethod('buckaroo_magento2_paypal');

        $this->assertFalse($this->service()->apply($order, $this->httpRequest(self::DETAILS)));

        $this->assertPlaceholderOrder($order);
    }

    public function testAnInvalidEmailIsNotUsed(): void
    {
        $details = self::DETAILS;
        $details['ContactDetailsEmail'] = 'not-an-email';
        $order = $this->order(true);

        $this->service()->apply($order, $this->httpRequest($details));

        $this->assertSame('guest@example.com', $order->getCustomerEmail());
        $this->assertSame('guest@example.com', $order->getShippingAddress()->getEmail());
    }

    private function assertPlaceholderOrder(Order $order): void
    {
        $this->assertSame('guest@example.com', $order->getCustomerEmail());
        $this->assertSame(['123 Placeholder St'], $order->getShippingAddress()->getStreet());
        $this->assertSame('Guest', $order->getBillingAddress()->getFirstname());
    }

    private function service(): FastCheckoutOrderUpdate
    {
        $collection = $this->createMock(CountryCollection::class);
        $collection->method('getAllIds')->willReturn(['BE', 'DE', 'NL', 'US']);
        $collectionFactory = $this->createMock(CountryCollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $addressHelper = $this->createMock(AddressHelper::class);
        $addressHelper->method('getStreetLines')->willReturn($this->streetLines);

        return new FastCheckoutOrderUpdate(
            $collectionFactory,
            $addressHelper,
            $this->createMock(BuckarooLoggerInterface::class)
        );
    }

    private function order(bool $isGuest): Order
    {
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $payment->setMethod(Ideal::CODE);

        $shipping = $this->placeholderAddress($isGuest);
        $billing = $this->placeholderAddress($isGuest);
        $billing->setRegion('Utrecht')->setRegionId(1);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'getShippingAddress', 'getBillingAddress', 'getStoreId', 'getIncrementId'])
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getShippingAddress')->willReturn($shipping);
        $order->method('getBillingAddress')->willReturn($billing);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('300000001');

        $order->setCustomerIsGuest($isGuest ? 1 : 0);
        $order->setCustomerEmail($isGuest ? 'guest@example.com' : 'roni@example.com');
        $order->setCustomerFirstname($isGuest ? 'Guest' : 'Veronica');
        $order->setCustomerLastname($isGuest ? 'User' : 'Costello');

        return $order;
    }

    private function placeholderAddress(bool $isGuest): Address
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setData([
            'firstname'  => 'Guest',
            'lastname'   => 'User',
            'street'     => '123 Placeholder St',
            'city'       => 'Placeholder City',
            'postcode'   => '00000',
            'country_id' => 'NL',
            'telephone'  => '0000000000',
            'email'      => $isGuest ? 'guest@example.com' : 'roni@example.com',
        ]);

        return $address;
    }

    private function httpRequest(array $details): PushRequestInterface
    {
        $data = ['brq_statuscode' => '190'];
        foreach ($details as $name => $value) {
            $data['brq_SERVICE_ideal_' . $name] = $value;
        }

        return new HttppostPushRequest($data, $this->createMock(PushValidator::class));
    }

    private function jsonRequest(array $details): PushRequestInterface
    {
        $parameters = [];
        foreach ($details as $name => $value) {
            $parameters[] = ['Name' => $name, 'Value' => $value];
        }

        return new JsonPushRequest(
            ['Transaction' => ['Services' => [['Name' => 'ideal', 'Parameters' => $parameters]]]],
            $this->createMock(PushSDK::class)
        );
    }
}
