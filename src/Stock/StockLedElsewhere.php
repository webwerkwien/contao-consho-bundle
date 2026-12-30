<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

/**
 * A booking by hand while another system keeps the stock
 * (StockLeaderInterface).
 */
final class StockLedElsewhere extends \InvalidArgumentException
{
    public function __construct(public readonly string $ledBy)
    {
        parent::__construct(\sprintf('The stock is kept by "%s": change it there, not in the shop.', $ledBy));
    }
}
