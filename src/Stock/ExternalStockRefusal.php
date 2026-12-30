<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

/**
 * Why a booking from outside was refused (ExternalStock). The values are part
 * of the interface.
 */
enum ExternalStockRefusal: string
{
    /** Not tracked, a main product with variants, a key pool, unknown. */
    case NoStock = 'noStock';

    /** More than four decimals, out of range, or a count below zero. */
    case InvalidQuantity = 'invalidQuantity';

    /** The movement a count refers to is not one of this article. */
    case UnknownMovement = 'unknownMovement';
}
