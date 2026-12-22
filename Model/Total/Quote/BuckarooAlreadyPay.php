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

namespace Buckaroo\Magento2\Model\Total\Quote;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection;
use Magento\Framework\Phrase;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use Buckaroo\Magento2\Model\PartialPayment\PartialPaymentMethods;

class BuckarooAlreadyPay extends AbstractTotal
{
    /**
     * @var PriceCurrencyInterface
     */
    protected $priceCurrency;

    /**
     * @var PaymentGroupTransaction
     */
    protected $groupTransaction;

    /**
     * @var Collection
     */
    protected $giftcardCollection;

    /**
     * @var PartialPaymentMethods|null
     */
    private $partialPaymentMethods;

    /**
     * Constructor
     *
     * @param PriceCurrencyInterface  $priceCurrency
     * @param PaymentGroupTransaction $groupTransaction
     * @param Collection              $giftcardCollection
     */
    public function __construct(
        PriceCurrencyInterface $priceCurrency,
        PaymentGroupTransaction $groupTransaction,
        Collection $giftcardCollection
    ) {
        $this->setCode('buckaroo_already_paid');
        $this->priceCurrency      = $priceCurrency;
        $this->groupTransaction   = $groupTransaction;
        $this->giftcardCollection = $giftcardCollection;
    }

    /**
     * Clear the request state and keep the collector code (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        parent::_resetState();
        $this->setCode('buckaroo_already_paid');
    }

    /**
     * Add buckaroo fee information to address
     *
     * @param Quote $quote
     * @param Total $total
     *
     * @return array
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function fetch(Quote $quote, Total $total)
    {
        $orderId = $quote->getReservedOrderId();

        $customTitle = [];
        $alreadyPaid = 0;

        if ($orderId) {
            try {
                $items = $this->groupTransaction->getGroupTransactionItemsNotRefunded($orderId, (int)$quote->getId());

                foreach ($items as $giftcard) {
                    $label = $this->getPartialPaymentMethods()->getLabel($giftcard['servicecode']);

                    if ($label !== null) {
                        $customTitle[] = [
                            'label'          => __('Paid with') . ' ' . $label,
                            'amount'         => -$giftcard['amount'],
                            'servicecode'    => $giftcard['servicecode'],
                            'serviceamount'  => $giftcard['amount'],
                            'transaction_id' => $giftcard['transaction_id'],
                        ];
                    }
                }

                $alreadyPaid = $this->groupTransaction->getAlreadyPaid($orderId, (int)$quote->getId());

                // Fallback: If no group transactions exist, check if this is a single giftcard payment
                if (empty($customTitle)) {
                    $singleGiftcardInfo = $this->getSingleGiftcardPaymentInfo($quote);
                    if ($singleGiftcardInfo) {
                        $customTitle[] = $singleGiftcardInfo;
                        $alreadyPaid = $singleGiftcardInfo['serviceamount'];
                    }
                }
            } catch (\Exception $e) {
                // Silently ignore errors when fetching group transaction info
                // This prevents breaking checkout if data is unavailable
                unset($e);
            }
        }

        return [
            'code'  => $this->getCode(),
            'title' => $customTitle ? __(json_encode($customTitle)) : $this->getLabel(),
            'value' => $alreadyPaid,
        ];
    }

    /**
     * Get single giftcard payment info for quotes that don't have group transactions yet
     *
     * @param Quote $quote
     * @return array|null
     */
    private function getSingleGiftcardPaymentInfo(Quote $quote): ?array
    {
        $payment = $quote->getPayment();
        if (!$payment) {
            return null;
        }

        // Check if payment method is giftcards
        if ($payment->getMethod() !== 'buckaroo_magento2_giftcards') {
            return null;
        }

        // Try to get info from additional_information (set during checkout)
        $rawDetailsInfo = $payment->getAdditionalInformation('raw_details_info');
        if (!is_array($rawDetailsInfo) || empty($rawDetailsInfo)) {
            return null;
        }

        $firstTransaction = reset($rawDetailsInfo);
        $servicecode = $firstTransaction['brq_transaction_method'] ?? null;
        $amount = $firstTransaction['brq_amount'] ?? null;

        if (!$servicecode || !$amount) {
            return null;
        }

        $label = $this->getPartialPaymentMethods()->getLabel($servicecode)
            ?? ucfirst($servicecode) . ' Giftcard';

        return [
            'label'          => __('Paid with') . ' ' . $label,
            'amount'         => -(float)$amount,
            'servicecode'    => $servicecode,
            'serviceamount'  => (float)$amount,
            'transaction_id' => $firstTransaction['brq_transactions'] ?? null,
        ];
    }

    /**
     * Get Buckaroo label
     *
     * @return Phrase
     */
    public function getLabel()
    {
        return __('Paid with Giftcard');
    }

    /**
     * Giftcards and the voucher, built from the giftcard collection this class already has
     *
     * @return PartialPaymentMethods
     */
    private function getPartialPaymentMethods(): PartialPaymentMethods
    {
        if ($this->partialPaymentMethods === null) {
            $this->partialPaymentMethods = new PartialPaymentMethods($this->giftcardCollection);
        }

        return $this->partialPaymentMethods;
    }
}
