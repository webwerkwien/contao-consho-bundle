<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

/**
 * The article an operator names by its SKU, and whether it may be bought in
 * that quantity — the same questions "add to basket" asks.
 */
interface ManualOrderArticlesInterface
{
    /**
     * @return array{id: int, quantity: string} the article and the quantity brought onto its steps
     *
     * @throws ManualOrderRefused
     */
    public function resolve(int $shopId, string $sku, string $quantity, string $language, string $fallback, int $now): array;
}
