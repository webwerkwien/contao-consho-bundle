<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

/** The core on its own: the stock is kept here. */
final class ShopLeadsStock implements StockLeaderInterface
{
    public function ledBy(): string|null
    {
        return null;
    }
}
