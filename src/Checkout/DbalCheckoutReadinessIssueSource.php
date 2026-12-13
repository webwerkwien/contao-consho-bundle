<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Checkout;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationCheck;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationIssue;
use Webwerkwien\ContaoConshoBundle\Config\SetupIssueSource;
use Webwerkwien\ContaoConshoBundle\Shipping\DbalShippingMethodRepository;

/**
 * What has to be in place before a shop can take an order (11.2, 11.3).
 *
 * ── Why these are warnings and what they block ────────────────────────────
 *
 * All four block the CHECKOUT of the shop they belong to, and nothing else.
 * The catalogue still works, the basket still fills — the visitor is stopped
 * at the point where an order would be legally or technically impossible, and
 * they are stopped BEFORE typing an address rather than after.
 *
 * ── Only counting queries ─────────────────────────────────────────────────
 *
 * getSystemMessages() runs several times per back end page (block B, section
 * 10). Every query here answers a number or a short list of shop titles, never
 * a join across the catalogue. The one count over a shop's products
 * (shipsNothing()) runs only where a shipping finding would otherwise be
 * raised.
 *
 * ── What is deliberately NOT here ─────────────────────────────────────────
 *
 * The terms, withdrawal and privacy pages, the invoice sender and the number
 * ranges. They arrived with C-6 and live in DbalLegalReadinessIssueSource,
 * beside this one rather than inside it: this class asks whether the checkout
 * can RUN, that one whether it may. They block the same way and carry the same
 * tag, but they are cleared by different people.
 */
