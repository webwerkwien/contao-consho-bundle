<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

/**
 * Why a field of an order's customer or addresses cannot be written from
 * outside (OrderAddressLock). The values are part of the interface.
 */
enum OrderAddressRefusal: string
{
    /** E-mail and countries, and everything that is no address. */
    case FieldFixed = 'fieldFixed';

    case Invoiced = 'invoiced';

    case Delivered = 'delivered';

    /** Nothing left that goes into a parcel. */
    case NoParcel = 'noParcel';

    /** The order's status locks changes or completes the order. */
    case StatusHeld = 'statusHeld';

    case Anonymized = 'anonymized';

    case ErasureRequested = 'erasureRequested';

    /** Too long, more than one line, or an insert tag (OutsideText). */
    case InvalidText = 'invalidText';
}
