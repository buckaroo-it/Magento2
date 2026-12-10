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

namespace Buckaroo\Magento2\ViewModel;

use Buckaroo\Magento2\Model\Method\PayPerEmail;
use Magento\Backend\Model\Session\Quote as QuoteSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Quote\Model\Quote;

/**
 * Customer details that prefill the PayPerEmail fields on the admin order-create page.
 *
 * The values are read from the admin order quote: core renders the billing address and the account email from
 * that same quote, and applies posted order data to it before a reloaded block is rendered. The fields are
 * therefore filled on full page loads and on reloads without depending on JavaScript, which the admin
 * order-create Content Security Policy (Magento 2.4.7+) may block.
 */
class PpeCustomerDetails implements ArgumentInterface
{
    public const GENDER_MALE = '1';
    public const GENDER_FEMALE = '2';

    private const FEMALE_PREFIXES = ['mrs.', 'mrs', 'ms.', 'ms', 'mevr.', 'mevr', 'mw.', 'mw'];

    /**
     * Posted PayPerEmail form fields, mapped to the keys of the customer details.
     */
    private const POSTED_FIELDS = [
        'customer_email'             => 'email',
        'customer_billingFirstName'  => 'firstName',
        'customer_billingMiddleName' => 'middleName',
        'customer_billingLastName'   => 'lastName',
        'customer_gender'            => 'gender',
    ];

    /**
     * @var QuoteSession
     */
    private $quoteSession;

    /**
     * @var CustomerRepositoryInterface
     */
    private $customerRepository;

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @param QuoteSession                $quoteSession
     * @param CustomerRepositoryInterface $customerRepository
     * @param RequestInterface            $request
     */
    public function __construct(
        QuoteSession $quoteSession,
        CustomerRepositoryInterface $customerRepository,
        RequestInterface $request
    ) {
        $this->quoteSession = $quoteSession;
        $this->customerRepository = $customerRepository;
        $this->request = $request;
    }

    /**
     * Get the values for the PayPerEmail fields
     *
     * Values the admin already entered in the PayPerEmail fields are posted along when the payment block reloads;
     * those take precedence over the quote, so a reload does not overwrite them. Empty posted values are ignored.
     *
     * @return array{email: string, firstName: string, middleName: string, lastName: string, gender: string}
     */
    public function getCustomerDetails(): array
    {
        $quote = $this->quoteSession->getQuote();
        $billingAddress = $quote->getBillingAddress();

        $details = [
            'email'      => $this->getEmail($quote),
            'firstName'  => (string)$billingAddress->getFirstname(),
            'middleName' => (string)$billingAddress->getMiddlename(),
            'lastName'   => (string)$billingAddress->getLastname(),
            'gender'     => $this->getGenderFromPrefix((string)$billingAddress->getPrefix()),
        ];

        return array_merge($details, $this->getPostedDetails());
    }

    /**
     * Get the order email, falling back to the billing address and the customer account
     *
     * @param Quote $quote
     *
     * @return string
     */
    private function getEmail(Quote $quote): string
    {
        $email = (string)$quote->getData('customer_email');
        if ($email !== '') {
            return $email;
        }

        $email = (string)$quote->getBillingAddress()->getEmail();
        if ($email !== '') {
            return $email;
        }

        $customerId = (int)$quote->getData('customer_id');
        if ($customerId <= 0) {
            return '';
        }

        try {
            return (string)$this->customerRepository->getById($customerId)->getEmail();
        } catch (LocalizedException $exception) {
            return '';
        }
    }

    /**
     * Derive the salutation from the billing address prefix
     *
     * @param string $prefix
     *
     * @return string Empty when there is no prefix, so the field keeps its default option
     */
    private function getGenderFromPrefix(string $prefix): string
    {
        $prefix = strtolower(trim($prefix));
        if ($prefix === '') {
            return '';
        }

        return in_array($prefix, self::FEMALE_PREFIXES, true) ? self::GENDER_FEMALE : self::GENDER_MALE;
    }

    /**
     * Get the non-empty PayPerEmail values posted with the current request
     *
     * @return array<string, string>
     */
    private function getPostedDetails(): array
    {
        $payment = $this->request->getParam('payment');
        if (!is_array($payment) || ($payment['method'] ?? null) !== PayPerEmail::PAYMENT_METHOD_CODE) {
            return [];
        }

        $posted = [];
        foreach (self::POSTED_FIELDS as $field => $key) {
            $value = isset($payment[$field]) && is_scalar($payment[$field]) ? trim((string)$payment[$field]) : '';
            if ($value !== '') {
                $posted[$key] = $value;
            }
        }

        return $posted;
    }
}
