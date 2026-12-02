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

namespace Buckaroo\Magento2\Controller\Mrcash;

use Buckaroo\Magento2\Model\ConfigProvider\Method\Mrcash;
use Buckaroo\Magento2\Model\Method\BuckarooAdapter;
use Buckaroo\Magento2\Observer\DataAssignObserver;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\View\Result\PageFactory;

/**
 * Store page showing the Bancontact QR code of the order the shopper just placed
 */
class Pay extends Action implements HttpPostActionInterface
{
    /**
     * @var PageFactory
     */
    protected $resultPageFactory;

    /**
     * @var FormKeyValidator
     */
    protected $formKeyValidator;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @param Context               $context
     * @param PageFactory           $resultPageFactory
     * @param FormKeyValidator      $formKeyValidator
     * @param CheckoutSession|null  $checkoutSession
     */
    public function __construct(
        Context $context,
        PageFactory $resultPageFactory,
        FormKeyValidator $formKeyValidator,
        ?CheckoutSession $checkoutSession = null
    ) {
        parent::__construct($context);
        $this->resultPageFactory = $resultPageFactory;
        $this->formKeyValidator = $formKeyValidator;
        $this->checkoutSession = $checkoutSession ?? ObjectManager::getInstance()->get(CheckoutSession::class);
    }

    /**
     * Show the QR code page
     *
     * @return \Magento\Framework\View\Result\Page|void
     */
    public function execute()
    {
        if (!$this->canShowPage()) {
            $this->_forward('noRoute');
            return;
        }

        return $this->resultPageFactory->create();
    }

    /**
     * The page is only shown for the Bancontact QR order this session just placed
     *
     * It needs a POST with a valid form key, and the posted transaction key has to be the one of
     * the session's last order, paid with Bancontact in QR mode.
     *
     * @return bool
     */
    protected function canShowPage(): bool
    {
        if (!$this->formKeyValidator->validate($this->getRequest())) {
            return false;
        }

        $transactionKey = (string)$this->getRequest()->getParam('Key', '');
        if ($transactionKey === '') {
            return false;
        }

        $order = $this->checkoutSession->getLastRealOrder();
        $payment = $order ? $order->getPayment() : null;
        if (!$payment || $payment->getMethod() !== Mrcash::CODE) {
            return false;
        }

        if ($payment->getAdditionalInformation(DataAssignObserver::CLIENT_SIDE_MODE)
            !== Mrcash::CHECKOUT_MODE_QR_CODE
        ) {
            return false;
        }

        $orderTransactionKey = (string)$payment->getAdditionalInformation(
            BuckarooAdapter::BUCKAROO_ORIGINAL_TRANSACTION_KEY_KEY
        );

        return $orderTransactionKey !== '' && hash_equals($orderTransactionKey, $transactionKey);
    }
}
