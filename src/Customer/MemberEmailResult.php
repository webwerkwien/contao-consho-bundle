<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

/**
 * What came of a changed address (MemberEmailUpdate). The values are part of
 * the interface.
 */
enum MemberEmailResult: string
{
    case Changed = 'changed';

    /**
     * Changed, but the customer goes on signing in with the old address: the
     * new one is too long for a username, or another account's username.
     */
    case UsernameKept = 'usernameKept';

    case Unchanged = 'unchanged';

    case Invalid = 'invalid';

    /** Another account has this address. */
    case Taken = 'taken';

    case UnknownMember = 'unknownMember';
}
