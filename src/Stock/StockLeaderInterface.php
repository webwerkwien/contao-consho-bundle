<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

/**
 * Who keeps the stock: the shop, or another system (block RA). One answer for
 * the whole installation, because the stock is one row per article over all
 * shops.
 *
 * Where another system keeps it, what the operator would otherwise do in both
 * is refused in the shop: booking by hand and the receipt of a purchase list.
 * What the shop itself causes — purchase, cancellation, return, replacement —
 * keeps booking; the other system learns of it from the change log.
 *
 * An extension replaces the core's answer by pointing the alias at its own
 * service (config/services.yaml).
 */
interface StockLeaderInterface
{
    /**
     * @return string|null the name of the other system, or null: the shop keeps the stock
     */
    public function ledBy(): string|null;
}
