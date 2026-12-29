<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

/**
 * What the change log speaks about. A line, a payment or a delivery is not an
 * object of its own: it changes its order (ChangeOwner).
 */
enum ChangedObject: string
{
    case Order = 'order';
    case Product = 'product';
    case Stock = 'stock';
}
