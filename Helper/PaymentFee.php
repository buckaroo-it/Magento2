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

namespace Buckaroo\Magento2\Helper;

use Buckaroo\Magento2\Helper\PaymentGroupTransaction;
use Buckaroo\Magento2\Model\Config\Source\Display\Type as DisplayType;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Buckaroo\Magento2\Model\ConfigProvider\Account as AccountConfigProvider;
use Buckaroo\Magento2\Model\ConfigProvider\BuckarooFee as BuckarooFeeConfigProvider;
use Buckaroo\Magento2\Model\ConfigProvider\Method\Factory as MethodConfigProviderFactory;
use Buckaroo\Magento2\Model\PartialPayment\PartialPaymentMethods;
use Buckaroo\Magento2\Model\ResourceModel\Giftcard\Collection as GiftcardCollection;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class PaymentFee extends AbstractHelper implements ResetAfterRequestInterface
{
    /** @var AccountConfigProvider */
    protected $configProviderAccount;

    /** @var BuckarooFeeConfigProvider */
    protected $configProviderBuckarooFee;

    /** @var MethodConfigProviderFactory */
    protected $configProviderMethodFactory;

    /** @var bool|float */
    public $buckarooFee = false;

    /** @var bool|float */
    public $buckarooFeeTax = false;

    /** @var PaymentGroupTransaction */
    protected $groupTransaction;

    /** @var GiftcardCollection */
    protected $giftcardCollection;

    /**
     * @var PartialPaymentMethods|null
     */
    private $partialPaymentMethods;

    /**
     * @param Context                     $context
     * @param AccountConfigProvider       $configProviderAccount
     * @param BuckarooFeeConfigProvider   $configProviderBuckarooFee
     * @param MethodConfigProviderFactory $configProviderMethodFactory
     * @param PaymentGroupTransaction     $groupTransaction
     * @param GiftcardCollection          $giftcardCollection
     */
    public function __construct(
        Context $context,
        AccountConfigProvider $configProviderAccount,
        BuckarooFeeConfigProvider $configProviderBuckarooFee,
        MethodConfigProviderFactory $configProviderMethodFactory,
        PaymentGroupTransaction $groupTransaction,
        GiftcardCollection $giftcardCollection
    ) {
        parent::__construct($context);
        $this->configProviderAccount = $configProviderAccount;
        $this->configProviderBuckarooFee = $configProviderBuckarooFee;
        $this->configProviderMethodFactory = $configProviderMethodFactory;
        $this->groupTransaction = $groupTransaction;
        $this->giftcardCollection = $giftcardCollection;
    }

    /**
     * Retrieve totals array based on the data object.
     *
     * @param DataObject $dataObject
     *
     * @return array
     */
    public function getTotals($dataObject)
    {
        $totals = [];
        $store = $this->getStoreFromDataObject($dataObject);

        $displayType = $this->configProviderBuckarooFee->getSalesDisplayType($store);

        $label = $this->getBuckarooPaymentFeeLabel();
        $fee = $dataObject->getBuckarooFee();
        $feeTaxAmount = $dataObject->getBuckarooFeeTaxAmount();
        $baseFee = $dataObject->getBaseBuckarooFee();
        $baseFeeTaxAmount = $dataObject->getBuckarooFeeBaseTaxAmount();

        // Add the fee total line(s) depending on the configured display type
        if ($this->isFeeDisplayTypeExcludingTax($displayType)) {
            $this->addTotalToTotals(
                $totals,
                'buckaroo_fee',
                $fee,
                $baseFee,
                $label . __(' (Excl. Tax)')
            );
        }
        if ($this->isFeeDisplayTypeIncludingTax($displayType)) {
            $this->addTotalToTotals(
                $totals,
                'buckaroo_fee_incl',
                $fee + $feeTaxAmount,
                $baseFee + $baseFeeTaxAmount,
                $label . __(' (Incl. Tax)')
            );
        }

        $this->addAlreadyPayedTotals($dataObject, $totals);

        $this->buckarooFee = $fee;
        $this->buckarooFeeTax = $feeTaxAmount;

        return $totals;
    }

    /**
     * Extract the store from the data object.
     *
     * @param DataObject $dataObject
     *
     * @return StoreInterface|null
     */
    protected function getStoreFromDataObject($dataObject)
    {
        if ($dataObject instanceof Order) {
            return $dataObject->getStore();
        } elseif ($dataObject instanceof Invoice || $dataObject instanceof Creditmemo) {
            return $dataObject->getOrder()->getStore();
        }

        return null;
    }

    /**
     * Determine if the fee is shown including tax ("Including Tax" or "Both").
     *
     * @param mixed $displayType
     *
     * @return bool
     */
    protected function isFeeDisplayTypeIncludingTax($displayType)
    {
        return in_array(
            (int)$displayType,
            [DisplayType::DISPLAY_TYPE_INCLUDING_TAX, DisplayType::DISPLAY_TYPE_BOTH],
            true
        );
    }

    /**
     * Determine if the fee is shown excluding tax ("Excluding Tax", "Both", or no valid setting).
     *
     * @param mixed $displayType
     *
     * @return bool
     */
    protected function isFeeDisplayTypeExcludingTax($displayType)
    {
        return (int)$displayType !== DisplayType::DISPLAY_TYPE_INCLUDING_TAX;
    }

    /**
     * Add already paid totals to the totals array.
     *
     * @param DataObject $dataObject
     * @param array      $totals
     *
     * @return void
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    public function addAlreadyPayedTotals($dataObject, array &$totals)
    {
        $orderId = $this->getOrderIncrementId($dataObject);
        $alreadyPayed = $this->groupTransaction->getAlreadyPaid($orderId);

        // For orders (not creditmemos), if there's an already paid amount, adjust totals accordingly
        if (!$dataObject instanceof Creditmemo && $alreadyPayed > 0) {
            // Remove the fee line if previously added
            unset($totals['buckaroo_fee']);

            // Break down each payment method instead of showing one combined line
            $items = $this->groupTransaction->getGroupTransactionItems($orderId);

            if (!empty($items)) {
                foreach ($items as $item) {
                    $servicecode = $item['servicecode'];
                    $amount = (float)$item['amount'];

                    // A giftcard or voucher has its own label; other methods (ideal, alipay, ...) their code
                    $label = __(
                        'Paid with %1',
                        $this->getPartialPaymentMethods()->getLabel($servicecode) ?? ucfirst($servicecode)
                    );

                    $this->addTotalToTotals(
                        $totals,
                        'buckaroo_already_paid_' . $item['transaction_id'],
                        $amount,
                        $this->toBaseCurrencyAmount($dataObject, $amount),
                        $label
                    );
                }
            } else {
                // Fallback to old behavior if no items found
                $this->addTotalToTotals(
                    $totals,
                    'buckaroo_already_paid',
                    $alreadyPayed,
                    $this->toBaseCurrencyAmount($dataObject, (float)$alreadyPayed),
                    __('Paid with Giftcard / Voucher')
                );
            }
            return;
        }

        // Handling creditmemo cases
        if ($orderId !== null && $alreadyPayed > 0) {
            $requestParams = $this->_request->getParams();
            $items = $this->groupTransaction->getGroupTransactionItems($orderId);
            // Posted amounts per transaction id: several vouchers (or the same giftcard brand twice)
            // share one service code, so the service code cannot tell their amounts apart
            $postedAmounts = [];

            if (isset($requestParams['creditmemo']['buckaroo_already_paid'])) {
                foreach ($requestParams['creditmemo']['buckaroo_already_paid'] as $giftcardKey => $value) {
                    $transaction = explode('|', (string)$giftcardKey);
                    $postedAmounts[$transaction[0]] = $value;
                }
            }

            foreach ($items as $giftcard) {
                // Every giftcard and voucher gets a row: the refund service refunds the posted rows
                $partialPayment = $this->getPartialPaymentMethods()->find($giftcard['servicecode']);
                if ($partialPayment === null) {
                    continue;
                }

                // A voucher has no giftcard row. It can be refunded in parts (the automatic refund
                // does), so the row offers what is left on it, like a partially refundable giftcard.
                $foundGiftcard = $this->giftcardCollection->getItemByColumnValue(
                    'servicecode',
                    $giftcard['servicecode']
                ) ?? ['servicecode' => $partialPayment['code'], 'is_partial_refundable' => true];

                $label = __('Paid with %1', $partialPayment['label']);
                $transactionId = (string)$giftcard['transaction_id'];

                $refundedAlreadyPaidSaved = $giftcard->getRefundedAmount() ?? 0.0;
                $amountValue = (float)$giftcard['amount'];
                $amountBaseValue = $amountValue;

                // Handle partially refundable giftcards
                if (!empty($foundGiftcard['is_partial_refundable'])) {
                    $residual = $amountValue - (float)$refundedAlreadyPaidSaved;

                    if (array_key_exists($transactionId, $postedAmounts) &&
                        (float)$postedAmounts[$transactionId] <= $residual
                    ) {
                        $amountValue = (float)$postedAmounts[$transactionId];
                        $amountBaseValue = $amountValue;
                    } else {
                        $amountValue = $residual;
                        $amountBaseValue = $residual;
                    }
                } else {
                    // Non-partially refundable logic
                    if ((float)$refundedAlreadyPaidSaved === $amountValue) {
                        $amountValue = 0;
                        $amountBaseValue = 0;
                    } elseif (is_array($foundGiftcard) &&
                        array_key_exists($transactionId, $postedAmounts) &&
                        empty((float)$postedAmounts[$transactionId])
                    ) {
                        $amountValue = 0;
                        $amountBaseValue = 0;
                    }
                }

                $this->addTotalToTotals(
                    $totals,
                    'buckaroo_already_paid',
                    -$amountValue,
                    -$amountBaseValue,
                    $label,
                    'buckaroo_already_paid',
                    $giftcard['transaction_id'] . '|' . $giftcard['servicecode'] . '|' . $giftcard['amount']
                );
            }
        }
    }

    /**
     * Express a group transaction amount, which is in the order currency, in the base currency.
     *
     * @param mixed $dataObject Order, Invoice or Creditmemo
     * @param float $amount
     *
     * @return float
     */
    protected function toBaseCurrencyAmount($dataObject, float $amount): float
    {
        $order = $dataObject instanceof Order ? $dataObject : null;
        if ($dataObject instanceof Invoice || $dataObject instanceof Creditmemo) {
            $order = $dataObject->getOrder();
        }

        if (!$order instanceof Order
            || $order->getBaseCurrencyCode() === $order->getOrderCurrencyCode()
        ) {
            return $amount;
        }

        $rate = (float)$order->getBaseToOrderRate();

        return $rate > 0 ? round($amount / $rate, 2) : $amount;
    }

    /**
     * Get order increment ID from a data object (Order/Invoice/Creditmemo).
     *
     * @param mixed $dataObject
     *
     * @return string|null
     */
    public function getOrderIncrementId($dataObject)
    {
        if ($dataObject instanceof Order) {
            return $dataObject->getIncrementId();
        }
        if ($dataObject instanceof Invoice || $dataObject instanceof Creditmemo) {
            return $dataObject->getOrder()->getIncrementId();
        }
        return null;
    }

    /**
     * Get the Buckaroo fee amount.
     *
     * @return mixed
     */
    public function getBuckarooFee()
    {
        return $this->buckarooFee;
    }

    /**
     * Get the Buckaroo fee tax amount.
     *
     * @return mixed
     */
    public function getBuckarooFeeTax()
    {
        return $this->buckarooFeeTax;
    }

    /**
     * Retrieve the correct label for the Buckaroo payment fee.
     *
     * @return string
     */
    public function getBuckarooPaymentFeeLabel()
    {
        return __('Payment Fee');
    }

    /**
     * Extract the payment method code from order, invoice, creditmemo, or direct string.
     *
     * @param mixed $dataObject
     *
     * @return string|false
     */
    protected function extractPaymentMethodFromDataObject($dataObject)
    {
        if ($dataObject instanceof Order) {
            return $dataObject->getPayment()->getMethod();
        } elseif ($dataObject instanceof Invoice || $dataObject instanceof Creditmemo) {
            return $dataObject->getOrder()->getPayment()->getMethod();
        } elseif (is_string($dataObject)) {
            return $dataObject;
        }

        return false;
    }

    /**
     * Add a total entry to the totals array.
     *
     * @param array       $totals
     * @param string      $code
     * @param float       $value
     * @param float       $baseValue
     * @param string      $label
     * @param string|bool $blockName
     * @param string|bool $transactionId
     * @param array       $extraInfo
     *
     * @return void
     */
    protected function addTotalToTotals(
        array &$totals,
        $code,
        $value,
        $baseValue,
        $label,
        $blockName = false,
        $transactionId = false,
        array $extraInfo = []
    ) {
        // Only add totals if values are non-zero
        if ($value == 0 && $baseValue == 0) {
            return;
        }

        $total = [
            'code'       => $code,
            'value'      => $value,
            'base_value' => $baseValue,
            'label'      => $label,
            'extra_info' => $extraInfo
        ];

        if ($blockName) {
            $total['block_name'] = $blockName;
        }
        if ($transactionId) {
            $total['transaction_id'] = $transactionId;
        }

        $totals[] = $total;
    }

    /**
     * Giftcards and the voucher, built from the giftcard collection this helper already has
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

    /**
     * Forget the previous request's data (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->buckarooFee = false;
        $this->buckarooFeeTax = false;
    }
}
