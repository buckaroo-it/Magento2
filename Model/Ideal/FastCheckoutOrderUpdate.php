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

namespace Buckaroo\Magento2\Model\Ideal;

use Buckaroo\Magento2\Api\Data\PushRequestInterface;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Ideal;
use Magento\Customer\Helper\Address as AddressHelper;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory as CountryCollectionFactory;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Writes the contact details and addresses the shopper chose at their bank during iDEAL Fast Checkout to the order.
 *
 * The express button places the order with a placeholder address (or the customer's default address); Buckaroo
 * returns the real details in the return and the push of the payment. Callers pass only a request whose signature
 * was validated. The details are applied once: the first of return and push wins, later requests change nothing.
 */
class FastCheckoutOrderUpdate
{
    public const TRANSACTION_FLOW = 'Fast_Checkout';

    /**
     * Payment additional information key set once the details were applied
     */
    public const APPLIED_FLAG = 'buckaroo_fast_checkout_details_applied';

    private const SHIPPING_PREFIX = 'ShippingAddress';
    private const INVOICE_PREFIX = 'InvoiceAddress';

    /**
     * Locales of the country names Buckaroo may send
     */
    private const COUNTRY_NAME_LOCALES = ['en_US', 'nl_NL'];

    /**
     * @var CountryCollectionFactory
     */
    private $countryCollectionFactory;

    /**
     * @var AddressHelper
     */
    private $addressHelper;

    /**
     * @var BuckarooLoggerInterface
     */
    private $logger;

    /**
     * @var string[]|null
     */
    private $countryIds;

    /**
     * @param CountryCollectionFactory $countryCollectionFactory
     * @param AddressHelper            $addressHelper
     * @param BuckarooLoggerInterface  $logger
     */
    public function __construct(
        CountryCollectionFactory $countryCollectionFactory,
        AddressHelper $addressHelper,
        BuckarooLoggerInterface $logger
    ) {
        $this->countryCollectionFactory = $countryCollectionFactory;
        $this->addressHelper = $addressHelper;
        $this->logger = $logger;
    }

    /**
     * Apply the Fast Checkout details of a successful, signed request to the order (not saved)
     *
     * @param OrderInterface       $order
     * @param PushRequestInterface $request
     *
     * @return bool true when the order was changed and has to be saved
     */
    public function apply(OrderInterface $order, PushRequestInterface $request): bool
    {
        if (!$this->isPendingFastCheckout($order, $request)) {
            return false;
        }

        $contact = [
            'firstname' => $this->read($request, 'ContactDetailsFirstName'),
            'lastname'  => $this->read($request, 'ContactDetailsLastName'),
            'email'     => $this->read($request, 'ContactDetailsEmail'),
            'telephone' => $this->read($request, 'ContactDetailsPhoneNumber'),
        ];
        $shipping = $this->readAddress($request, self::SHIPPING_PREFIX, $contact);
        $billing = $this->hasAddress($request, self::INVOICE_PREFIX)
            ? $this->readAddress($request, self::INVOICE_PREFIX, $contact)
            : $shipping;
        $email = $order->getCustomerIsGuest() && $this->isEmail($contact['email']) ? $contact['email'] : null;

        if ($shipping === null && $billing === null && $email === null) {
            $this->logger->addDebug(sprintf(
                '[iDEAL Fast Checkout] | [%s:%s] - No details to apply to order %s',
                __METHOD__,
                __LINE__,
                $order->getIncrementId()
            ));
            return false;
        }

        if ($email !== null) {
            $this->updateGuestCustomer($order, $email, $contact, $billing ?? $shipping);
        }
        $this->updateAddress($order->getShippingAddress(), $shipping, $order);
        $this->updateAddress($order->getBillingAddress(), $billing, $order);

        $order->getPayment()->setAdditionalInformation(self::APPLIED_FLAG, true);

        return true;
    }

    /**
     * Whether the request is an iDEAL Fast Checkout payment whose details were not applied to the order yet
     *
     * @param OrderInterface       $order
     * @param PushRequestInterface $request
     *
     * @return bool
     */
    private function isPendingFastCheckout(OrderInterface $order, PushRequestInterface $request): bool
    {
        $payment = $order->getPayment();

        return $payment !== null
            && $payment->getMethod() === Ideal::CODE
            && !$payment->getAdditionalInformation(self::APPLIED_FLAG)
            && strcasecmp($this->read($request, 'TransactionFlow'), self::TRANSACTION_FLOW) === 0;
    }

    /**
     * Address fields with the given prefix, or null when the address is incomplete or its country is unknown
     *
     * @param PushRequestInterface $request
     * @param string               $prefix
     * @param array                $contact
     *
     * @return array|null
     */
    private function readAddress(PushRequestInterface $request, string $prefix, array $contact): ?array
    {
        $address = [
            'firstname'    => $this->read($request, $prefix . 'FirstName') ?: $contact['firstname'],
            'lastname'     => $this->read($request, $prefix . 'LastName') ?: $contact['lastname'],
            'company'      => $this->read($request, $prefix . 'CompanyName'),
            'street'       => $this->read($request, $prefix . 'Street'),
            'house_number' => $this->read($request, $prefix . 'HouseNumber'),
            'addition'     => $this->read($request, $prefix . 'Addition'),
            'postcode'     => $this->read($request, $prefix . 'PostalCode'),
            'city'         => $this->read($request, $prefix . 'City'),
            'telephone'    => $contact['telephone'],
        ];

        if ($address['street'] === '' || $address['city'] === '' || $address['postcode'] === '') {
            return null;
        }

        $countryName = $this->read($request, $prefix . 'CountryName');
        $address['country_id'] = $this->getCountryId($countryName);
        if ($address['country_id'] === null) {
            $this->logger->addWarning(sprintf(
                '[iDEAL Fast Checkout] | [%s:%s] - Unknown country "%s", %s not applied',
                __METHOD__,
                __LINE__,
                $countryName,
                $prefix
            ));
            return null;
        }

        return $address;
    }

    /**
     * Whether the request has an address with the given prefix, complete or not
     *
     * @param PushRequestInterface $request
     * @param string               $prefix
     *
     * @return bool
     */
    private function hasAddress(PushRequestInterface $request, string $prefix): bool
    {
        foreach (['Street', 'City', 'PostalCode', 'CountryName'] as $field) {
            if ($this->read($request, $prefix . $field) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Set the e-mail and name of a guest order
     *
     * @param OrderInterface $order
     * @param string         $email
     * @param array          $contact
     * @param array|null     $address
     *
     * @return void
     */
    private function updateGuestCustomer(OrderInterface $order, string $email, array $contact, ?array $address): void
    {
        $order->setCustomerEmail($email);

        $firstname = $contact['firstname'] ?: ($address['firstname'] ?? '');
        $lastname = $contact['lastname'] ?: ($address['lastname'] ?? '');
        if ($firstname !== '' && $lastname !== '') {
            $order->setCustomerFirstname($firstname);
            $order->setCustomerLastname($lastname);
        }
    }

    /**
     * Replace an order address with the one from the bank
     *
     * @param OrderAddressInterface|null $orderAddress
     * @param array|null                 $address
     * @param OrderInterface             $order
     *
     * @return void
     */
    private function updateAddress(?OrderAddressInterface $orderAddress, ?array $address, OrderInterface $order): void
    {
        if ($orderAddress === null || $address === null) {
            return;
        }

        if ($address['firstname'] !== '' && $address['lastname'] !== '') {
            $orderAddress->setFirstname($address['firstname']);
            $orderAddress->setLastname($address['lastname']);
        }

        if ($orderAddress->getCountryId() !== $address['country_id']) {
            $orderAddress->setRegion(null);
            $orderAddress->setRegionId(null);
        }

        $lineCount = (int)$this->addressHelper->getStreetLines($order->getStoreId());
        $orderAddress->setCompany($address['company'] !== '' ? $address['company'] : null);
        $orderAddress->setStreet($this->getStreetLines($address, $lineCount));
        $orderAddress->setPostcode($address['postcode']);
        $orderAddress->setCity($address['city']);
        $orderAddress->setCountryId($address['country_id']);
        $orderAddress->setEmail($order->getCustomerEmail());

        if ($address['telephone'] !== '') {
            $orderAddress->setTelephone($address['telephone']);
        }
    }

    /**
     * Street, house number and addition spread over the store's number of street lines
     *
     * @param array $address
     * @param int   $lineCount
     *
     * @return string[]
     */
    private function getStreetLines(array $address, int $lineCount): array
    {
        $number = trim($address['house_number'] . ' ' . $address['addition']);

        if ($lineCount >= 3 && $address['house_number'] !== '') {
            return array_values(array_filter(
                [$address['street'], $address['house_number'], $address['addition']],
                'strlen'
            ));
        }

        if ($lineCount === 2 && $number !== '') {
            return [$address['street'], $number];
        }

        return [trim($address['street'] . ' ' . $number)];
    }

    /**
     * Country id for an ISO code or an English or Dutch country name
     *
     * @param string $value
     *
     * @return string|null
     */
    private function getCountryId(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $countryIds = $this->getCountryIds();
        if (strlen($value) === 2 && in_array(strtoupper($value), $countryIds, true)) {
            return strtoupper($value);
        }

        $name = mb_strtolower($value);
        foreach ($countryIds as $countryId) {
            foreach (self::COUNTRY_NAME_LOCALES as $locale) {
                if (mb_strtolower((string)\Locale::getDisplayRegion('-' . $countryId, $locale)) === $name) {
                    return $countryId;
                }
            }
        }

        return null;
    }

    /**
     * All country ids of the directory
     *
     * @return string[]
     */
    private function getCountryIds(): array
    {
        if ($this->countryIds === null) {
            $this->countryIds = array_map('strval', $this->countryCollectionFactory->create()->getAllIds());
        }

        return $this->countryIds;
    }

    /**
     * Trimmed value of an iDEAL service parameter, read the same way for HTTP POST and JSON requests
     *
     * @param PushRequestInterface $request
     * @param string               $parameter e.g. "ContactDetailsEmail"
     *
     * @return string
     */
    private function read(PushRequestInterface $request, string $parameter): string
    {
        $getter = 'getServiceIdeal' . ucfirst(strtolower($parameter));
        $value = $request->$getter();

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * Whether the value is a valid e-mail address
     *
     * @param string $value
     *
     * @return bool
     */
    private function isEmail(string $value): bool
    {
        return $value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }
}
