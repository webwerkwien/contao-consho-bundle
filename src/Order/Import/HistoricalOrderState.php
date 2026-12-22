<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Import;

/**
 * How an imported order ended in the old system. One that is still open there
 * is not imported.
 */
enum HistoricalOrderState: string
{
    // Paid and, where there was anything to ship, shipped: a payment and a
    // reported delivery are written, so nothing shows as open.
    case Completed = 'completed';

    // Cancelled: cancelledAt, nothing else.
    case Cancelled = 'cancelled';
}
