<?php

/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please send an email
 * to support@buckaroo.nl so we can send you a copy immediately.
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

namespace Buckaroo\Magento2\Test\Unit\ViewModel;

use Buckaroo\Magento2\Test\BaseTest;
use Buckaroo\Magento2\ViewModel\PpeCustomerDetails;
use Magento\Backend\Model\Session\Quote as QuoteSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;

class PpeCustomerDetailsTest extends BaseTest
{
    private const EMPTY_DETAILS = [
        'email'      => '',
        'firstName'  => '',
        'middleName' => '',
        'lastName'   => '',
        'gender'     => '',
    ];

    public function testReadsBillingAddressAndQuoteEmail()
    {
        $viewModel = $this->createViewModel(
            ['customer_email' => 'jan@example.com'],
            ['firstname' => 'Jan', 'middlename' => 'van', 'lastname' => 'Jansen', 'prefix' => 'Mevr.']
        );

        $this->assertSame(
            [
                'email'      => 'jan@example.com',
                'firstName'  => 'Jan',
                'middleName' => 'van',
                'lastName'   => 'Jansen',
                'gender'     => PpeCustomerDetails::GENDER_FEMALE,
            ],
            $viewModel->getCustomerDetails()
        );
    }

    public function testReturnsEmptyStringsWhenTheQuoteHasNoDetails()
    {
        $viewModel = $this->createViewModel([], []);

        $this->assertSame(self::EMPTY_DETAILS, $viewModel->getCustomerDetails());
    }

    public function testFallsBackToTheBillingAddressEmail()
    {
        $viewModel = $this->createViewModel([], ['email' => 'billing@example.com']);

        $this->assertSame('billing@example.com', $viewModel->getCustomerDetails()['email']);
    }

    public function testFallsBackToTheCustomerAccountEmail()
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('account@example.com');

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->expects($this->once())->method('getById')->with(42)->willReturn($customer);

        $viewModel = $this->createViewModel(['customer_id' => '42'], [], null, $customerRepository);

        $this->assertSame('account@example.com', $viewModel->getCustomerDetails()['email']);
    }

    public function testUnknownCustomerGivesAnEmptyEmail()
    {
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willThrowException(new NoSuchEntityException());

        $viewModel = $this->createViewModel(['customer_id' => '42'], [], null, $customerRepository);

        $this->assertSame('', $viewModel->getCustomerDetails()['email']);
    }

    public function testQuoteEmailWinsOverBillingAddressAndAccount()
    {
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->expects($this->never())->method('getById');

        $viewModel = $this->createViewModel(
            ['customer_email' => 'quote@example.com', 'customer_id' => '42'],
            ['email' => 'billing@example.com'],
            null,
            $customerRepository
        );

        $this->assertSame('quote@example.com', $viewModel->getCustomerDetails()['email']);
    }

    public function testBillingAddressEmailWinsOverAccount()
    {
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->expects($this->never())->method('getById');

        $viewModel = $this->createViewModel(
            ['customer_id' => '42'],
            ['email' => 'billing@example.com'],
            null,
            $customerRepository
        );

        $this->assertSame('billing@example.com', $viewModel->getCustomerDetails()['email']);
    }

    /**
     * @dataProvider prefixProvider
     *
     * @param string|null $prefix
     * @param string      $expectedGender
     */
    public function testDerivesTheSalutationFromThePrefix($prefix, string $expectedGender)
    {
        $viewModel = $this->createViewModel([], ['prefix' => $prefix]);

        $this->assertSame($expectedGender, $viewModel->getCustomerDetails()['gender']);
    }

    /**
     * @return array
     */
    public static function prefixProvider(): array
    {
        return [
            'no prefix'           => [null, ''],
            'male prefix'         => ['Mr.', PpeCustomerDetails::GENDER_MALE],
            'dutch female prefix' => ['mevr.', PpeCustomerDetails::GENDER_FEMALE],
            'padded female'       => [' Ms ', PpeCustomerDetails::GENDER_FEMALE],
            'other prefix'        => ['Dr.', PpeCustomerDetails::GENDER_MALE],
        ];
    }

    public function testNonEmptyPostedValuesTakePrecedence()
    {
        $viewModel = $this->createViewModel(
            ['customer_email' => 'jan@example.com'],
            ['firstname' => 'Jan', 'lastname' => 'Jansen', 'prefix' => 'Mr.'],
            [
                'method'                     => 'buckaroo_magento2_payperemail',
                'customer_email'             => ' typed@example.com ',
                'customer_billingFirstName'  => 'Typed',
                'customer_billingMiddleName' => '',
                'customer_billingLastName'   => '',
                'customer_gender'            => '0',
            ]
        );

        $this->assertSame(
            [
                'email'      => 'typed@example.com',
                'firstName'  => 'Typed',
                'middleName' => '',
                'lastName'   => 'Jansen',
                'gender'     => '0',
            ],
            $viewModel->getCustomerDetails()
        );
    }

    public function testPostedValuesOfAnotherMethodAreIgnored()
    {
        $viewModel = $this->createViewModel(
            [],
            ['firstname' => 'Jan'],
            ['method' => 'checkmo', 'customer_billingFirstName' => 'Typed']
        );

        $this->assertSame('Jan', $viewModel->getCustomerDetails()['firstName']);
    }

    /**
     * @dataProvider malformedPaymentProvider
     *
     * @param mixed $postedPayment
     */
    public function testMalformedPostedPaymentIsIgnored($postedPayment)
    {
        $viewModel = $this->createViewModel([], ['firstname' => 'Jan'], $postedPayment);

        $this->assertSame('Jan', $viewModel->getCustomerDetails()['firstName']);
    }

    /**
     * @return array
     */
    public static function malformedPaymentProvider(): array
    {
        return [
            'not an array'      => ['buckaroo_magento2_payperemail'],
            'no method'         => [['customer_billingFirstName' => 'Typed']],
            'array field value' => [[
                'method'                    => 'buckaroo_magento2_payperemail',
                'customer_billingFirstName' => ['Typed'],
            ]],
        ];
    }

    /**
     * @param array                            $quoteData
     * @param array                            $billingAddress
     * @param mixed                            $postedPayment
     * @param CustomerRepositoryInterface|null $customerRepository
     *
     * @return PpeCustomerDetails
     */
    private function createViewModel(
        array $quoteData,
        array $billingAddress,
        $postedPayment = null,
        ?CustomerRepositoryInterface $customerRepository = null
    ): PpeCustomerDetails {
        $address = $this->createMock(Address::class);
        $address->method('getFirstname')->willReturn($billingAddress['firstname'] ?? null);
        $address->method('getMiddlename')->willReturn($billingAddress['middlename'] ?? null);
        $address->method('getLastname')->willReturn($billingAddress['lastname'] ?? null);
        $address->method('getPrefix')->willReturn($billingAddress['prefix'] ?? null);
        $address->method('getEmail')->willReturn($billingAddress['email'] ?? null);

        $quote = $this->createMock(Quote::class);
        $quote->method('getBillingAddress')->willReturn($address);
        $quote->method('getData')->willReturnCallback(
            function ($key = '') use ($quoteData) {
                return $quoteData[$key] ?? null;
            }
        );

        $quoteSession = $this->createMock(QuoteSession::class);
        $quoteSession->method('getQuote')->willReturn($quote);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('payment')->willReturn($postedPayment);

        if ($customerRepository === null) {
            // Tests that expect an account lookup pass their own repository; any other lookup is a failure.
            $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
            $customerRepository->expects($this->never())->method('getById');
        }

        return new PpeCustomerDetails($quoteSession, $customerRepository, $request);
    }
}
