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

namespace Buckaroo\Magento2\ViewModel;

use Buckaroo\Magento2\Model\ConfigProvider\Method\Applepay as ApplepayConfig;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Element\Block\ArgumentInterface;

/**
 * Decides whether a page needs Apple's Apple Pay JS SDK
 */
class ApplepaySdk implements ArgumentInterface
{
    public const SDK_URL = 'https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js';

    public const PAGE_CHECKOUT = 'Checkout';

    /**
     * @var ApplepayConfig
     */
    private $applepayConfig;

    /**
     * @param ApplepayConfig $applepayConfig
     */
    public function __construct(ApplepayConfig $applepayConfig)
    {
        $this->applepayConfig = $applepayConfig;
    }

    /**
     * Get the Apple Pay JS SDK URL
     *
     * @return string
     */
    public function getSdkUrl(): string
    {
        return self::SDK_URL;
    }

    /**
     * Check whether the SDK must be loaded on a page ('Product', 'Cart' or 'Checkout')
     *
     * The checkout needs it whenever Apple Pay is active (inline and redirect mode both check
     * ApplePaySession); the product and cart pages only when the express button is enabled there.
     *
     * @param string $page
     *
     * @return bool
     */
    public function shouldLoad(string $page): bool
    {
        try {
            if ($page === self::PAGE_CHECKOUT) {
                $status = $this->applepayConfig->getActive();
                return $status == 1 || $status == 2;
            }

            return $this->applepayConfig->isButtonEnabledForPage($page);
        } catch (NoSuchEntityException $exception) {
            return false;
        }
    }
}
