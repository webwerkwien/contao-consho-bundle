<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

/**
 * The way into the shop for an order that did not come through the checkout.
 */
enum OrderOriginVia: string
{
    /** Taken by phone or e-mail and placed through the checkout's rules. */
    case Connect = 'connect';

    /** Brought over from a previous shop system, with its own figures. */
    case Import = 'import';
}
