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

namespace Buckaroo\Magento2\Model\Config\Backend;

use Magento\Framework\Phrase;

/**
 * Backend model for the Bancontact "Hosted Fields" setting.
 *
 * Rejects saving it as Yes while the Bancontact Hosted Fields Client ID or Client Secret is empty for the scope
 * being saved. Reads the Bancontact settings through the BancontactHostedFieldsScopeConfig virtual type (di.xml).
 */
class BancontactHostedFieldsActive extends HostedFieldsActive
{
    /**
     * @inheritdoc
     */
    protected function getMissingCredentialsMessage(): Phrase
    {
        return __('Enter the Buckaroo Hosted Fields Client ID and Client Secret before enabling Hosted Fields for Bancontact.');
    }
}
