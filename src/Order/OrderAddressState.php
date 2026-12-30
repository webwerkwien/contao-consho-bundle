<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

/**
 * What decides whether the addresses of an order can still be corrected
 * (OrderAddressLock).
 */
final class OrderAddressState
{
    /**
     * @param bool        $complete nothing is left to ship
     * @param bool        $noParcel something is left, but nothing that goes into a parcel
     * @param string|null $held     the title of the status that locks changes or completes the order
     */
    public function __construct(
        public readonly bool $invoiced,
        public readonly bool $delivered,
        public readonly bool $complete,
        public readonly bool $noParcel,
        public readonly string|null $held,
        public readonly bool $anonymized,
        public readonly bool $erasureRequested,
    ) {
    }
}
