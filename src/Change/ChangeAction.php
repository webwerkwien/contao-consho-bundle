<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

enum ChangeAction: string
{
    case Change = 'change';

    /** The object itself is gone. A deleted child row is a change of its owner. */
    case Delete = 'delete';
}
