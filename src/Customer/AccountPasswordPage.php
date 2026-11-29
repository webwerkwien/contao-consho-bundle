<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Doctrine\DBAL\Connection;

/**
 * The "Lost password" page a start point names (K1-2), if a customer can use
 * it: below that very start point, every page on the way published and in
 * its start/stop window, none of them protected (StartPointPage).
 *
 * Below the start point because the activation takes the customer group from
 * the start point of the page the password is set on (AccountFromOrder-
 * Activation): a page of another shop would put the account into that shop's
 * group. Published and unprotected because the link in the mail must open
 * the form for someone who is not signed in.
 *
 * Whether Contao's module sits on the page is not checked: modules sit in
 * layouts, elements and insert tags, and a guess would be wrong more often
 * than it helped (as with the registration, CustomerAccessIssueSource).
 */
final class AccountPasswordPage
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function of(int $rootId): int|null
    {
        // The walk up the tree is shared with the login page (StartPointPage).
        return (new StartPointPage($this->connection))->reachable($rootId, 'consho_passwordPage');
    }
}
