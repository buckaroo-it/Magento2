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

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request\Articles;

use Buckaroo\Magento2\Gateway\Request\Articles\ArticleTotalRegistry;
use PHPUnit\Framework\TestCase;

class ArticleTotalRegistryTest extends TestCase
{
    public function testResetStateForgetsTheTotalsOfThePreviousRequest(): void
    {
        $registry = new ArticleTotalRegistry();
        $registry->set(ArticleTotalRegistry::CONTEXT_ORDER, '100000001', 42.5);
        $this->assertSame(42.5, $registry->get(ArticleTotalRegistry::CONTEXT_ORDER, '100000001'));

        $registry->_resetState();

        $this->assertNull($registry->get(ArticleTotalRegistry::CONTEXT_ORDER, '100000001'));
    }
}
