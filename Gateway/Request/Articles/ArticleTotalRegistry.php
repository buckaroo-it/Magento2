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

namespace Buckaroo\Magento2\Gateway\Request\Articles;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Carries the assembled article total from the articles data builder to the amount data
 * builder within one gateway request.
 *
 * Totals are scoped by context so an authorize total can never be read as a capture total: a
 * capture request that sends no article lines (CreditcardCaptureRequest) must fall back to the
 * invoice total rather than pick up whatever was written earlier in the same process.
 */
class ArticleTotalRegistry implements ResetAfterRequestInterface
{
    /**
     * Article lines assembled for an order (authorize).
     */
    public const CONTEXT_ORDER = 'order';

    /**
     * Article lines assembled for an invoice (capture).
     */
    public const CONTEXT_INVOICE = 'invoice';

    /**
     * Article totals of the current request, keyed by context and order increment id.
     *
     * @var array<string, array<string, float>>
     */
    private array $totals = [];

    /**
     * Record the summed article lines for an order.
     *
     * @param string $context           One of the CONTEXT_* constants.
     * @param string $orderIncrementId
     * @param float  $total
     *
     * @return void
     */
    public function set(string $context, string $orderIncrementId, float $total): void
    {
        $this->totals[$context][$orderIncrementId] = round($total, 2);
    }

    /**
     * Article total for an order, or null when the articles were not built in this request.
     *
     * @param string $context           One of the CONTEXT_* constants.
     * @param string $orderIncrementId
     *
     * @return float|null
     */
    public function get(string $context, string $orderIncrementId): ?float
    {
        return $this->totals[$context][$orderIncrementId] ?? null;
    }

    /**
     * Sum the line totals of an assembled article list, plus shipping costs sent outside the lines.
     *
     * @param array $articles
     *
     * @return float
     */
    public function sumArticles(array $articles): float
    {
        $total = (float)($articles['shippingCosts'] ?? 0);

        foreach (($articles['articles'] ?? []) as $article) {
            if (!is_array($article)) {
                continue;
            }
            $total += (float)($article['price'] ?? 0) * (float)($article['quantity'] ?? 1);
        }

        return round($total, 2);
    }

    /**
     * Forget the totals of the previous request (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->totals = [];
    }
}
