<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

/**
 * Why a shipment reported from outside was refused (ExternalShipment). The
 * values are part of the interface.
 */
enum ExternalShipmentRefusal: string
{
    case UnknownOrder = 'unknownOrder';

    case Cancelled = 'cancelled';

    case Anonymized = 'anonymized';

    /** The order's status locks changes or completes the order. */
    case StatusHeld = 'statusHeld';

    /** Declared, and not decided yet: the customer may have left the contract. */
    case WithdrawalOpen = 'withdrawalOpen';

    /** The payment method is paid before the goods go out, and it is not. */
    case Unpaid = 'unpaid';

    /** Nothing asked for, or nothing left that goes into a parcel. */
    case NothingToShip = 'nothingToShip';

    /** A line that is no physical good, or not of this order. */
    case NotGoods = 'notGoods';

    case InvalidQuantity = 'invalidQuantity';

    /** More than is still open. */
    case TooMuch = 'tooMuch';

    /** Open, but already in a delivery prepared in the back end. */
    case Planned = 'planned';

    /** In the future, or before the order. */
    case InvalidDate = 'invalidDate';

    /** Carrier or tracking number: too long, or with an insert tag. */
    case InvalidText = 'invalidText';
}