#[AutoconfigureTag('consho.checkout_readiness_source')]
final class DbalCheckoutReadinessIssueSource implements SetupIssueSource
{
    private bool $forSetup = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly ConfigurationCheck $check,
    ) {
    }

    public function issuesForSetup(): array
    {
        $copy = clone $this;
        $copy->forSetup = true;

        return $copy->issues();
    }

    public function issues(): array
    {
        return [
            ...$this->pageIssues(),
            ...$this->shopPageIssues(),
            ...$this->unreachableIssues(),
            ...$this->methodIssues(),
            ...$this->shopIssues(),
        ];
    }

    /**
     * Shop pages chosen at the start point that nobody can open: the page is
     * unpublished or outside its start/stop window. "Page missing" only asks
     * whether one is chosen, and the element findings only look at published
     * pages — a paused shop page slipped through both and the shop still
     * counted as selling.
     *
     * A page between it and the start point does not count: Contao opens a
     * page below an unpublished one as usual (PublishedFilter).
     *
     * The start point itself is left to liveRoot(): for the setup page an
     * unpublished start point is a shop in preparation, not a broken page.
     * Protection is not judged here; a protected order page has its own
     * finding, and a checkout for members only is a choice.
     *
     * One query per level of the tree, for all start points at once.
     *
     * @return list<ConfigurationIssue>
     */
    private function unreachableIssues(): array
    {
        $fields = [
            'consho_cartPage' => ConfigurationFinding::ShopPageUnreachable,
            'consho_checkoutPage' => ConfigurationFinding::ShopPageUnreachable,
            'consho_orderPage' => ConfigurationFinding::ShopPageUnreachable,
            // E-6 (V5): a note, as the page itself is one.
            'consho_shippingCostsPage' => ConfigurationFinding::ShippingCostsPageUnreachable,
        ];

        $roots = $this->connection->fetchAllAssociative(
            \sprintf('SELECT p.id, p.consho_shop AS shop, %s FROM tl_page p WHERE %s ORDER BY p.id', implode(', ', array_map(static fn (string $field): string => 'p.'.$field, array_keys($fields))), $this->liveRoot('p')),
            ['now' => $this->minute()],
        );

        /** @var list<array{root: int, shop: int, page: int, finding: ConfigurationFinding}> $targets */
        $targets = [];

        foreach ($roots as $root) {
            foreach ($fields as $field => $finding) {
                if ((int) ($root[$field] ?? 0) > 0) {
                    $targets[] = ['root' => (int) $root['id'], 'shop' => (int) $root['shop'], 'page' => (int) $root[$field], 'finding' => $finding];
                }
            }
        }

        if ([] === $targets) {
            return [];
        }

        $pages = $this->pagesUpTo(array_column($targets, 'page'));
        $now = (int) $this->minute();

        /** @var array<string, array{finding: ConfigurationFinding, shop: int, titles: list<string>}> $found */
        $found = [];

        foreach ($targets as $target) {
            if (!isset($pages[$target['page']]) || self::reachable($pages, $target['page'], $target['root'], $now)) {
                continue;
            }

            $key = $target['finding']->value.'/'.$target['shop'];
            $found[$key] ??= ['finding' => $target['finding'], 'shop' => $target['shop'], 'titles' => []];
            $title = (string) $pages[$target['page']]['title'];

            if (!\in_array($title, $found[$key]['titles'], true)) {
                $found[$key]['titles'][] = $title;
            }
        }

        $issues = [];

        foreach ($found as $entry) {
            $issues[] = new ConfigurationIssue(
                $entry['finding'],
                ['count' => (string) \count($entry['titles']), 'pages' => implode(', ', $entry['titles'])],
                $entry['shop'],
            );
        }

        return $issues;
    }

    /**
     * The pages and all their ancestors, up to the top of the tree.
     *
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function pagesUpTo(array $ids): array
    {
        $pages = [];
        $next = array_values(array_unique($ids));

        // A tree deeper than this is not a shop; it also ends a cycle.
        for ($level = 0; [] !== $next && $level < 32; ++$level) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, pid, title, published, start, stop FROM tl_page WHERE id IN (?)',
                [$next],
                [ArrayParameterType::INTEGER],
            );
            $next = [];

            foreach ($rows as $row) {
                $pages[(int) $row['id']] = $row;
                $parent = (int) $row['pid'];

                if ($parent > 0 && !isset($pages[$parent])) {
                    $next[] = $parent;
                }
            }

            $next = array_values(array_unique($next));
        }

        return $pages;
    }

    /**
     * Whether the page and the top of its tree are published and in their
     * window. The pages in between are not asked, as Contao does not ask them
     * either. The start point that names the page is left out (see
     * unreachableIssues()); a page in another site's tree is judged with that
     * site's start point.
     *
     * @param array<int, array<string, mixed>> $pages
     */
    private static function reachable(array $pages, int $id, int $root, int $now): bool
    {
        $target = $id;

        for ($steps = 0; $steps < 32; ++$steps) {
            if ($id < 1) {
                return true;
            }

            $page = $pages[$id] ?? null;

            if (null === $page) {
                return false;
            }

            if ($id !== $root && ($id === $target || (int) $page['pid'] < 1) && (empty($page['published'])
                || ('' !== (string) $page['start'] && (int) $page['start'] > $now)
                || ('' !== (string) $page['stop'] && (int) $page['stop'] <= $now))) {
                return false;
            }

            $id = (int) $page['pid'];
        }

        return false;
    }

    /**
     * Mail transport and home country (11.3). They used to be in
     * DbalConfigurationIssueSource — together with the whole tax diagnosis,
     * which then ran on every checkout call in the front end, one query per
     * tax class per shop. Here they cost a query that is there anyway.
     *
     * @return list<ConfigurationIssue>
     */
    private function shopIssues(): array
    {
        $issues = [];

        foreach ($this->connection->fetchAllAssociative('SELECT id, title, mailTransport, country FROM tl_consho_shop ORDER BY id') as $row) {
            $issues = [
                ...$issues,
                ...$this->check->mailTransport((int) $row['mailTransport'], (string) $row['title'], (int) $row['id']),
                ...$this->check->homeCountry((string) $row['country'], (string) $row['title'], (int) $row['id']),
            ];
        }

        return $issues;
    }

    /**
     * @return list<ConfigurationIssue>
     */
    private function pageIssues(): array
    {
        $issues = [];

        /*
         * A start point that names a shop but no checkout page. Read from the
         * root pages rather than from the shops: a shop with no start point at
         * all is a different situation, already reported as CurrencyMissing /
         * RootWithoutCurrency, and saying it twice trains people to skim.
         *
         * 🔴 PUBLISHED ONLY. In C-5, two unpublished start points of a shop had no
         * checkout page, so this finding fired, and through the readiness
         * check it BLOCKED THE CHECKOUT of a shop whose live start point was
         * set up correctly. An unpublished start point serves nobody — a
         * finding about it is noise, and a finding that stops a working shop
         * is worse than none.
         *
         * `start`/`stop` are in as well, for the same reason C-4 read
         * MemberGroupModel::findAllActive(): a page outside its window is as
         * unreachable as an unpublished one.
         *
         * The setup page asks for every start point (N1, issuesForSetup()):
         * there the finding blocks nothing, and a shop in preparation needs it.
         */
        $without = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT p.title, p.consho_shop AS shop
                 FROM tl_page p
                 WHERE %s
                   AND (p.consho_checkoutPage = 0 OR p.consho_checkoutPage IS NULL)
                 ORDER BY p.id',
                $this->liveRoot('p'),
            ),
            ['now' => $this->minute()],
        );

        /*
         * One finding PER SHOP, not one for all of them: the readiness check
         * blocks the shop a finding belongs to (11.2), so a finding that
         * covered three shops at once would block all three.
         */
        foreach ($this->byShop($without) as $shopId => $titles) {
            $issues[] = new ConfigurationIssue(
                ConfigurationFinding::CheckoutPageMissing,
                ['count' => (string) \count($titles), 'pages' => implode(', ', $titles)],
                $shopId,
            );
        }

        /*
         * A checkout page with no checkout element on it.
         *
         * ⚠️ TWO placements, not one. The obvious one is an element in an
         * article of that page. The other is an element nested in a CONTENT
         * element — an element group, an accordion — which carries
         * `ptable = 'tl_content'` and whose `pid` is the outer element. The
         * first version claimed to handle
         * "anything nested" while only joining tl_article: a shop with its
         * checkout inside an accordion would have been reported as empty and,
         * through the readiness check, BLOCKED.
         *
         * One level of nesting, not arbitrarily many. Deeper is possible and
         * rare, and a recursive query on every back end page is the more
         * expensive mistake — a finding that names one page too many is
         * cheaper than one that blocks a working shop, which is why the
         * sentence says where to look rather than promising completeness.
         */
        $pages = $this->connection->fetchAllAssociative(
            "SELECT target.title, root.consho_shop AS shop
             FROM tl_page root
             JOIN tl_page target ON target.id = root.consho_checkoutPage
             WHERE ".$this->liveRoot('root')."
               AND target.published = 1
               AND NOT EXISTS (
                   SELECT 1 FROM tl_content c
                   JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
                   WHERE a.pid = target.id AND c.type = 'consho_checkout'
                     AND ".self::visible('c', 'invisible = 0').'
                     AND '.self::visible('a', 'published = 1')."
               )
               AND NOT EXISTS (
                   SELECT 1 FROM tl_content nested
                   JOIN tl_content outer_element ON outer_element.id = nested.pid AND nested.ptable = 'tl_content'
                   JOIN tl_article a2 ON a2.id = outer_element.pid AND outer_element.ptable = 'tl_article'
                   WHERE a2.pid = target.id
                     AND nested.type = 'consho_checkout'
                     AND ".self::visible('nested', 'invisible = 0').'
                     AND '.self::visible('outer_element', 'invisible = 0').'
                     AND '.self::visible('a2', 'published = 1').'
               )
             ORDER BY target.id',
            ['now' => $this->minute()],
        );

        foreach ($this->byShop($pages) as $shopId => $titles) {
            $issues[] = new ConfigurationIssue(
                ConfigurationFinding::CheckoutElementMissing,
                ['count' => (string) \count($titles), 'pages' => implode(', ', $titles)],
                $shopId,
            );
        }

        return $issues;
    }

    /**
     * The other two shop pages: basket and order (11.3, first row).
     *
     * They arrived with C-6, which first put them in the legal source next
     * door, and moved here, where the checkout page
     * already lives: a missing page is a site that is not finished, not a shop
     * that may not sell.
     *
     * ⚠️ The basket page is checked for its ELEMENT as well — that is the half
     * of 11.3's first row ("oder Seite ohne passendes Element") that C-6
     * quietly dropped from its plan. A set but empty basket page leaves the
     * visitor staring at nothing after adding an article.
     *
     * The order page is checked for its element since C-10, which brought the
     * element (E5). Before that an empty page was all an
     * operator could honestly produce.
     *
     * @return list<ConfigurationIssue>
     */
    private function shopPageIssues(): array
    {
        $issues = [];

        foreach ([
            [ConfigurationFinding::CartPageMissing, 'consho_cartPage'],
            [ConfigurationFinding::OrderPageMissing, 'consho_orderPage'],
            // E-6 (V5): a note, and not in CheckoutReadiness::BLOCKING.
            [ConfigurationFinding::ShippingCostsPageMissing, 'consho_shippingCostsPage'],
        ] as [$finding, $field]) {
            $rows = $this->connection->fetchAllAssociative(
                \sprintf(
                    'SELECT p.id, p.title, p.consho_shop AS shop
                       FROM tl_page p
                      WHERE %1$s
                        AND (p.%2$s = 0 OR p.%2$s IS NULL)
                      ORDER BY p.id',
                    $this->liveRoot('p'),
                    $field,
                ),
                ['now' => $this->minute()],
            );

            foreach ($this->byShop($rows) as $shopId => $titles) {
                if (ConfigurationFinding::ShippingCostsPageMissing === $finding && $this->shipsNothing($shopId)) {
                    continue;
                }

                $issues[] = new ConfigurationIssue(
                    $finding,
                    ['count' => (string) \count($titles), 'pages' => implode(', ', $titles)],
                    $shopId,
                );
            }
        }

        // The basket page without a basket element, and since C-10 the order
        // page without an order element. Same two placements as the checkout
        // page above — article and one level of nesting.
        foreach ([
            [ConfigurationFinding::CartElementMissing, 'consho_cartPage', 'consho_cart'],
            [ConfigurationFinding::OrderElementMissing, 'consho_orderPage', 'consho_order'],
            [ConfigurationFinding::ShippingCostsElementMissing, 'consho_shippingCostsPage', 'consho_shipping_costs'],
        ] as [$finding, $field, $type]) {
            $empty = $this->connection->fetchAllAssociative(
                \sprintf(
                    "SELECT target.id, target.title, root.consho_shop AS shop
                       FROM tl_page root
                       JOIN tl_page target ON target.id = root.%2\$s
                      WHERE %1\$s
                        AND target.published = 1
                        AND NOT EXISTS (
                            SELECT 1 FROM tl_content c
                            JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
                            WHERE a.pid = target.id AND c.type = :type
                              AND %3\$s
                              AND %4\$s
                        )
                        AND NOT EXISTS (
                            SELECT 1 FROM tl_content nested
                            JOIN tl_content outer_element ON outer_element.id = nested.pid AND nested.ptable = 'tl_content'
                            JOIN tl_article a2 ON a2.id = outer_element.pid AND outer_element.ptable = 'tl_article'
                            WHERE a2.pid = target.id
                              AND nested.type = :type
                              AND %5\$s
                              AND %6\$s
                              AND %7\$s
                        )
                      ORDER BY target.id",
                    $this->liveRoot('root'),
                    $field,
                    self::visible('c', 'invisible = 0'),
                    self::visible('a', 'published = 1'),
                    self::visible('nested', 'invisible = 0'),
                    self::visible('outer_element', 'invisible = 0'),
                    self::visible('a2', 'published = 1'),
                ),
                ['now' => $this->minute(), 'type' => $type],
            );

            foreach ($this->byShop($empty) as $shopId => $titles) {
                $issues[] = new ConfigurationIssue(
                    $finding,
                    ['count' => (string) \count($titles), 'pages' => implode(', ', $titles)],
                    $shopId,
                );
            }
        }

        return $issues;
    }

    /**
     * A root page that actually serves somebody. Written once — five queries
     * use it, and five copies would be five chances to forget `published`
     * again (C-5).
     */
    /**
     * An article or element that renders now: its flag, and inside its
     * start/stop — as in DbalLegalReadinessIssueSource. In C-10 the order page's article was unpublished, and the finding said
     * nothing, because only `invisible` was asked.
     */
    private static function visible(string $alias, string $flag): string
    {
        return \sprintf(
            "%1\$s.%2\$s AND (%1\$s.start = '' OR %1\$s.start <= :now) AND (%1\$s.stop = '' OR %1\$s.stop > :now)",
            $alias,
            $flag,
        );
    }

    private function liveRoot(string $alias): string
    {
        // For the setup page every start point with a shop (N1, issuesForSetup()).
        if ($this->forSetup) {
            return \sprintf("%1\$s.type IN ('root', 'rootfallback') AND %1\$s.consho_shop > 0", $alias);
        }

        return \sprintf(
            "%1\$s.type IN ('root', 'rootfallback')
             AND %1\$s.consho_shop > 0
             AND %1\$s.published = 1
             AND (%1\$s.start = '' OR %1\$s.start <= :now)
             AND (%1\$s.stop = '' OR %1\$s.stop > :now)",
            $alias,
        );
    }

    /**
     * The full minute, as Contao compares it for `start`/`stop`. A second would
     * be more precise and would make the query run anew on every call — Contao
     * itself rounds the same way here.
     */
    private function minute(): string
    {
        return (string) (int) (floor(time() / 60) * 60);
    }

    /**
     * Titles per shop, in the order the query returned them.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, list<string>>
     */
    private function byShop(array $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row['shop']][] = (string) $row['title'];
        }

        return $grouped;
    }

    /**
     * @return list<ConfigurationIssue>
     */
    private function methodIssues(): array
    {
        $issues = [];

        // A list of tuples, not an enum-keyed map: PHP array keys are int or
        // string, and an enum case is neither.
        foreach ([
            [ConfigurationFinding::ShippingMethodMissing, 'shippingMethods', 'tl_consho_shipping_method', DbalShippingMethodRepository::offerable()],
            [ConfigurationFinding::PaymentMethodMissing, 'paymentMethods', 'tl_consho_payment_method', "published = 1 AND type != ''"],
        ] as [$finding, $column, $table, $condition]) {
            foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT id, title, %s AS selected FROM tl_consho_shop ORDER BY id', $column)) as $row) {
                $ids = MethodSettings::selectedIds($row['selected'] ?? null);

                /*
                 * Selected AND offerable. A shop that ticked three methods and
                 * then unpublished all three is in exactly the state this
                 * finding is about, and a plain "nothing ticked" check would
                 * call that configured.
                 */
                if ([] !== $ids && 0 < (int) $this->connection->fetchOne(
                    \sprintf('SELECT COUNT(*) FROM %s WHERE %s AND id IN (?)', $table, $condition),
                    [$ids],
                    [\Doctrine\DBAL\ArrayParameterType::INTEGER],
                )) {
                    continue;
                }

                if (ConfigurationFinding::ShippingMethodMissing === $finding && $this->shipsNothing((int) $row['id'])) {
                    continue;
                }

                $issues[] = new ConfigurationIssue(
                    $finding,
                    ['shops' => (string) $row['title']],
                    (int) $row['id'],
                );
            }
        }

        return $issues;
    }

    /**
     * Whether the shop sells products and none of them is shipped (block F,
     * F14). A basket of such products gets the electronic delivery, which
     * exists only in code and needs nothing set up — so neither a shipping
     * method nor a shipping costs page is missing.
     *
     * The kind as the checkout reads it: at the main product's type, no type
     * or an unknown one counting as physical (ProductKind::stored()). Published
     * products assigned to the shop only — what is not sold ships nothing. A
     * shop with no products at all is being set up, and most shops ship: it
     * keeps the finding.
     *
     * Asked only where a finding would otherwise be raised, so a shop that is
     * set up pays nothing for it.
     */
    private function shipsNothing(int $shopId): bool
    {
        $unshipped = array_values(array_map(
            static fn (ProductKind $kind): string => $kind->value,
            array_filter(ProductKind::cases(), static fn (ProductKind $kind): bool => !$kind->isPhysical()),
        ));

        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS total,
                    SUM(CASE WHEN t.kind IS NULL OR t.kind NOT IN (?) THEN 1 ELSE 0 END) AS physical
               FROM tl_consho_product p
          LEFT JOIN tl_consho_product_type t ON t.id = p.productType
              WHERE p.pid = 0 AND p.published = 1
                AND EXISTS (SELECT 1 FROM tl_consho_product_shop ps WHERE ps.pid = p.id AND ps.shop = ?)',
            [$unshipped, $shopId],
            [\Doctrine\DBAL\ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER],
        );

        return false !== $row && (int) $row['total'] > 0 && 0 === (int) $row['physical'];
    }
}
