<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationIssue;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationIssueSource;

/**
 * Accounts activated at once, and published start points of a shop that name
 * no page to close the account (`consho_closeAccountPage`) — one note per
 * shop, naming the start points.
 *
 * The confirmation of such a registration (RegistrationMail) links the page,
 * so someone registered by another, or no longer wanting the account, can
 * close it. Without it the mail names only the contact address.
 *
 * Which shop a registration module serves follows from the page it is shown
 * on, not from the module — so any module with "activate at once" makes every
 * shop's start points count. Set, present and published is asked, not
 * reachable: the page is for the signed-in customer and usually protected,
 * but an unpublished one leaves the link in the mail leading nowhere.
 */
final class CloseAccountPageIssueSource implements ConfigurationIssueSource
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function issues(): array
    {
        $atOnce = $this->connection->fetchOne("SELECT 1 FROM tl_module WHERE type = 'registration' AND consho_activateAtOnce = 1");

        if (false === $atOnce) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT root.id, root.title, s.id AS shop, s.title AS shopTitle
               FROM tl_page root
               JOIN tl_consho_shop s ON s.id = root.consho_shop
               LEFT JOIN tl_page target ON target.id = root.consho_closeAccountPage AND target.published = 1
              WHERE root.type IN ('root', 'rootfallback')
                AND root.published = 1
                AND target.id IS NULL
              ORDER BY s.id, root.id",
        );

        $byShop = [];

        foreach ($rows as $row) {
            $byShop[(int) $row['shop']]['shop'] = (string) $row['shopTitle'];
            $byShop[(int) $row['shop']]['roots'][] = (string) $row['title'];
        }

        $issues = [];

        foreach ($byShop as $shopId => $shop) {
            $issues[] = new ConfigurationIssue(
                ConfigurationFinding::CloseAccountPageMissing,
                ['shop' => $shop['shop'], 'roots' => implode(', ', $shop['roots'])],
                $shopId,
            );
        }

        return $issues;
    }
}
