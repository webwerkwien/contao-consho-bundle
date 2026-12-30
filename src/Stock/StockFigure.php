<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

/**
 * A stock and the movement it stands at: the two belong together. Whoever
 * counts names the movement, and what was sold since is taken into account
 * (ExternalStock::counted()).
 */
final class StockFigure
{
    /**
     * @param string $quantity four decimals, below zero where the article sells without stock
     * @param int    $movement the article's latest movement, 0 when there is none yet
     */
    public function __construct(
        public readonly string $quantity,
        public readonly int $movement,
    ) {
    }
}
