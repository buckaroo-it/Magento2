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
 * Backend model for the Bancontact Hosted Fields Client ID and Client Secret fields.
 *
 * Rejects saving a credential as empty on a scope that inherits Bancontact "Hosted Fields" = Yes. Reads the
 * Bancontact settings through the BancontactHostedFieldsScopeConfig virtual type (di.xml).
 */
class BancontactHostedFieldsCredential extends HostedFieldsCredential
{
    protected const ACTIVE_FIELD = 'hosted_fields';

    /**
     * @inheritdoc
     */
    protected function getMissingCredentialMessage(): Phrase
    {
        return __('Enter the Buckaroo Hosted Fields Client ID and Client Secret, or let them inherit from the parent scope, while Hosted Fields are enabled for Bancontact on this scope.');
    }
}
