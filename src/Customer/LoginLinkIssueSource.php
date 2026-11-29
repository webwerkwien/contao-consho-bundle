<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationIssue;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationIssueSource;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionOffers;

/**
 * A shop in which a visitor needs an account to buy, whose published start
 * points name no login page a guest can open (`consho_loginPage`, Start-
 * PointPage: below the start point, published and in its window on the whole
 * way, not protected) — one note per shop, naming the start points.
 *
 * An account is needed when guest checkout is off, or for a product whose
 * plans are all limited to customer groups (SubscriptionOffers::closedTo()).
 * The product page and the checkout then say so, and link the login page with
 * the way back — without one they say so and link nothing.
 *
 * A note, not a warning: nothing fails, and the login may well be reachable
 * from the navigation. The 401 page is no substitute: Contao shows it only
 * for a protected page, and these pages are not protected.
 */
final class LoginLinkIssueSource implements ConfigurationIssueSource
{
    private bool|null $rulesLimited = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SubscriptionOffers $offers,
        private readonly StartPointPage $startPointPages,
    ) {
    }

    public function issues(): array
    {
        // Rules change between checks; a worker may run several.
        $this->rulesLimited = null;

        $rows = $this->connection->fetchAllAssociative(
            "SELECT root.id, root.title, s.id AS shop, s.title AS shopTitle, s.guestCheckout
               FROM tl_page root
               JOIN tl_consho_shop s ON s.id = root.consho_shop
              WHERE root.type IN ('root', 'rootfallback')
                AND root.published = 1
              ORDER BY s.id, root.id",
        );

        $byShop = [];

        foreach ($rows as $row) {
            // The same test as the link (ShopPageUrls::loginOfPage()).
            if (null !== $this->startPointPages->reachable((int) $row['id'], 'consho_loginPage')) {
                continue;
            }

            $shopId = (int) $row['shop'];

            // Asked once per shop; null marks a shop that needs no login.
            if (!\array_key_exists($shopId, $byShop)) {
                if ((bool) $row['guestCheckout'] && !$this->closedToGuests($shopId)) {
                    $byShop[$shopId] = null;

                    continue;
                }

                $byShop[$shopId] = ['title' => (string) $row['shopTitle'], 'roots' => []];
            }

            if (null !== $byShop[$shopId]) {
                $byShop[$shopId]['roots'][] = (string) $row['title'];
            }
        }

        $issues = [];

        foreach (array_filter($byShop) as $shopId => $shop) {
            $issues[] = new ConfigurationIssue(
                ConfigurationFinding::LoginLinkMissing,
                ['shop' => $shop['title'], 'roots' => implode(', ', $shop['roots'])],
                $shopId,
            );
        }

        return $issues;
    }

    /**
     * Whether a published main product of the shop is sold, but not to a
     * visitor who is not logged in — the same test as the product page.
     */
    private function closedToGuests(int $shopId): bool
    {
        /*
         * Two necessary conditions narrow the products before each is asked
         * the product page's own question, so a large catalogue does not cost
         * a query per product: without a rule limited to customer groups
         * nothing is closed, and a one-time sale is never closed.
         */
        if (!$this->rulesLimitedToGroups()) {
            return false;
        }

        $products = $this->connection->fetchFirstColumn(
            'SELECT p.id FROM tl_consho_product p
              WHERE p.pid = 0 AND p.published = 1 AND p.saleSubscription = 1 AND p.saleOnce = 0
                AND EXISTS (SELECT 1 FROM tl_consho_product_shop ps WHERE ps.pid = p.id AND ps.shop = ?)
              ORDER BY p.id',
            [$shopId],
        );

        foreach ($products as $productId) {
            if ($this->offers->closedTo((int) $productId, [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any subscription rule names customer groups. Asked once per
     * check; the rules are few, so they are read and deserialised here.
     */
    private function rulesLimitedToGroups(): bool
    {
        if (null === $this->rulesLimited) {
            $this->rulesLimited = false;

            foreach ($this->connection->fetchFirstColumn(\sprintf('SELECT %s FROM tl_consho_subscription_rule', $this->connection->quoteIdentifier('groups'))) as $groups) {
                if ([] !== array_filter(array_map('intval', StringUtil::deserialize($groups, true)))) {
                    $this->rulesLimited = true;

                    break;
                }
            }
        }

        return $this->rulesLimited;
    }
}
